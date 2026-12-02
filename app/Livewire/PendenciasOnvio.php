<?php

namespace App\Livewire;

use App\Domain\Onvio\Avisos;
use App\Domain\Onvio\NotificacoesOnvio;
use App\Domain\Onvio\OnvioException;
use App\Livewire\Concerns\FiltrosEOrdenacao;
use App\Models\Empresa;
use App\Support\CampoFiltro;
use App\Support\FiltrosAvancados;
use App\Support\Ordenacao;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Pendências do Onvio (docs/integracao-onvio-n8n.md): avisos gravados pelo n8n, ordenados pelo tempo parado,
 * destaque para o que passou do 1º dia útil após o último evento; ações "Conferido", "Confirmar cliente"
 * e "Criar solicitação no DP".
 */
#[Title('Onvio — Logic DP')]
class PendenciasOnvio extends Component
{
    use FiltrosEOrdenacao;

    private const POR_PAGINA = 30;

    private ?FiltrosAvancados $catalogo = null;

    private ?Ordenacao $ordenacaoCache = null;

    private ?Collection $responsaveisCache = null;

    /** abertas (padrão) · nao_conferidas · a_confirmar · todas */
    /** Segundos entre as atualizações automáticas da lista (o n8n lê a caixa do Onvio a cada minuto). */
    public const INTERVALO_POLL = 30;

    #[Url(except: 'abertas')]
    public string $situacao = 'abertas';

    #[Url(except: '')]
    public string $responsavel = '';

    #[Url(except: '')]
    public string $busca = '';

    #[Url(except: 1)]
    public int $pagina = 1;

    /** Aviso com o painel "confirmar cliente" aberto. */
    #[Locked]
    public ?string $confirmando = null;

    public string $empresaEscolhida = '';

    public ?string $mensagem = null;

    public ?string $erro = null;

    public function mount(): void
    {
        Gate::authorize('visualizar');
        $onvio = strtoupper((string) request()->query('onvio', ''));
        if ($onvio !== '' && preg_match('/^[0-9A-F]{32}$/', $onvio)) {
            $this->busca = $onvio;
            $this->situacao = 'todas';
        }
    }

    public function updated(string $propriedade): void
    {
        if (in_array($propriedade, ['situacao', 'responsavel', 'busca'], true)) {
            $this->pagina = 1;
        }
    }

    public function irParaPagina(int $pagina): void
    {
        $this->pagina = max(1, $pagina);
    }

    public function conferir(string $onvioId, Avisos $avisos): void
    {
        Gate::authorize('editar');
        try {
            $avisos->conferir($onvioId, auth()->user());
            $this->mensagem = 'Aviso conferido.';
            $this->erro = null;
            $this->dispatch('onvio-atualizado');
        } catch (OnvioException $e) {
            $this->erro = $e->getMessage();
        }
    }

    public function prepararConfirmacao(string $onvioId): void
    {
        Gate::authorize('editar');
        abort_unless(DB::table('onvio_solicitacoes')->where('onvio_id', $onvioId)->exists(), 404);
        $this->reset(['mensagem', 'erro', 'empresaEscolhida']);
        $this->confirmando = $onvioId;
    }

    public function confirmarCliente(Avisos $avisos): void
    {
        Gate::authorize('editar');
        abort_if($this->confirmando === null, 400);
        try {
            $avisos->confirmarCliente($this->confirmando, ctype_digit($this->empresaEscolhida) ? (int) $this->empresaEscolhida : 0, auth()->user());
            $this->mensagem = 'Cliente confirmado.';
            $this->erro = null;
            $this->dispatch('onvio-atualizado');
            $this->reset(['confirmando', 'empresaEscolhida']);
        } catch (OnvioException $e) {
            $this->erro = $e->getMessage();
        }
    }

    public function cancelar(): void
    {
        $this->reset(['confirmando', 'empresaEscolhida', 'erro']);
    }

    private function sanearFiltros(): void
    {
        if (! in_array($this->situacao, ['abertas', 'nao_conferidas', 'a_confirmar', 'todas'], true)) {
            $this->situacao = 'abertas';
        }
        if (! in_array($this->responsavel, ['', 'eu', 'nenhum'], true) && ! ctype_digit($this->responsavel)) {
            $this->responsavel = '';
        }
    }

    /** Avisos com empresa vinculada e responsável calculado pelo cadastro: o analista, para todos os tipos (§5). */
    private function base(): Builder
    {
        return DB::table('onvio_solicitacoes as s')
            ->leftJoin('empresas as e', fn ($j) => $j->on('e.codigo', '=', 's.cod_cliente')->where('s.cliente_ok', true))
            ->leftJoin('usuarios as u', 'u.id', '=', 'e.analista_id')
            ->leftJoin('solicitacoes as ds', 'ds.onvio_id', '=', 's.onvio_id');
    }

