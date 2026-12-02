<?php

namespace App\Livewire;

use App\Domain\Onvio\Avisos;
use App\Domain\Onvio\NotificacoesOnvio;
use App\Domain\Onvio\OnvioException;
use App\Models\Empresa;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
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
    private const POR_PAGINA = 30;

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

        return $q;
    }

    public function render(NotificacoesOnvio $notificacoes)
    {
        // Estar na tela (abrir ou cada atualização automática) conta como visualizar: zera o sino só deste usuário.
        $notificacoes->marcarVisto(auth()->user());
        $this->sanearFiltros();
        $hoje = now()->toDateString();
        $calendario = Avisos::calendario();

        $consulta = $this->filtrar($this->base());
        $total = (clone $consulta)->count();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min($this->pagina, $paginas);

        $avisos = $consulta
            ->select('s.*', 'e.id as empresa_id', 'e.codigo as empresa_codigo', 'e.razao_social', 'u.nome as responsavel_nome',
                'ds.id as solicitacao_id', 'ds.status as solicitacao_status')
            ->orderByRaw("(s.status = 'Concluída'), s.ultimo_evento_em ASC")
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
            'responsaveis' => DB::table('usuarios as u')
                ->whereExists(fn ($q) => $q->from('empresas as e')->whereColumn('e.analista_id', 'u.id'))
                ->orderBy('u.nome')->get(['u.id', 'u.nome']),
        ]);
    }
}
