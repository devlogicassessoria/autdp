<?php

namespace App\Livewire;

use App\Domain\Clientes\ClienteException;
use App\Domain\Clientes\SalvarCliente;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\User;
use App\Services\Carteira\ImportadorCarteira;
use App\Support\Documento;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Clientes (carteira do DP): lista com filtros, carteira por analista e cadastro/edição.
 * Todos os usuários ativos consultam; só a gerência cadastra e altera (regras em App\Domain\Clientes).
 */
#[Title('Clientes — Logic DP')]
class Clientes extends Component
{
    private const POR_PAGINA = 50;

    #[Url(except: '')]
    public string $busca = '';

    /** '' · 'nenhum' · id do usuário */
    #[Url(except: '')]
    public string $analista = '';

    #[Url(except: '')]
    public string $tipoFolha = '';

    /** ativas (padrão) · inativas · revisar · todas */
    #[Url(except: 'ativas')]
    public string $situacao = 'ativas';

    #[Url(except: 1)]
    public int $pagina = 1;

    /** 'nova' | 'editar' | null */
    #[Locked]
    public ?string $modo = null;

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?string $versao = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Repassar atividades/solicitações em aberto quando o analista ou o responsável de rescisões mudar. */
    public bool $repassar = true;

    /** @var list<string> */
    public array $mensagens = [];

    public ?string $erro = null;

    public function mount(): void
    {
        Gate::authorize('visualizar');
        $id = request()->integer('cliente');
        if ($id > 0 && Empresa::query()->whereKey($id)->exists()) {
            $this->abrir($id);
        }
    }

    public function updated(string $propriedade): void
    {
        if (in_array($propriedade, ['busca', 'analista', 'tipoFolha', 'situacao'], true)) {
            $this->pagina = 1;
        }
    }

    public function irParaPagina(int $pagina): void
    {
        $this->pagina = max(1, $pagina);
    }

    public function limparFiltros(): void
    {
        $this->reset(['busca', 'analista', 'tipoFolha', 'situacao', 'pagina']);
    }

    public function filtrarAnalista(string $valor): void
    {
        $this->analista = $this->analista === $valor ? '' : $valor;
        $this->situacao = 'ativas';
        $this->pagina = 1;
    }

    // ---------------------------------------------------------------- painel

    public function novo(): void
    {
        Gate::authorize('gerenciar');
        $this->fecharPainel();
        // Mais antiga aberta: na última semana do mês duas podem estar abertas e o cliente novo não pode perder a atual.
        $ultimaAberta = Competencia::query()->where('status', Competencia::ABERTA)->min('referencia');
        $this->modo = 'nova';
        $this->form = [
            'codigo' => '', 'codigo_dominio' => true, 'razao_social' => '', 'documento' => '', 'grupo' => '',
            'qtd_funcionarios' => '', 'tipo_folha' => '', 'analista_id' => '', 'resp_rescisao_id' => '',
            'terceirizado' => '', 'canal_recebimento' => '', 'canal_envio' => '', 'observacao_fixa' => '', 'revisar' => '',
            'inicio_competencia' => substr((string) ($ultimaAberta ?? now()->toDateString()), 0, 7),
            'saida_competencia' => '', 'ativo' => true,
        ];
    }

    public function abrir(int $id): void
    {
        Gate::authorize('visualizar');
        $e = Empresa::query()->findOrFail($id);
        $this->fecharPainel();
        $this->modo = 'editar';
        $this->empresaId = $e->id;
        $this->versao = SalvarCliente::versao($e->id);
        $this->repassar = true;
        $this->form = [
            'codigo' => $e->codigo, 'codigo_dominio' => $e->codigo_dominio, 'razao_social' => $e->razao_social,
            'documento' => Gate::allows('editar') ? Documento::formatar($e->documento) : '',
            'grupo' => (string) $e->grupo, 'qtd_funcionarios' => (string) $e->qtd_funcionarios, 'tipo_folha' => $e->tipo_folha,
            'analista_id' => (string) $e->analista_id, 'resp_rescisao_id' => (string) $e->resp_rescisao_id,
            'terceirizado' => (string) $e->terceirizado, 'canal_recebimento' => (string) $e->canal_recebimento,
            'canal_envio' => (string) $e->canal_envio, 'observacao_fixa' => (string) $e->observacao_fixa,
            // Tipo vazio na importação: gravado como "sem folha"; a gerência precisa escolher de fato.
            ...(str_contains((string) $e->revisar, ImportadorCarteira::MOTIVO_TIPO_VAZIO) ? ['tipo_folha' => ''] : []),
            'revisar' => (string) $e->revisar, 'inicio_competencia' => $e->inicio_competencia?->format('Y-m'),
            'saida_competencia' => (string) $e->saida_competencia?->format('Y-m'), 'ativo' => $e->ativo,
        ];
    }