    private function filtrar(Builder $q): Builder
    {
        $q->when($this->situacao === 'abertas', fn ($q) => $q->where('s.status', '<>', Avisos::STATUS_CONCLUIDA))
            ->when($this->situacao === 'nao_conferidas', fn ($q) => $q->where('s.lida', false))
            ->when($this->situacao === 'a_confirmar', fn ($q) => $q->where('s.cliente_ok', false))
            ->when($this->responsavel === 'eu', fn ($q) => $q->where('u.id', auth()->id()))
            ->when($this->responsavel === 'nenhum', fn ($q) => $q->whereNull('u.id'))
            ->when(ctype_digit($this->responsavel), fn ($q) => $q->where('u.id', (int) $this->responsavel));

        if (trim($this->busca) !== '') {
            $termo = '%'.addcslashes(trim($this->busca), '\\%_').'%';
            $q->where(fn ($q) => $q->where('s.cliente_onvio', 'ilike', $termo)->orWhere('s.titulo', 'ilike', $termo)
                ->orWhere('e.razao_social', 'ilike', $termo)->orWhere('e.codigo', 'ilike', $termo)->orWhere('s.onvio_id', 'ilike', $termo));
        }

        return $this->catalogoFiltros()->aplicar($q, $this->condicoesAplicadas());
    }

    public function render(NotificacoesOnvio $notificacoes)
    {
        // Estar na tela (abrir ou cada atualização automática) conta como visualizar: zera o sino só deste usuário.
        $notificacoes->marcarVisto(auth()->user());
        $this->sanearFiltros();
        $this->prepararFiltrosEOrdenacao();
        $hoje = now()->toDateString();
        $calendario = Avisos::calendario();

        $consulta = $this->filtrar($this->base());
        $total = (clone $consulta)->count();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min($this->pagina, $paginas);

        $avisos = $consulta
            ->select('s.*', 'e.id as empresa_id', 'e.codigo as empresa_codigo', 'e.razao_social', 'u.nome as responsavel_nome',
                'ds.id as solicitacao_id', 'ds.status as solicitacao_status')
            ->tap(fn (Builder $q) => $this->ordenacao()->aplicar($q, $this->ordem,
                fn (Builder $q) => $q->orderByRaw("(s.status = 'Concluída'), s.ultimo_evento_em ASC")->orderBy('s.onvio_id')))
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA)
            ->get();

        // Candidatos de todos os avisos da página numa consulta só.
        $codigos = $avisos->reject(fn ($a) => $a->cliente_ok || ! $a->cod_cliente)
            ->flatMap(fn ($a) => explode('|', $a->cod_cliente))->unique()->values();
        $candidatos = $codigos->isEmpty() ? collect()
            : Empresa::query()->whereIn('codigo', $codigos)->where('ativo', true)->orderBy('codigo')->get(['id', 'codigo', 'razao_social'])->keyBy('codigo');

        $avisos = $avisos
            ->map(function ($a) use ($hoje, $calendario, $candidatos) {
                $a->atrasado = Avisos::atrasado($a->ultimo_evento_em, $a->status, $hoje, $calendario);
                $a->parado_dias = (int) Carbon::parse($a->ultimo_evento_em)->timezone(config('app.timezone'))->startOfDay()
                    ->diffInDays(Carbon::parse($hoje), absolute: true);
                $a->candidatos = $a->cliente_ok || ! $a->cod_cliente ? collect()
                    : collect(explode('|', $a->cod_cliente))->map(fn ($c) => $candidatos[$c] ?? null)->filter()->values();
                $a->tipo_dp = Avisos::tipoDp((string) $a->tipo);

                return $a;
            });

        $contar = fn (callable $f) => $f($this->base())->count();

