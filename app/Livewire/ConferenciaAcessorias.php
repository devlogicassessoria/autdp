<?php

namespace App\Livewire;

use App\Domain\Acessorias\AlertaConferencia;
use App\Domain\Acessorias\CompetenciaEmEntrega;
use App\Domain\Acessorias\LinhaConferencia;
use App\Domain\Acessorias\MontarConferencia;
use App\Domain\Acessorias\SincronizarConferencia;
use App\Domain\Acessorias\SituacaoConferencia;
use App\Domain\Prazos\Data;
use App\Domain\Rotinas\Visibilidade;
use App\Jobs\AtualizarConferenciaAcessorias;
use App\Models\Competencia;
use Illuminate\Queue\Events\UniqueJobSkipped;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;
use WeakReference;

/**
 * Conferência DP × Acessórias (docs/regras-negocio.md §6c). SOMENTE LEITURA: a tela só monta a conferência
 * (MontarConferencia faz só SELECT) e, para a gerência, despacha o job de atualização. Não chama a API do
 * Acessórias e não grava em registros/historico. CNPJ/CPF oculto para o visualizador (§6b).
 */
#[Title('Acessórias — Logic DP')]
class ConferenciaAcessorias extends Component
{
    private const POR_PAGINA = 60;

    /** Job na fila há mais que isso sem sincronização em andamento = fila provavelmente parada. */
    public const MINUTOS_FILA_PARADA = 10;

    /** Intervalo do wire:poll (segundos) enquanto houver atualização em andamento ou na fila. */
    public const INTERVALO_POLL = 20;

    /**
     * Competências cujo dispatch foi descartado pelo lock do ShouldBeUnique (preenchido pelo listener).
     *
     * @var array<string, true>
     */
    private static array $descartados = [];

    /** Dispatcher de eventos em que o listener já foi registrado (um por aplicação). */
    private static ?WeakReference $ouvinte = null;

    /** Competência no formato AAAA-MM. */
    #[Url]
    public string $competencia = '';

    #[Url(except: '')]
    public string $servico = '';

    #[Url(except: '')]
    public string $situacao = '';

    #[Url(except: '')]
    public string $alerta = '';

    /** '' todos · id do analista da empresa (carteira §6b) */
    #[Url(except: '')]
    public string $analista = '';

    #[Url(except: 1)]
    public int $pagina = 1;

    public ?string $mensagem = null;

    public ?string $erro = null;

    public function mount(): void
    {
        Gate::authorize('visualizar');
        if (! self::competenciaValida($this->competencia)) {
            $this->competencia = self::competenciaPadrao();
        }
    }

    public function updated(string $propriedade): void
    {
        if (in_array($propriedade, ['competencia', 'servico', 'situacao', 'alerta', 'analista'], true)) {
            $this->pagina = 1;
        }
        if ($propriedade === 'competencia') {
            $this->reset(['mensagem', 'erro']);
        }
    }

    public function limparFiltros(): void
    {
        $this->reset(['servico', 'situacao', 'alerta', 'analista', 'pagina']);
    }

    public function irParaPagina(int $pagina): void
    {
        $this->pagina = max(1, $pagina);
    }

    /** Clique num contador: filtra (ou limpa, se já estava filtrado por ele). */
    public function filtrarSituacao(string $situacao): void
    {
        $this->situacao = $this->situacao === $situacao ? '' : $situacao;
        $this->alerta = '';
        $this->pagina = 1;
    }

    public function filtrarAlerta(string $alerta): void
    {
        $this->alerta = $this->alerta === $alerta ? '' : $alerta;
        $this->situacao = '';
        $this->pagina = 1;
    }

    /** Pede a atualização da competência ao Acessórias (só gerência; o job roda na fila). */
    public function atualizar(): void
    {
        Gate::authorize('atualizar-conferencia-acessorias');
        abort_unless(self::competenciaValida($this->competencia), 422);

        $ref = Data::competencia($this->competencia)->format('Y-m-d');
        if ($this->emAndamento($ref)) {
            $this->erro = null;
            $this->mensagem = 'Já existe uma atualização em andamento para esta competência.';

            return;
        }

        $this->erro = null;
        if ($this->pedidoNaFilaDesde($ref) !== null || ! self::enfileirar($ref)) {
            $this->mensagem = 'Já existe uma atualização pedida para esta competência.';

            return;
        }

        $this->mensagem = 'Atualização pedida; pode levar alguns minutos.';
    }

