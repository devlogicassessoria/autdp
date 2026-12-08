<?php

namespace App\Livewire;

use App\Domain\Onvio\Avisos as AvisosOnvio;
use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Domain\Rotinas\Indicadores;
use App\Domain\Solicitacoes\AlteracaoSolicitacao;
use App\Domain\Solicitacoes\AtualizarSolicitacao;
use App\Domain\Solicitacoes\Catalogo;
use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\DevolverAuditoriaSolicitacao;
use App\Domain\Solicitacoes\MarcarAuditadoSolicitacao;
use App\Domain\Solicitacoes\MarcarEtapaSolicitacao;
use App\Domain\Solicitacoes\MarcarRevisadoSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Domain\Solicitacoes\Regras;
use App\Domain\Solicitacoes\SolicitacaoException;
use App\Livewire\Concerns\FiltrosEOrdenacao;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use App\Support\CampoFiltro;
use App\Support\FiltrosAvancados;
use App\Support\Ordenacao;
use App\Support\SelecaoSituacoes;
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
 * Solicitações por demanda (regras §5): lista com filtros, cadastro e acompanhamento (status, documentação,
 * etapas, responsável, histórico). Regras e permissões em App\Domain\Solicitacoes + SolicitacaoPolicy.
 */
#[Title('Solicitações — Logic DP')]
class Solicitacoes extends Component
{
    use FiltrosEOrdenacao;

    private const POR_PAGINA = 30;

    private ?FiltrosAvancados $catalogo = null;

    private ?Ordenacao $ordenacaoCache = null;

    private ?Collection $responsaveisCache = null;

    #[Url(except: '')]
    public string $busca = '';

    #[Url(except: '')]
    public string $tipo = '';

    /**
     * Situações escolhidas, separadas por vírgula (OU entre elas): abertas (padrão) · em_atraso · sem_prazo · status gravados
     * (incluindo os vencidos). Nenhuma escolhida = todas (gravado como "todas", que também vale nos links antigos).
     */
    #[Url(except: self::PADRAO)]
    public string $situacao = self::PADRAO;

    public const PADRAO = 'abertas';

    public const TODAS = 'todas';

    /** Opções do filtro de situação, na ordem da tela. */
    public const SITUACOES = [self::PADRAO, Situacao::EM_ATRASO, 'sem_prazo', ...Catalogo::STATUS];

    #[Url(except: '')]
    public string $responsavel = '';

    #[Url(except: 1)]
    public int $pagina = 1;

    // ---- painel: 'nova' | 'editar' | null
    #[Locked]
    public ?string $modo = null;

    #[Locked]
    public ?int $solicitacaoId = null;

    #[Locked]
    public ?string $versao = null;

    #[Locked]
    public ?string $statusOriginal = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Aviso do Onvio que originou a nova solicitação (vem de /onvio; o navegador não troca). */
    #[Locked]
    public ?string $onvioOrigem = null;

    public ?string $mensagem = null;

    public ?string $erro = null;

    /** Muda a cada clique numa etapa (wire:key das caixas): a caixa sempre mostra o que está gravado. */
    #[Locked]
    public int $rodadaEtapas = 0;

    /** Igual a $rodadaEtapas, para a caixa "Revisado" (02/12/2026). */
    #[Locked]
    public int $rodadaRevisado = 0;

    /** Igual a $rodadaEtapas, para a caixa "Auditado" (08/12/2026). */
    #[Locked]
    public int $rodadaAuditado = 0;