        return view('livewire.pendencias-onvio', [
            'avisos' => $avisos,
            'total' => $total,
            'paginaAtual' => $pagina,
            'paginas' => $paginas,
            'totais' => [
                'abertas' => $contar(fn ($q) => $q->where('s.status', '<>', Avisos::STATUS_CONCLUIDA)),
                'nao_conferidas' => $contar(fn ($q) => $q->where('s.lida', false)),
                'a_confirmar' => $contar(fn ($q) => $q->where('s.cliente_ok', false)),
            ],
            'podeEditar' => Gate::allows('editar'),
            'empresas' => $this->confirmando ? Empresa::query()->where('ativo', true)->orderBy('razao_social')->get(['id', 'codigo', 'razao_social']) : collect(),
            // Quem é analista de alguma empresa (inclui analistas ainda inativos).
            'responsaveis' => $this->responsaveis(),
            ...$this->dadosFiltrosEOrdenacao(),
        ]);
    }

    /** Uma consulta por render (a lista se atualiza sozinha): filtro rápido e catálogo usam a mesma. */
    private function responsaveis()
    {
        return $this->responsaveisCache ??= DB::table('usuarios as u')
            ->whereExists(fn ($q) => $q->from('empresas as e')->whereColumn('e.analista_id', 'u.id'))
            ->orderBy('u.nome')->get(['u.id', 'u.nome']);
    }

    // ---------------------------------------------------------------- filtros avançados e ordenação

    /** Dia do evento no fuso do escritório (o filtro de data compara dias, não horários). */
    private const ULTIMO_EVENTO_DIA = "(s.ultimo_evento_em AT TIME ZONE 'America/Sao_Paulo')::date";

    private const ABERTA_DIA = "(s.aberta_em AT TIME ZONE 'America/Sao_Paulo')::date";

    public const EVENTOS = ['cadastrada' => 'Cadastrada', 'tramite' => 'Trâmite', 'concluida' => 'Concluída', 'outro' => 'Outro'];

    /**
     * Campos da lista (whitelist; s = onvio_solicitacoes, e = empresa confirmada, u = analista dela).
     * Tipo e status do Onvio são textos gravados pelo n8n: as opções são os valores que existem na tabela.
     */
    protected function catalogoFiltros(): FiltrosAvancados
    {
        if ($this->catalogo !== null) {
            return $this->catalogo;
        }
        // Tipo e status: os valores que existem na tabela (SELECT DISTINCT). Só consulta quando alguma condição
        // (aplicada ou no formulário) usa o campo: a lista se atualiza sozinha a cada poucos segundos.
        $usados = collect([...(is_array($this->f) ? $this->f : []), ...(is_array($this->condicoes) ? $this->condicoes : [])])
            ->map(fn ($c) => is_array($c) && is_string($c['c'] ?? null) ? $c['c'] : null)->filter()->unique()->all();
        $valores = fn (string $coluna) => ! in_array($coluna, $usados, true) ? []
            : DB::table('onvio_solicitacoes')->distinct()->orderBy($coluna)->pluck($coluna)
                ->filter()->mapWithKeys(fn ($v) => [$v => $v])->all();

        return $this->catalogo = new FiltrosAvancados([
            CampoFiltro::lista('tipo', 'Tipo', 's.tipo', $valores('tipo')),
            CampoFiltro::texto('subtipo', 'Subtipo', 's.subtipo'),
            CampoFiltro::texto('titulo', 'Título', 's.titulo'),
            CampoFiltro::texto('cliente', 'Cliente', 'coalesce(e.razao_social, s.cliente_onvio)'),
            CampoFiltro::texto('codigo', 'Código do cliente', 'coalesce(e.codigo, s.cod_cliente)'),
            CampoFiltro::simNao('cliente_ok', 'Cliente confirmado', 's.cliente_ok'),
            CampoFiltro::listaIds('responsavel', 'Responsável', 'u.id',
                $this->responsaveis()->mapWithKeys(fn ($u) => [$u->id => $u->nome])->all(), 'Sem responsável / cliente a confirmar'),
            CampoFiltro::lista('status', 'Status no Onvio', 's.status', $valores('status')),
            CampoFiltro::lista('ultimo_evento', 'Último evento', 's.ultimo_evento', self::EVENTOS),
            CampoFiltro::data('ultimo_evento_em', 'Último evento em', self::ULTIMO_EVENTO_DIA),
            CampoFiltro::data('aberta_em', 'Aberta em', self::ABERTA_DIA),
            CampoFiltro::simNao('conferido', 'Conferido', 's.lida'),
            CampoFiltro::simNao('no_dp', 'Virou solicitação no DP', 'ds.id IS NOT NULL'),
        ]);
    }

    protected function ordenacao(): Ordenacao
    {
        return $this->ordenacaoCache ??= new Ordenacao([
            'ultimo_evento_em' => 's.ultimo_evento_em',
            'tipo' => 's.tipo',
            'cliente' => 'coalesce(e.razao_social, s.cliente_onvio)',
            'responsavel' => 'u.nome',
            'status' => 's.status',
            'no_dp' => 'ds.id',
        ], ['s.onvio_id']);
    }
}