    /**
     * Despacha o job e diz se ele foi de fato enfileirado: o ShouldBeUnique descarta em silêncio
     * quando já há um da mesma competência (evento UniqueJobSkipped).
     */
    private static function enfileirar(string $ref): bool
    {
        $eventos = Event::getFacadeRoot();
        if (self::$ouvinte?->get() !== $eventos) {
            Event::listen(UniqueJobSkipped::class, function (UniqueJobSkipped $e) {
                if ($e->job instanceof AtualizarConferenciaAcessorias) {
                    self::$descartados[$e->job->competencia] = true;
                }
            });
            self::$ouvinte = WeakReference::create($eventos);
        }

        unset(self::$descartados[$ref]);
        // Sem guardar o PendingDispatch: o envio (e a checagem do lock) acontece no destrutor, nesta linha.
        AtualizarConferenciaAcessorias::dispatch($ref, auth()->user());
        $descartado = isset(self::$descartados[$ref]);
        unset(self::$descartados[$ref]);

        return ! $descartado;
    }

    // ---------------------------------------------------------------- apoio

    public static function competenciaValida(string $valor): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $valor, $m)) {
            return false;
        }

        return (int) $m[1] >= 2000 && (int) $m[1] <= 2100 && (int) $m[2] >= 1 && (int) $m[2] <= 12;
    }

    /**
     * A competência em entrega (mês anterior, §6c) se já foi consultada no Acessórias; senão a aberta mais antiga;
     * sem aberta, a mais recente; sem nenhuma, o mês corrente.
     */
    public static function competenciaPadrao(): string
    {
        $emEntrega = CompetenciaEmEntrega::referencia();
        if (DB::table('acessorias_sincronizacoes')->where('competencia', $emEntrega)->exists()) {
            return substr($emEntrega, 0, 7);
        }

        $c = Competencia::query()->where('status', Competencia::ABERTA)->orderBy('referencia')->first()
            ?? Competencia::query()->orderByDesc('referencia')->first();

        return $c ? $c->referencia->format('Y-m') : Carbon::now('America/Sao_Paulo')->format('Y-m');
    }

    private function emAndamento(string $ref): bool
    {
        return DB::table('acessorias_sincronizacoes')->where('competencia', $ref)->where('situacao', 'em_andamento')->exists();
    }

    /**
     * Quando o job mais antigo desta competência entrou na fila (só fila em banco; sem worker ele fica parado).
     * Leitura apenas; qualquer erro (tabela ausente, outro driver) = desconhecido.
     */
    private function pedidoNaFilaDesde(string $ref): ?Carbon
    {
        $conexao = (string) config('queue.default');
        if (config("queue.connections.{$conexao}.driver") !== 'database') {
            return null;
        }

        try {
            $criado = DB::connection(config("queue.connections.{$conexao}.connection"))
                ->table((string) config("queue.connections.{$conexao}.table", 'jobs'))
                ->whereNull('reserved_at')
                ->where('payload', 'like', '%AtualizarConferenciaAcessorias%')
                ->where('payload', 'like', '%'.$ref.'%')
                ->min('created_at');
        } catch (Throwable) {
            return null;
        }

        return $criado === null ? null : Carbon::createFromTimestamp((int) $criado, config('app.timezone'));
    }

    /** @return array<string, mixed>|null */
    private function sincronizacao(?object $ultima): ?array
    {
        if ($ultima === null) {
            return null;
        }

        $quem = $ultima->disparada_por === null ? null
            : DB::table('usuarios')->where('id', $ultima->disparada_por)->value('nome');
        $iniciada = Carbon::parse($ultima->iniciada_em)->timezone(config('app.timezone'));

        return [
            'situacao' => (string) $ultima->situacao,
            'rotulo' => ['em_andamento' => 'Em andamento', 'concluida' => 'Concluída', 'falhou' => 'Falhou'][$ultima->situacao] ?? (string) $ultima->situacao,
            'origem' => $ultima->origem === SincronizarConferencia::ORIGEM_MANUAL
                ? 'Manual'.($quem ? ' — pedida por '.$quem : '')
                : 'Agendada',
            'iniciada' => $iniciada->format('d/m/Y H:i'),
            'concluida' => $ultima->concluida_em ? Carbon::parse($ultima->concluida_em)->timezone(config('app.timezone'))->format('d/m/Y H:i') : null,
            'empresas' => (int) $ultima->empresas_consultadas,
            'entregas' => (int) $ultima->entregas_lidas,
            'erros' => (int) $ultima->erros,
            'mensagem_erro' => $ultima->situacao === 'falhou' ? $ultima->mensagem_erro : null,
            'interrompida' => $ultima->situacao === 'em_andamento'
                && $iniciada->lt(Carbon::now()->subMinutes(SincronizarConferencia::LIMITE_EM_ANDAMENTO_MINUTOS)),
        ];
    }

    private function sanearFiltros(): void
    {
        if (! self::competenciaValida($this->competencia)) {
            $this->competencia = self::competenciaPadrao();
        }
        if (! in_array($this->servico, SincronizarConferencia::SERVICOS, true)) {
            $this->servico = '';
        }
        if (! array_key_exists($this->situacao, SituacaoConferencia::ROTULOS)) {
            $this->situacao = '';
        }
        if (! array_key_exists($this->alerta, AlertaConferencia::ROTULOS)) {
            $this->alerta = '';
        }
        if (! ctype_digit($this->analista)) {
            $this->analista = '';
        }
    }

    public function render(MontarConferencia $montar)
    {
        $this->sanearFiltros();
        $ref = Data::competencia($this->competencia)->format('Y-m-d');

        // Contadores respeitam serviço e analista; situação e alerta filtram só a tabela (clicar no contador filtra).
        $conferencia = $montar->executar($ref, array_filter([
            'servico' => $this->servico ?: null,
            'analista_id' => $this->analista === '' ? null : (int) $this->analista,
        ]));

        $linhas = array_values(array_filter($conferencia->linhas, fn (LinhaConferencia $l) => ($this->situacao === '' || $l->situacao() === $this->situacao)
            && ($this->alerta === '' || $l->resultado->temAlerta($this->alerta))));

        $total = count($linhas);
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min($this->pagina, $paginas);

        $sinc = $this->sincronizacao($conferencia->ultimaSincronizacao);
        $emAndamento = $sinc !== null && $sinc['situacao'] === 'em_andamento';
        $naFila = $this->pedidoNaFilaDesde($ref);
        $filaParada = $naFila !== null && ! $emAndamento && $naFila->lt(Carbon::now()->subMinutes(self::MINUTOS_FILA_PARADA));

        $competenciaDb = Competencia::query()->where('referencia', $ref)->first(['id', 'status']);
        $linhasDaPagina = array_slice($linhas, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);

        return view('livewire.conferencia-acessorias', [
            'conferencia' => $conferencia,
            'linhas' => $linhasDaPagina,
            // Linhas que o usuário pode abrir em Rotinas (colaborador: só a carteira dele; as demais ficam sem link).
            'abriveis' => Visibilidade::idsVisiveis(auth()->user(), array_map(fn (LinhaConferencia $l) => $l->registroId, $linhasDaPagina)),
            'total' => $total,
            'paginaAtual' => $pagina,
            'paginas' => $paginas,
            'porSituacao' => array_map('array_sum', $conferencia->contagemPorSituacao()),
            'porAlerta' => array_map('array_sum', $conferencia->contagemPorAlerta()),
            'sinc' => $sinc,
            'emAndamento' => $emAndamento,
            'naFila' => $naFila,
            'filaParada' => $filaParada,
            'acompanhar' => $emAndamento || $naFila !== null,
            'competenciaId' => $competenciaDb?->id,
            'competencias' => $competencias = Competencia::query()->orderByDesc('referencia')->get(['id', 'referencia', 'status']),
            'emEntrega' => $emEntrega = substr(CompetenciaEmEntrega::referencia(), 0, 7),
            'emEntregaNaLista' => $competencias->contains(fn ($c) => $c->referencia->format('Y-m') === $emEntrega),
            'servicos' => DB::table('servicos')->whereIn('codigo', SincronizarConferencia::SERVICOS)->orderBy('ordem')->pluck('nome_curto', 'codigo'),
            'analistas' => DB::table('usuarios as u')
                ->whereExists(fn ($q) => $q->from('empresas as e')->whereColumn('e.analista_id', 'u.id'))
                ->orderBy('u.nome')->get(['u.id', 'u.nome']),
            'verDocumento' => Gate::allows('editar'),
            'podeAtualizar' => Gate::allows('atualizar-conferencia-acessorias'),
        ]);
    }
}