    public function fecharPainel(): void
    {
        $this->reset(['modo', 'empresaId', 'versao', 'form', 'erro', 'mensagens']);
        $this->repassar = true;
    }

    public function salvar(SalvarCliente $salvar): void
    {
        Gate::authorize('gerenciar');
        $this->erro = null;
        $this->mensagens = [];
        try {
            if ($this->modo === 'nova') {
                $mensagens = $salvar->criar($this->form, auth()->user());
                $codigo = mb_strtoupper(trim((string) $this->form['codigo']));
                $this->abrir((int) Empresa::query()->whereRaw('upper(codigo) = ?', [$codigo])->value('id'));
            } elseif ($this->modo === 'editar' && $this->empresaId !== null) {
                $mensagens = $salvar->alterar($this->empresaId, (string) $this->versao, $this->form, auth()->user(), $this->repassar);
                $this->abrir($this->empresaId);
                $mensagens = $mensagens === [] ? ['Nada foi alterado.'] : $mensagens;
            } else {
                abort(400);
            }
            $this->mensagens = $mensagens;
        } catch (ClienteException $e) {
            $this->erro = $e->getMessage();
        }
    }

    // ---------------------------------------------------------------- tela

    public function render()
    {
        if (! in_array($this->situacao, ['ativas', 'inativas', 'revisar', 'todas'], true)) {
            $this->situacao = 'ativas';
        }
        if (! in_array($this->tipoFolha, ['', ...Empresa::TIPOS_FOLHA], true)) {
            $this->tipoFolha = '';
        }
        if ($this->analista !== '' && $this->analista !== 'nenhum' && ! ctype_digit($this->analista)) {
            $this->analista = '';
        }

        $consulta = $this->consulta();
        $total = (clone $consulta)->count();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $this->pagina = min($this->pagina, $paginas);

        $lista = $consulta
            ->leftJoin('usuarios as a', 'a.id', '=', 'e.analista_id')
            ->leftJoin('usuarios as r', 'r.id', '=', 'e.resp_rescisao_id')
            ->orderBy('e.razao_social')
            ->offset(($this->pagina - 1) * self::POR_PAGINA)
            ->limit(self::POR_PAGINA)
            ->get(['e.*', 'a.nome as analista_nome', 'a.ativo as analista_ativo', 'r.nome as rescisao_nome']);

        return view('livewire.clientes', [
            'lista' => $lista,
            'total' => $total,
            'paginas' => $paginas,
            'paginaAtual' => $this->pagina,
            'totais' => $this->totais(),
            'carteiras' => $this->carteiras(),
            'equipe' => User::query()->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
                ->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo', 'analista']),
            'podeEditar' => Gate::allows('gerenciar'),
            'verDocumento' => Gate::allows('editar'),
            'historico' => $this->modo === 'editar' ? $this->historico() : collect(),
        ]);
    }

    private function consulta(): Builder
    {
        $q = DB::table('empresas as e');
        $busca = trim($this->busca);
        if ($busca !== '') {
            $termo = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($busca)).'%';
            $digitos = preg_replace('/\D/', '', $busca);
            $q->where(fn (Builder $w) => $w->whereRaw('lower(e.codigo) like ?', [$termo])
                ->orWhereRaw('lower(e.razao_social) like ?', [$termo])
                ->orWhereRaw('lower(e.grupo) like ?', [$termo])
                ->when(strlen($digitos) >= 4 && Gate::allows('editar'), fn ($w) => $w->orWhere('e.documento', 'like', "%{$digitos}%")));
        }
        match ($this->situacao) {
            'ativas' => $q->where('e.ativo', true),
            'inativas' => $q->where('e.ativo', false),
            'revisar' => $q->whereNotNull('e.revisar'),
            default => null,
        };
        if ($this->tipoFolha !== '') {
            $q->where('e.tipo_folha', $this->tipoFolha);
        }
        if ($this->analista === 'nenhum') {
            $q->whereNull('e.analista_id');
        } elseif ($this->analista !== '') {
            $id = (int) $this->analista;
            $q->where(fn (Builder $w) => $w->where('e.analista_id', $id)->orWhere('e.resp_rescisao_id', $id));
        }