    /** Motivo da devolução pela auditoria (08/12/2026). */
    public string $motivoDevolucao = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Solicitacao::class);
        $id = request()->integer('solicitacao');
        if ($id > 0 && Solicitacao::query()->whereKey($id)->exists()) {
            $this->abrir($id);
        }
        // "Criar solicitação no DP" a partir de um aviso do Onvio.
        $onvio = strtoupper((string) request()->query('onvio', ''));
        if ($onvio !== '' && Gate::allows('create', Solicitacao::class)) {
            $this->novaDoOnvio($onvio);
        }
    }

    public function updated(string $propriedade): void
    {
        if (in_array($propriedade, ['busca', 'tipo', 'situacao', 'responsavel'], true)) {
            $this->pagina = 1;
        }
        // Conveniência visual; a mesma transição é garantida no domínio (AtualizarSolicitacao).
        if ($propriedade === 'form.documentacao_completa_em' && ($this->form['documentacao_completa_em'] ?? '') !== ''
            && ($this->form['status'] ?? '') === 'aguardando_documentacao') {
            $this->form['status'] = 'pendente';
        }
    }

    public function irParaPagina(int $pagina): void
    {
        $this->pagina = max(1, $pagina);
    }

    /** Acrescenta ou retira uma situação do filtro (caixas do filtro). */
    public function alternarSituacao(string $situacao): void
    {
        $texto = SelecaoSituacoes::alternar($this->situacao, $situacao, self::SITUACOES);
        $this->situacao = $texto === '' ? self::TODAS : $texto;
        $this->pagina = 1;
    }

    /**
     * Total do topo: acrescenta ou retira a situação. Com só o padrão "em aberto" escolhido, troca em vez de somar
     * (somar a "em aberto" não mudaria a lista).
     */
    public function alternarTotal(string $situacao): void
    {
        if ($this->situacoes() === [self::PADRAO] && $situacao !== self::PADRAO && in_array($situacao, self::SITUACOES, true)) {
            $this->situacao = $situacao;
            $this->pagina = 1;

            return;
        }
        $this->alternarSituacao($situacao);
    }

    /** @return list<string> vazia = todas */
    private function situacoes(): array
    {
        return SelecaoSituacoes::ler($this->situacao, self::SITUACOES);
    }

    public function limparFiltros(): void
    {
        $this->reset(['busca', 'tipo', 'situacao', 'responsavel', 'pagina']);
        $this->limparTodosOsAvancados();
    }

    // ---------------------------------------------------------------- painel

    public function nova(): void
    {
        Gate::authorize('create', Solicitacao::class);
        $this->fecharPainel();
        $this->modo = 'nova';
        $this->form = [
            'tipo' => 'admissao', 'empresa_id' => '', 'funcionario_nome' => '', 'titulo' => '', 'canal' => 'onvio',
            'recebida_em' => now()->toDateString(), 'documentacao_completa' => true, 'documentacao_pendente' => '',
            'responsavel_id' => '', 'observacoes' => '',
        ];
    }

    private function novaDoOnvio(string $onvioId): void
    {
        $aviso = DB::table('onvio_solicitacoes')->where('onvio_id', $onvioId)->first();
        if ($aviso === null) {
            return;
        }
        $existente = Solicitacao::query()->where('onvio_id', $onvioId)->value('id');
        if ($existente) {
            $this->abrir($existente);
            $this->mensagem = 'Este aviso do Onvio já virou esta solicitação.';

            return;
        }
        $this->nova();
        $this->onvioOrigem = $onvioId;
        $empresaId = $aviso->cliente_ok ? Empresa::query()->where('codigo', $aviso->cod_cliente)->where('ativo', true)->value('id') : null;
        $this->form = array_merge($this->form, [
            'tipo' => AvisosOnvio::tipoDp((string) $aviso->tipo),
            'empresa_id' => $empresaId ? (string) $empresaId : '',
            'titulo' => (string) ($aviso->titulo ?? ''),
            'canal' => 'onvio',
            'recebida_em' => Carbon::parse($aviso->aberta_em ?? $aviso->ultimo_evento_em)->timezone(config('app.timezone'))->toDateString(),
        ]);
    }

    public function criar(CriarSolicitacao $criar): void
    {
        Gate::authorize('create', Solicitacao::class);
        abort_unless($this->modo === 'nova', 400);
        $f = $this->form;
        try {
            $s = $criar->executar(new NovaSolicitacao(
                tipo: (string) ($f['tipo'] ?? ''),
                empresaId: ctype_digit((string) ($f['empresa_id'] ?? '')) ? (int) $f['empresa_id'] : null,
                funcionarioNome: (string) ($f['funcionario_nome'] ?? ''),
                canal: (string) ($f['canal'] ?? ''),
                recebidaEm: (string) ($f['recebida_em'] ?? ''),
                documentacaoCompleta: (bool) ($f['documentacao_completa'] ?? true),
                documentacaoPendente: $f['documentacao_pendente'] ?? null,
                titulo: $f['titulo'] ?? null,
                observacoes: $f['observacoes'] ?? null,
                responsavelId: ctype_digit((string) ($f['responsavel_id'] ?? '')) ? (int) $f['responsavel_id'] : null,
                onvioId: $this->onvioOrigem,
            ), auth()->user());
            if ($this->onvioOrigem !== null) {
                // O aviso do Onvio virou solicitação e foi conferido: o sino do topo atualiza sem recarregar.
                $this->dispatch('onvio-atualizado');
            }
            $this->abrir($s->id);
            $this->mensagem = 'Solicitação registrada'.($s->prazo ? ' — prazo '.$s->prazo->format('d/m/Y').'.' : ' — sem prazo até a documentação ficar completa.');
        } catch (SolicitacaoException $e) {
            $this->erro = $e->getMessage();
        }
    }

    public function abrir(int $id): void
    {
        $s = Solicitacao::query()->findOrFail($id);
        Gate::authorize('view', $s);
        $this->reset(['mensagem', 'erro']);
        $this->carregar($s);
    }

    public function salvar(AtualizarSolicitacao $atualizar): void
    {
        abort_unless($this->modo === 'editar' && $this->solicitacaoId !== null, 400);
        $s = Solicitacao::query()->findOrFail($this->solicitacaoId);
        Gate::authorize('update', $s);
        $f = $this->form;
        $data = fn (string $k) => ($f[$k] ?? '') === '' ? null : (string) $f[$k];
        try {
            $gravou = $atualizar->executar($s->id, auth()->user(), new AlteracaoSolicitacao(
                versao: (string) $this->versao,
                status: (string) ($f['status'] ?? ''),
                funcionarioNome: (string) ($f['funcionario_nome'] ?? ''),
                canal: (string) ($f['canal'] ?? ''),
                titulo: $f['titulo'] ?? null,
                observacoes: $f['observacoes'] ?? null,
                documentacaoPendente: $f['documentacao_pendente'] ?? null,
                documentacaoCompletaEm: $data('documentacao_completa_em'),
                responsavelId: ctype_digit((string) ($f['responsavel_id'] ?? '')) ? (int) $f['responsavel_id'] : null,
                empresaId: ctype_digit((string) ($f['empresa_id'] ?? '')) ? (int) $f['empresa_id'] : null,
                recebidaEm: $data('recebida_em'),
                dataConclusao: $data('data_conclusao'),
                entregaConfirmada: (bool) ($f['entrega_confirmada'] ?? false),
                semEtapaEntrega: (bool) ($f['sem_etapa_entrega'] ?? false),
                motivo: $f['motivo'] ?? null,
            ));
            $this->carregar($s->fresh());
            $this->erro = null;
            $this->mensagem = $gravou ? 'Alterações salvas.' : 'Nada para salvar.';
        } catch (SolicitacaoException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        }
    }

    public function marcarEtapa(int $ordem, bool $concluida, MarcarEtapaSolicitacao $marcar): void
    {
        abort_unless($this->modo === 'editar' && $this->solicitacaoId !== null, 400);
        $s = Solicitacao::query()->findOrFail($this->solicitacaoId);
        Gate::authorize('update', $s);
        // Não recarrega o formulário: o que foi digitado e ainda não salvo continua na tela (a versão não muda).
        try {
            $mudou = $marcar->executar($s->id, $ordem, $concluida, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($concluida ? 'Etapa marcada.' : 'Etapa desmarcada.') : 'A etapa já estava assim.';
        } catch (SolicitacaoException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        } finally {
            $this->rodadaEtapas++;
        }
    }

    /**
     * Check "Revisado" da revisão interna (02/12/2026). Não recarrega o formulário (o que foi digitado continua).
     * A versão não muda: marcar "Revisado" não altera updated_at (como as etapas).
     */
    public function marcarRevisado(bool $revisado, MarcarRevisadoSolicitacao $marcar): void
    {
        abort_unless($this->modo === 'editar' && $this->solicitacaoId !== null, 400);
        $s = Solicitacao::query()->findOrFail($this->solicitacaoId);
        Gate::authorize('update', $s);
        try {
            $mudou = $marcar->executar($s->id, $revisado, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($revisado ? 'Marcada como revisada.' : '“Revisado” desmarcado.') : '“Revisado” já estava assim.';
        } catch (SolicitacaoException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        } finally {
            $this->rodadaRevisado++;
        }
    }

    /** Check "Auditado" da auditoria (08/12/2026): auditor da empresa ou gerência. Não recarrega o formulário. */
    public function marcarAuditado(bool $auditado, MarcarAuditadoSolicitacao $marcar): void
    {
        abort_unless($this->modo === 'editar' && $this->solicitacaoId !== null, 400);
        $s = Solicitacao::query()->findOrFail($this->solicitacaoId);
        Gate::authorize('auditar', $s);
        try {
            $mudou = $marcar->executar($s->id, $auditado, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($auditado ? 'Marcada como auditada.' : '“Auditado” desmarcado.') : '“Auditado” já estava assim.';
        } catch (SolicitacaoException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        } finally {
            $this->rodadaAuditado++;
        }
    }

    /** Devolução pela auditoria (08/12/2026): revisão interna → em andamento, com motivo. */
    public function devolverAuditoria(DevolverAuditoriaSolicitacao $devolver): void
    {
        abort_unless($this->modo === 'editar' && $this->solicitacaoId !== null, 400);
        $s = Solicitacao::query()->findOrFail($this->solicitacaoId);
        Gate::authorize('auditar', $s);
        try {
            $devolver->executar($s->id, $this->versao, $this->motivoDevolucao, auth()->user());
            $this->carregar($s->fresh());
            $this->motivoDevolucao = '';
            $this->erro = null;
            $this->mensagem = 'Devolvida para correção (em andamento).';
        } catch (SolicitacaoException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        }
    }

    public function fecharPainel(): void
    {
        $this->reset(['modo', 'solicitacaoId', 'versao', 'statusOriginal', 'form', 'motivoDevolucao', 'mensagem', 'erro', 'onvioOrigem']);
    }

    private function carregar(Solicitacao $s): void
    {
        $this->modo = 'editar';
        $this->solicitacaoId = $s->id;
        $this->versao = AtualizarSolicitacao::versao($s->id);
        $this->statusOriginal = $s->status;
        $this->form = [
            'status' => $s->status,
            'funcionario_nome' => $s->funcionario_nome,
            'titulo' => $s->titulo,
            'canal' => $s->canal,
            'observacoes' => $s->observacoes,
            'documentacao_pendente' => $s->documentacao_pendente,
            'documentacao_completa_em' => $s->documentacao_completa_em?->format('Y-m-d') ?? '',
            'responsavel_id' => (string) ($s->responsavel_id ?? ''),
            'empresa_id' => (string) $s->empresa_id,
            'recebida_em' => $s->recebida_em->format('Y-m-d'),
            'data_conclusao' => $s->concluida_em?->format('Y-m-d') ?? $this->dataSugerida($s) ?? now()->toDateString(),
            'entrega_confirmada' => false,
            'sem_etapa_entrega' => false,
            'motivo' => '',
        ];
    }

    /**
     * Em revisão interna, a conclusão sugere a data em que a etapa de entrega foi marcada (editável), nunca antes
     * do recebimento nem da documentação completa (a validação da conclusão recusaria).
     */
    private function dataSugerida(Solicitacao $s): ?string
    {
        if ($s->status !== Situacao::REVISAO_INTERNA || ($etapa = AtualizarSolicitacao::dataEtapaEntrega($s->id)) === null) {
            return null;
        }

        return max($etapa, ($s->documentacao_completa_em ?? $s->recebida_em)->format('Y-m-d'));
    }

    // ---------------------------------------------------------------- consulta

    private function sanearFiltros(): void
    {
        if ($this->tipo !== '' && ! array_key_exists($this->tipo, Catalogo::TIPOS)) {
            $this->tipo = '';
        }
        // "todas" (ou nada válido escolhido de propósito) = sem filtro; URL com lixo volta ao padrão.
        $lista = $this->situacoes();
        if ($lista !== []) {
            $this->situacao = SelecaoSituacoes::texto($lista);
        } elseif (! in_array(trim($this->situacao), [self::TODAS, ''], true)) {
            $this->situacao = self::PADRAO;
        } else {
            $this->situacao = self::TODAS;
        }
        if (! in_array($this->responsavel, ['', 'eu', 'nenhum'], true) && ! ctype_digit($this->responsavel)) {
            $this->responsavel = '';
        }
    }

    private function filtrar(Builder $q, string $hoje): Builder
    {
        $finais = Situacao::STATUS_FINAIS;
        $q = Indicadores::filtrarResponsavel($q, $this->responsavel === 'eu' ? (string) auth()->id() : $this->responsavel)
            ->when($this->tipo !== '', fn ($q) => $q->where('r.tipo', $this->tipo));

        if (trim($this->busca) !== '') {
            $termo = '%'.addcslashes(trim($this->busca), '\\%_').'%';
            $q->where(fn ($q) => $q->where('e.codigo', 'ilike', $termo)->orWhere('e.razao_social', 'ilike', $termo)
                ->orWhere('r.funcionario_nome', 'ilike', $termo)->orWhere('r.titulo', 'ilike', $termo));
        }

        $this->catalogoFiltros()->aplicar($q, $this->condicoesAplicadas());

        $situacoes = $this->situacoes();
        if ($situacoes === []) {
            return $q;
        }
        // OU entre as escolhidas. Status gravado casa pelo status, incluindo os vencidos (mesma regra das Rotinas).
        $status = array_values(array_intersect($situacoes, Catalogo::STATUS));

        return $q->where(function ($q) use ($situacoes, $status, $finais, $hoje) {
            if ($status !== []) {
                $q->orWhereIn('r.status', $status);
            }
            if (in_array(self::PADRAO, $situacoes, true)) {
                $q->orWhereNotIn('r.status', $finais);
            }
            if (in_array(Situacao::EM_ATRASO, $situacoes, true)) {
                $q->orWhere(fn ($q) => $q->whereNotIn('r.status', $finais)->where('r.prazo', '<', $hoje));
            }
            if (in_array('sem_prazo', $situacoes, true)) {
                $q->orWhere(fn ($q) => $q->whereNotIn('r.status', $finais)->whereNull('r.prazo'));
            }
        });
    }

    public function render()
    {
        $this->sanearFiltros();
        $this->prepararFiltrosEOrdenacao();
        $hoje = now()->toDateString();
        $base = fn () => DB::table('solicitacoes as r')->leftJoin('empresas as e', 'e.id', '=', 'r.empresa_id');

        $consulta = $this->filtrar($base(), $hoje);
        $total = (clone $consulta)->count();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min($this->pagina, $paginas);

        $lista = $consulta
            ->leftJoin('usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->select('r.id', 'r.tipo', 'r.funcionario_nome', 'r.titulo', 'r.canal', 'r.recebida_em', 'r.documentacao_completa',
                'r.documentacao_completa_em', 'r.prazo', 'r.status', 'e.codigo', 'e.razao_social', 'u.nome as responsavel')
            ->selectRaw("(r.status = 'revisao_interna' AND r.revisado_em IS NOT NULL) AS revisado")
            ->selectRaw("(r.status = 'revisao_interna' AND r.auditado_em IS NOT NULL) AS auditado")
            ->selectRaw('(SELECT count(*) FILTER (WHERE se.concluida) FROM solicitacao_etapas se WHERE se.solicitacao_id = r.id) AS etapas_ok')
            ->selectRaw('(SELECT count(*) FROM solicitacao_etapas se WHERE se.solicitacao_id = r.id) AS etapas_total')
            ->tap(fn (Builder $q) => $this->ordenacao()->aplicar($q, $this->ordem,
                fn (Builder $q) => $q->orderByRaw('r.prazo ASC NULLS LAST')->orderBy('r.recebida_em')->orderBy('r.id')))
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA)
            ->get()
            ->map(function ($s) use ($hoje) {
                $s->situacao = Situacao::de($s->prazo, $s->status, $hoje);

                return $s;
            });

        $abertas = Indicadores::filtrarResponsavel($base(), $this->responsavel === 'eu' ? (string) auth()->id() : $this->responsavel)
            ->whereNotIn('r.status', Situacao::STATUS_FINAIS);
        $totais = [
            'abertas' => (clone $abertas)->count(),
            Situacao::EM_ATRASO => (clone $abertas)->where('r.prazo', '<', $hoje)->count(),
            'sem_prazo' => (clone $abertas)->whereNull('r.prazo')->count(),
            'aguardando_documentacao' => (clone $abertas)->where('r.status', 'aguardando_documentacao')->count(),
            Situacao::REVISAO_INTERNA => (clone $abertas)->where('r.status', Situacao::REVISAO_INTERNA)->count(),
        ];

        return view('livewire.solicitacoes', [
            'lista' => $lista,
            'total' => $total,
            'paginaAtual' => $pagina,
            'paginas' => $paginas,
            'totais' => $totais,
            'situacoesEscolhidas' => $this->situacoes(),
            'podeCriar' => Gate::allows('create', Solicitacao::class),
            'responsaveis' => $this->responsaveis(),
            'painel' => $this->modo ? $this->painel() : null,
            ...$this->dadosFiltrosEOrdenacao(),
        ]);
    }

    /** Uma consulta por requisição (filtro rápido e catálogo dos avançados usam a mesma lista). */
    private function responsaveis()
    {
        return $this->responsaveisCache ??= DB::table('usuarios as u')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('u.ativo', true)->where('u.analista', true))
                ->orWhereExists(fn ($q) => $q->from('solicitacoes as s')->whereColumn('s.responsavel_id', 'u.id')))
            ->orderBy('u.nome')->get(['u.id', 'u.nome']);
    }

    // ---------------------------------------------------------------- filtros avançados e ordenação

    /** Situação calculada (em atraso = prazo < hoje e status não final), igual à coluna "Situação". */
    private static function situacaoSql(): string
    {
        return Indicadores::situacaoSql();
    }

    private const ETAPAS_OK_SQL = '(SELECT count(*) FILTER (WHERE se.concluida) FROM solicitacao_etapas se WHERE se.solicitacao_id = r.id)';

    /** Campos da lista (whitelist; tabelas: r = solicitacoes, e = empresas). */
    protected function catalogoFiltros(): FiltrosAvancados
    {
        if ($this->catalogo !== null) {
            return $this->catalogo;
        }
        $status = collect(Catalogo::STATUS)->mapWithKeys(fn ($s) => [$s => Situacao::rotulo($s)])->all();
        $hoje = now()->toDateString();

        return $this->catalogo = new FiltrosAvancados([
            CampoFiltro::numero('id', 'Nº da solicitação', 'r.id'),
            CampoFiltro::lista('tipo', 'Tipo', 'r.tipo', Catalogo::TIPOS),
            CampoFiltro::texto('empresa_codigo', 'Código da empresa', 'e.codigo'),
            CampoFiltro::texto('empresa', 'Empresa (razão social)', 'e.razao_social'),
            CampoFiltro::texto('funcionario', 'Funcionário', 'r.funcionario_nome'),
            CampoFiltro::texto('titulo', 'Título', 'r.titulo'),
            CampoFiltro::lista('canal', 'Canal', 'r.canal', Catalogo::CANAIS),
            CampoFiltro::lista('status', 'Status gravado', 'r.status', $status),
            CampoFiltro::lista('situacao', 'Situação (com em atraso)', self::situacaoSql(), [Situacao::EM_ATRASO => Situacao::rotulo(Situacao::EM_ATRASO)] + $status,
                bindings: [$hoje]),
            CampoFiltro::data('recebida_em', 'Recebida em', 'r.recebida_em'),
            CampoFiltro::simNao('documentacao', 'Documentação completa', 'r.documentacao_completa OR r.documentacao_completa_em IS NOT NULL'),
            CampoFiltro::data('documentacao_em', 'Documentação completa em', 'r.documentacao_completa_em'),
            CampoFiltro::data('prazo', 'Prazo', 'r.prazo'),
            CampoFiltro::data('concluida_em', 'Concluída em', 'r.concluida_em'),
            CampoFiltro::listaIds('responsavel', 'Responsável', 'r.responsavel_id',
                $this->responsaveis()->mapWithKeys(fn ($u) => [$u->id => $u->nome])->all(), 'Sem responsável'),
            CampoFiltro::numero('etapas', 'Etapas concluídas', self::ETAPAS_OK_SQL),
        ]);
    }

    protected function ordenacao(): Ordenacao
    {
        $status = collect(Situacao::ROTULOS)->all();

        return $this->ordenacaoCache ??= new Ordenacao([
            'id' => 'r.id',
            'tipo' => Ordenacao::porRotulo('r.tipo', Catalogo::TIPOS),
            'empresa' => 'e.razao_social',
            'funcionario' => 'r.funcionario_nome',
            'recebida_em' => 'r.recebida_em',
            'documentacao' => 'CASE WHEN r.documentacao_completa THEN r.recebida_em ELSE r.documentacao_completa_em END',
            'prazo' => 'r.prazo',
            'responsavel' => 'u.nome',
            'etapas' => self::ETAPAS_OK_SQL,
            'situacao' => [Ordenacao::porRotulo(self::situacaoSql(), $status)[0],
                [now()->toDateString(), ...Ordenacao::porRotulo('x', $status)[1]]],
        ], ['r.id']);
    }

    /** @return array<string, mixed> */
    private function painel(): array
    {
        $usuario = auth()->user();
        $gerente = $usuario->isGerente();
        $editores = User::query()->where('ativo', true)->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
            ->orderBy('nome')->get(['id', 'nome']);
        $empresas = Empresa::query()->where('ativo', true)->orderBy('razao_social')->get(['id', 'codigo', 'razao_social', 'analista_id']);

        if ($this->modo === 'nova') {
            $f = $this->form;
            $empresa = ctype_digit((string) ($f['empresa_id'] ?? '')) ? $empresas->firstWhere('id', (int) $f['empresa_id']) : null;
            $padraoId = $empresa ? Regras::responsavelPadrao((string) $f['tipo'], $empresa) : null;
            $prazo = null;
            if (($f['documentacao_completa'] ?? true) && ($f['recebida_em'] ?? '') !== '') {
                try {
                    $prazo = Regras::prazo((string) $f['recebida_em'], true, null);
                } catch (\Throwable) {
                    $prazo = null;
                }
            }

            return [
                'empresas' => $empresas,
                'editores' => $editores,
                'padrao' => $padraoId ? User::query()->find($padraoId)?->nome : null,
                'prazoPrevisto' => $prazo,
            ];
        }

        $s = Solicitacao::query()->with(['empresa.auditor', 'responsavel', 'revisadoPor', 'auditadoPor'])->findOrFail($this->solicitacaoId);
        $etapas = DB::table('solicitacao_etapas as se')->leftJoin('usuarios as u', 'u.id', '=', 'se.concluida_por')
            ->where('se.solicitacao_id', $s->id)->orderBy('se.ordem')
            ->get(['se.ordem', 'se.descricao', 'se.indica_entrega', 'se.concluida', 'se.concluida_em', 'u.nome as concluida_por']);
        $podeEditar = Gate::allows('update', $s);
        $mudouStatus = ($this->form['status'] ?? '') !== $this->statusOriginal;

        return [
            'solicitacao' => $s,
            'situacao' => Situacao::de($s->prazo, $s->status, now()->toDateString()),
            'etapas' => $etapas,
            'entregaPendente' => $etapas->first(fn ($e) => $e->indica_entrega && ! $e->concluida)?->descricao,
            'podeEditar' => $podeEditar,
            'gerente' => $gerente,
            'statusTravado' => ! $gerente && $this->statusOriginal === 'concluida',
            'etapasTravadas' => ! $podeEditar || ($s->status === 'concluida' && ! $gerente),
            'pedeMotivo' => $mudouStatus && (($this->form['status'] ?? '') === 'suspensa' || $this->statusOriginal === 'concluida'),
            'pedeConclusao' => $mudouStatus && ($this->form['status'] ?? '') === 'concluida',
            // Check "Revisado" (02/12/2026): só com o status gravado em revisão; na concluída, só o registro de quem revisou.
            'mostraRevisado' => $s->status === Situacao::REVISAO_INTERNA,
            'faltaRevisado' => $mudouStatus && ($this->form['status'] ?? '') === 'concluida'
                && $s->status === Situacao::REVISAO_INTERNA && $s->revisado_em === null,
            // Auditoria (08/12/2026): só em empresa com auditor.
            'auditada' => $auditada = $s->empresa?->auditor_id !== null,
            'mostraAuditado' => $auditada && $s->status === Situacao::REVISAO_INTERNA,
            'podeAuditar' => Gate::allows('auditar', $s),
            'faltaAuditoria' => $auditada && $mudouStatus && ($this->form['status'] ?? '') === 'concluida'
                && Auditoria::problemaAoConcluir($s->status, 'concluida', true, $s->revisado_em, $s->auditado_em) !== null,
            'recebeuIncompleta' => ! $s->documentacao_completa,
            // Empresa atual sempre entre as opções (mesmo inativa): sem ela o select mostraria outra como escolhida.
            'empresas' => $gerente ? $empresas->when($s->empresa_id && ! $empresas->contains('id', $s->empresa_id),
                fn ($c) => $c->concat([$s->empresa])) : collect(),
            'editores' => $gerente ? $editores->when($s->responsavel_id && ! $editores->contains('id', $s->responsavel_id),
                fn ($c) => $c->concat([$s->responsavel])) : collect(),
            'historico' => Historico::query()->from('historico as h')->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
                ->where('h.entidade', 'solicitacao')->where('h.entidade_id', $s->id)
                ->orderByDesc('h.ocorrido_em')->orderByDesc('h.id')->limit(20)->get(['h.*', 'u.nome as usuario_nome'])
                ->map(fn (Historico $h) => (object) [
                    'quando' => $h->ocorrido_em,
                    'quem' => $h->usuario_nome ?? 'sistema',
                    'texto' => self::descrever($h->acao, $h->valor_anterior ?? [], $h->valor_novo ?? []),
                ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $novo
     */
    public static function descrever(string $acao, array $anterior, array $novo): string
    {
        $data = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : '—';
        $rotulos = ['funcionario_nome' => 'funcionário', 'titulo' => 'título', 'observacoes' => 'observações',
            'documentacao_pendente' => 'documentação pendente', 'canal' => 'canal', 'empresa_id' => 'empresa', 'recebida_em' => 'recebimento'];

        return match ($acao) {
            'criacao' => 'Solicitação registrada ('.Catalogo::tipo($novo['tipo'] ?? '').', prazo '.$data($novo['prazo'] ?? null).')',
            'status' => 'Status: '.Situacao::rotulo($anterior['status'] ?? '?').' → '.Situacao::rotulo($novo['status'] ?? '?')
                .(isset($novo['concluida_em']) ? ' (conclusão '.$data($novo['concluida_em']).')' : '')
                .(isset($novo['sem_etapa_entrega']) ? " — concluída sem a etapa “{$novo['sem_etapa_entrega']}”" : '')
                .(($novo['devolvida_auditoria'] ?? false) ? ' — devolvida pela auditoria' : '')
                .(isset($novo['motivo']) ? " — motivo: {$novo['motivo']}" : '')
                .(($novo['revisado'] ?? null) === false ? ' — “Revisado” desmarcado' : '')
                .(($novo['auditado'] ?? null) === false ? ' — “Auditado” desmarcado' : ''),
            'etapa' => 'Etapa “'.($novo['descricao'] ?? '?').'” '.(($novo['concluida'] ?? false) ? 'marcada' : 'desmarcada'),
            'revisado' => (($novo['revisado'] ?? false) ? 'Revisão interna: marcada como revisada' : 'Revisão interna: “Revisado” desmarcado')
                .(($novo['auditado'] ?? null) === false ? ' (e “Auditado”)' : '')
                .(($novo['empresa_trocada'] ?? false) ? ' — empresa trocada' : ''),
            'auditado' => ($novo['auditado'] ?? false) ? 'Auditoria: marcada como auditada' : 'Auditoria: “Auditado” desmarcado',
            'responsavel' => 'Responsável: '.($anterior['nome'] ?? 'ninguém').' → '.($novo['nome'] ?? 'ninguém'),
            'documentacao' => 'Documentação completa em '.$data($novo['documentacao_completa_em'] ?? null).' — prazo '.$data($novo['prazo'] ?? null),
            'cadastro' => 'Alterado: '.implode(', ', array_map(fn ($c) => $rotulos[$c] ?? $c, $novo['campos'] ?? [])),
            default => ucfirst(str_replace('_', ' ', $acao)),
        };
    }
}
