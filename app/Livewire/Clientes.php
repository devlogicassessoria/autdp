<?php

namespace App\Livewire;

use App\Domain\Clientes\ClienteException;
use App\Domain\Clientes\SalvarCliente;
use App\Domain\Competencias\AplicarTipoFolhaNasAbertas;
use App\Livewire\Concerns\FiltrosEOrdenacao;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\User;
use App\Services\Carteira\ImportadorCarteira;
use App\Support\CampoFiltro;
use App\Support\Documento;
use App\Support\FiltrosAvancados;
use App\Support\Ordenacao;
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
    use FiltrosEOrdenacao;

    private const POR_PAGINA = 50;

    private ?FiltrosAvancados $catalogo = null;

    private ?Ordenacao $ordenacaoCache = null;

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

    /** Repassar atividades/solicitações em aberto (inclusive rescisões) quando o analista mudar. */
    public bool $repassar = true;

    /**
     * Pop-up da troca de tipo de folha (08/12/2026): competências abertas (rótulos) que a troca alcançaria.
     * Preenchido quando o "Salvar" encontra tipo novo e competência aberta; a gerência escolhe agora ou na próxima.
     *
     * @var list<string>|null
     */
    #[Locked]
    public ?array $perguntaTipo = null;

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
        $this->limparTodosOsAvancados();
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
            'codigo' => '', 'codigo_dominio' => true, 'razao_social' => '', 'documento' => '', 'grupo' => '', 'segmento' => '',
            'qtd_funcionarios' => '', 'tipo_folha' => '', 'analista_id' => '', 'auditor_id' => '',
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
            'analista_id' => (string) $e->analista_id,
            'segmento' => (string) $e->segmento, 'auditor_id' => (string) $e->auditor_id,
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
        $this->reset(['modo', 'empresaId', 'versao', 'form', 'erro', 'mensagens', 'perguntaTipo']);
        $this->repassar = true;
    }

    public function salvar(SalvarCliente $salvar): void
    {
        Gate::authorize('gerenciar');
        $this->erro = null;
        $this->mensagens = [];
        if ($this->modo === 'editar' && $this->empresaId !== null) {
            $atual = Empresa::query()->whereKey($this->empresaId)->value('tipo_folha');
            $novo = (string) ($this->form['tipo_folha'] ?? '');
            $alcancadas = AplicarTipoFolhaNasAbertas::competenciasAlcancadas($this->empresaId);
            if ($novo !== '' && $novo !== $atual && $alcancadas->isNotEmpty()) {
                $this->perguntaTipo = $alcancadas->map->rotulo()->values()->all();

                return;
            }
        }
        $this->gravar($salvar, false);
    }

    /** Resposta do pop-up da troca de tipo de folha: 'agora' (competências abertas também) ou 'proxima'. */
    public function confirmarTipo(SalvarCliente $salvar, string $quando): void
    {
        Gate::authorize('gerenciar');
        if ($this->perguntaTipo === null || ! in_array($quando, ['agora', 'proxima'], true)) {
            abort(400);
        }
        $this->perguntaTipo = null;
        $this->gravar($salvar, $quando === 'agora');
    }

    public function cancelarTipo(): void
    {
        $this->perguntaTipo = null;
    }

    private function gravar(SalvarCliente $salvar, bool $tipoAgora): void
    {
        $this->erro = null;
        $this->mensagens = [];
        try {
            if ($this->modo === 'nova') {
                $mensagens = $salvar->criar($this->form, auth()->user());
                $codigo = mb_strtoupper(trim((string) $this->form['codigo']));
                $this->abrir((int) Empresa::query()->whereRaw('upper(codigo) = ?', [$codigo])->value('id'));
            } elseif ($this->modo === 'editar' && $this->empresaId !== null) {
                $mensagens = $salvar->alterar($this->empresaId, (string) $this->versao, $this->form, auth()->user(), $this->repassar, $tipoAgora);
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
        $this->prepararFiltrosEOrdenacao();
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
            ->leftJoin('usuarios as au', 'au.id', '=', 'e.auditor_id')
            ->tap(fn (Builder $q) => $this->ordenacao()->aplicar($q, $this->ordem, fn (Builder $q) => $q->orderBy('e.razao_social')->orderBy('e.id')))
            ->offset(($this->pagina - 1) * self::POR_PAGINA)
            ->limit(self::POR_PAGINA)
            ->get(['e.*', 'a.nome as analista_nome', 'a.ativo as analista_ativo', 'au.nome as auditor_nome']);

        return view('livewire.clientes', [
            'lista' => $lista,
            'total' => $total,
            'paginas' => $paginas,
            'paginaAtual' => $this->pagina,
            'totais' => $this->totais(),
            'carteiras' => $this->carteiras(),
            'equipe' => User::query()->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
                ->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo', 'analista']),
            // Auditoria (08/12/2026): só o cargo auditor; segmentos já usados viram sugestões (texto livre).
            'auditores' => User::query()->where('papel', User::PAPEL_AUDITOR)
                ->orderByDesc('ativo')->orderBy('nome')->get(['id', 'nome', 'ativo']),
            'segmentos' => DB::table('empresas')->whereNotNull('segmento')->distinct()->orderBy('segmento')->pluck('segmento'),
            'podeEditar' => Gate::allows('gerenciar'),
            'verDocumento' => $this->verDocumento(),
            'historico' => $this->modo === 'editar' ? $this->historico() : collect(),
            'tipoGravado' => $this->perguntaTipo !== null ? Empresa::query()->whereKey($this->empresaId)->value('tipo_folha') : null,
            ...$this->dadosFiltrosEOrdenacao(),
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
                ->orWhereRaw('lower(e.segmento) like ?', [$termo])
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
            $q->where('e.analista_id', (int) $this->analista);
        }

        return $this->catalogoFiltros()->aplicar($q, $this->condicoesAplicadas());
    }

    // ---------------------------------------------------------------- filtros avançados e ordenação

    /** Quem vê o CNPJ/CPF (o visualizador não vê, regras §6b): só para essa pessoa o campo existe no filtro e na ordem. */
    private function verDocumento(): bool
    {
        return Gate::allows('editar');
    }

    /** Campos da lista (whitelist). CNPJ/CPF só para quem vê o documento, e nunca na URL: forjado nela, é descartado. */
    protected function catalogoFiltros(): FiltrosAvancados
    {
        if ($this->catalogo !== null) {
            return $this->catalogo;
        }
        $equipe = User::query()->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
            ->orderBy('nome')->get(['id', 'nome', 'ativo'])
            ->mapWithKeys(fn ($u) => [$u->id => $u->nome.($u->ativo ? '' : ' (inativo)')])->all();
        $auditores = User::query()->where('papel', User::PAPEL_AUDITOR)
            ->orderBy('nome')->get(['id', 'nome', 'ativo'])
            ->mapWithKeys(fn ($u) => [$u->id => $u->nome.($u->ativo ? '' : ' (inativo)')])->all();

        return $this->catalogo = new FiltrosAvancados(array_filter([
            CampoFiltro::texto('codigo', 'Código', 'e.codigo'),
            CampoFiltro::texto('razao_social', 'Razão social', 'e.razao_social'),
            // LGPD: o CNPJ/CPF filtrado não vai para a URL (histórico do navegador, links compartilhados, logs).
            $this->verDocumento() ? CampoFiltro::texto('documento', 'CNPJ/CPF', 'e.documento', apenasDigitos: true, naUrl: false) : null,
            CampoFiltro::texto('grupo', 'Grupo', 'e.grupo'),
            CampoFiltro::texto('segmento', 'Segmento', 'e.segmento'),
            CampoFiltro::numero('funcionarios', 'Funcionários', 'e.qtd_funcionarios'),
            CampoFiltro::lista('tipo_folha', 'Tipo de folha', 'e.tipo_folha', SalvarCliente::ROTULOS_TIPO),
            CampoFiltro::listaIds('analista', 'Analista', 'e.analista_id', $equipe, 'Sem analista'),
            CampoFiltro::listaIds('auditor', 'Auditor', 'e.auditor_id', $auditores, 'Sem auditor'),
            CampoFiltro::texto('terceirizado', 'Terceirizado', 'e.terceirizado'),
            CampoFiltro::texto('canal_recebimento', 'Recebe informações por', 'e.canal_recebimento'),
            CampoFiltro::texto('canal_envio', 'Envia documentos por', 'e.canal_envio'),
            CampoFiltro::mes('inicio', '1ª competência atendida', 'e.inicio_competencia'),
            CampoFiltro::mes('saida', 'Última competência (saída)', 'e.saida_competencia'),
            CampoFiltro::simNao('ativo', 'Ativo', 'e.ativo'),
            CampoFiltro::simNao('revisar', 'Marcado para revisar', 'e.revisar IS NOT NULL'),
        ]));
    }

    protected function ordenacao(): Ordenacao
    {
        return $this->ordenacaoCache ??= new Ordenacao(array_filter([
            'codigo' => 'e.codigo',
            'razao_social' => 'e.razao_social',
            'documento' => $this->verDocumento() ? 'e.documento' : null,
            'tipo_folha' => Ordenacao::porRotulo('e.tipo_folha', SalvarCliente::ROTULOS_TIPO),
            'funcionarios' => 'e.qtd_funcionarios',
            'analista' => 'a.nome',
            'canais' => 'e.canal_recebimento',
            'situacao' => 'e.ativo',
        ]), ['e.id']);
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
     * Carteira por analista: clientes ativos de cada um, por tipo de folha (o analista faz todas as
     * obrigações da empresa, inclusive rescisões).
     *
     * @return list<array<string, mixed>>
     */
    private function carteiras(): array
    {
        $folha = DB::table('empresas')->where('ativo', true)->whereNotNull('analista_id')
            ->groupBy('analista_id', 'tipo_folha')->get(['analista_id', 'tipo_folha', DB::raw('count(*) as n')]);
        $ids = $folha->pluck('analista_id')->unique();
        $usuarios = User::query()->whereIn('id', $ids)->orWhere(fn ($q) => $q->where('ativo', true)->where('analista', true))
            ->orderBy('nome')->get(['id', 'nome', 'ativo']);

        return $usuarios->map(function (User $u) use ($folha) {
            $porTipo = $folha->where('analista_id', $u->id)->pluck('n', 'tipo_folha')->map(fn ($n) => (int) $n)->all();

            return ['id' => $u->id, 'nome' => $u->nome, 'ativo' => $u->ativo, 'por_tipo' => $porTipo,
                'total' => array_sum($porTipo)];
        })->values()->all();
    }

    private function historico()
    {
        $rotulos = ['codigo' => 'código', 'codigo_dominio' => 'código Domínio', 'razao_social' => 'razão social', 'documento' => 'CNPJ/CPF',
            'grupo' => 'grupo', 'qtd_funcionarios' => 'funcionários', 'tipo_folha' => 'tipo de folha', 'analista_id' => 'analista',
            'segmento' => 'segmento', 'auditor_id' => 'auditor',
            // Campo extinto em 24/11/2026; o rótulo fica para ler o histórico antigo (histórico nunca é apagado).
            'resp_rescisao_id' => 'resp. rescisões (campo extinto)', 'terceirizado' => 'terceirizado', 'canal_recebimento' => 'canal de recebimento',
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