        return $q;
    }

    /** @return array<string, int> */
    private function totais(): array
    {
        $t = DB::table('empresas as e')->leftJoin('usuarios as a', 'a.id', '=', 'e.analista_id')->selectRaw(
            "count(*) filter (where e.ativo) as ativas,
             count(*) filter (where not e.ativo) as inativas,
             count(*) filter (where e.revisar is not null) as revisar,
             count(*) filter (where e.ativo and e.analista_id is null and e.tipo_folha <> 'sem_folha') as sem_analista,
             count(*) filter (where e.ativo and a.ativo = false) as analista_inativo"
        )->first();

        return array_map('intval', (array) $t);
    }

    /**
     * Carteira por analista: clientes ativos de cada um (por tipo de folha) e de quantos cuida das rescisões.
     *
     * @return list<array<string, mixed>>
     */
    private function carteiras(): array
    {
        $folha = DB::table('empresas')->where('ativo', true)->whereNotNull('analista_id')
            ->groupBy('analista_id', 'tipo_folha')->get(['analista_id', 'tipo_folha', DB::raw('count(*) as n')]);
        $rescisao = DB::table('empresas')->where('ativo', true)->whereNotNull('resp_rescisao_id')
            ->groupBy('resp_rescisao_id')->get(['resp_rescisao_id', DB::raw('count(*) as n')])->pluck('n', 'resp_rescisao_id');
        $ids = $folha->pluck('analista_id')->merge($rescisao->keys())->unique();
        $usuarios = User::query()->whereIn('id', $ids)->orWhere(fn ($q) => $q->where('ativo', true)->where('analista', true))
            ->orderBy('nome')->get(['id', 'nome', 'ativo']);

        return $usuarios->map(function (User $u) use ($folha, $rescisao) {
            $porTipo = $folha->where('analista_id', $u->id)->pluck('n', 'tipo_folha')->map(fn ($n) => (int) $n)->all();

            return ['id' => $u->id, 'nome' => $u->nome, 'ativo' => $u->ativo, 'por_tipo' => $porTipo,
                'total' => array_sum($porTipo), 'rescisoes' => (int) ($rescisao[$u->id] ?? 0)];
        })->values()->all();
    }

    private function historico()
    {
        $rotulos = ['codigo' => 'código', 'codigo_dominio' => 'código Domínio', 'razao_social' => 'razão social', 'documento' => 'CNPJ/CPF',
            'grupo' => 'grupo', 'qtd_funcionarios' => 'funcionários', 'tipo_folha' => 'tipo de folha', 'analista_id' => 'analista',
            'resp_rescisao_id' => 'responsável de rescisões', 'terceirizado' => 'terceirizado', 'canal_recebimento' => 'canal de recebimento',
            'canal_envio' => 'canal de envio', 'observacao_fixa' => 'observação fixa', 'revisar' => 'revisar',
            'inicio_competencia' => 'início', 'saida_competencia' => 'saída', 'ativo' => 'situação'];

        return Historico::query()->from('historico as h')->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
            ->where('h.entidade', 'empresa')->where('h.entidade_id', $this->empresaId)
            ->orderByDesc('h.ocorrido_em')->orderByDesc('h.id')->limit(30)
            ->get(['h.*', 'u.nome as quem'])
            ->map(function ($h) use ($rotulos) {
                $campos = array_map(fn ($c) => $rotulos[$c] ?? $c, array_keys((array) $h->valor_novo));
                $h->texto = match ($h->acao) {
                    'criacao' => 'Cliente cadastrado',
                    'importacao' => $h->valor_anterior === null ? 'Incluído pela importação da carteira' : 'Importação alterou: '.implode(', ', $campos),
                    default => 'Alterado: '.implode(', ', $campos),
                };

                return $h;
            });
    }
}
