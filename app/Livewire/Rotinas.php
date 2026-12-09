<?php

namespace App\Livewire;

use App\Domain\Clientes\SalvarCliente;
use App\Domain\Competencias\CompetenciaEscolhida;
use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Domain\Rotinas\AlteracaoEmMassa;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AplicarEmMassa;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\DevolverAuditoria;
use App\Domain\Rotinas\Indicadores;
use App\Domain\Rotinas\MarcarAuditado;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\MarcarRevisado;
use App\Domain\Rotinas\RotinaException;
use App\Domain\Rotinas\Visibilidade;
use App\Livewire\Concerns\FiltrosEOrdenacao;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\Servico;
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
 * Rotinas da competência: quadro empresa × serviço com filtros e painel de edição da atividade
 * (status, etapas, pendências, observações, responsável e histórico).
 * Permissões: RegistroPolicy + regras de AtualizarRegistro/MarcarEtapa; o banco recusa competência fechada.
 * Colaborador vê só a sua carteira (Visibilidade): quadro, totais, filtros e o link ?atividade= respeitam isso.
 * Alteração em massa (30/11/2026): modo próprio na tela, aplicado por AplicarEmMassa.
 * Filtros avançados e ordenação (02/12/2026): campos da empresa filtram a linha; campos da atividade valem como os
 * filtros de célula (com serviço escolhido, para aquele serviço; senão, a empresa aparece se alguma atividade atender
 * a todas as condições da atividade, e as demais células ficam esmaecidas). Sempre dentro de Visibilidade::filtrar.
 */
#[Title('Rotinas — Logic DP')]
class Rotinas extends Component
{
    use FiltrosEOrdenacao;

    private const POR_PAGINA = 30;

    private ?FiltrosAvancados $catalogo = null;

    private ?Ordenacao $ordenacaoCache = null;

    private ?Collection $servicosCache = null;

    private ?Collection $responsaveisCache = null;

    private ?Competencia $competenciaCache = null;

    #[Locked]
    public int $competenciaId;

    #[Url(except: '')]
    public string $busca = '';

    #[Url(except: '')]
    public string $servico = '';

    /**
     * Situações escolhidas, separadas por vírgula (OU entre elas; '' = todas): status gravados (incluindo os vencidos),
     * em_atraso (calculado), aguardando_validacao e aguardando_auditoria. Ver SITUACOES.
     */
    #[Url(except: '')]
    public string $situacao = '';

    /** Opções do filtro de situação, na ordem da tela. */
    public const SITUACOES = [Situacao::EM_ATRASO, 'pendente', 'em_andamento', 'aguardando_documentacao', Indicadores::AGUARDANDO_VALIDACAO,
        Situacao::REVISAO_INTERNA, Indicadores::AGUARDANDO_AUDITORIA, 'concluida', 'suspensa', 'nao_aplicavel'];

    /** '' todos · 'eu' · 'nenhum' · id do usuário */
    #[Url(except: '')]
    public string $responsavel = '';

    #[Url(except: '')]
    public string $tipoFolha = '';

    #[Url(except: 1)]
    public int $pagina = 1;

    // ---- painel da atividade selecionada
    #[Locked]
    public ?int $registroId = null;

    #[Locked]
    public ?string $versao = null;

    #[Locked]
    public ?string $statusOriginal = null;

    public string $status = '';

    public ?string $pendencias = null;

    public ?string $observacoes = null;

    public string $responsavelId = '';

    public ?string $dataConclusao = null;

    public bool $entregaConfirmada = false;

    public bool $semEtapaEntrega = false;

    public string $motivo = '';

    public ?string $mensagem = null;

    public ?string $erro = null;

    /**
     * Muda a cada clique numa etapa: entra no wire:key das caixas para o Livewire trocar o elemento inteiro
     * e a caixa mostrar sempre o que está gravado (o morph só mexe no atributo "checked", não no estado da caixa).
     */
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

    // ---- alteração em massa
    /** '' fora do modo · selecao · confirmacao · resultado */
    #[Locked]
    public string $massaPasso = '';

    public string $massaServico = '';

    /**
     * Atividades que podem ser escolhidas (visíveis, do serviço, com os filtros da tela), lidas ao montar a seleção.
     *
     * @var list<array{id: int, codigo: string, razao_social: string, tipo_folha: string, status: string}>
     */
    #[Locked]
    public array $massaAtividades = [];

    /** @var array<int, string|null> id → versão (updated_at) lida ao montar a seleção: trava otimista do lote */
    #[Locked]
    public array $massaVersoes = [];

    /** @var list<string|int> ids marcados no navegador (o servidor confere cada um) */
    public array $massaSelecionadas = [];

    /** '' = não alterar */
    public string $massaStatus = '';

    /** @var array<int|string, string> etapa → '' (não alterar) · marcar · desmarcar */
    public array $massaEtapas = [];

    public string $massaPendenciasModo = AlteracaoEmMassa::NAO_ALTERAR;

    public ?string $massaPendencias = null;

    public string $massaObservacoesModo = AlteracaoEmMassa::NAO_ALTERAR;

    public ?string $massaObservacoes = null;

    public string $massaMotivo = '';

    public ?string $massaDataConclusao = null;

    public bool $massaEntregaConfirmada = false;

    public bool $massaSemEtapaEntrega = false;

    /** @var array{empresas: list<array<string, mixed>>, semEntrega: list<array<string, mixed>>, semRevisado: list<array<string, mixed>>, semAuditoria: list<array<string, mixed>>} */
    #[Locked]
    public array $massaConfirmacao = ['empresas' => [], 'semEntrega' => [], 'semRevisado' => [], 'semAuditoria' => []];

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $massaResultado = null;

    public ?string $massaErro = null;

    public ?string $massaAviso = null;

    /** Assinatura do lote mostrado na confirmação: aplicar recusa (409) se o formulário mudou depois da revisão. */
    #[Locked]
    public ?string $massaAssinatura = null;

    public function mount(Competencia $competencia): void
    {
        Gate::authorize('viewAny', Competencia::class);
        $this->competenciaId = $competencia->id;
        CompetenciaEscolhida::lembrar($competencia);

        // Link do Painel: /competencias/{id}/rotinas?atividade=ID abre a atividade (se for desta competência).
        // abrir() autoriza "view": atividade fora da carteira do colaborador dá 403.
        $atividade = request()->integer('atividade');
        if ($atividade > 0 && Registro::query()->where('competencia_id', $competencia->id)->whereKey($atividade)->exists()) {
            $this->abrir($atividade);
        }
    }

    public function updated(string $propriedade): void
    {
        if (in_array($propriedade, ['busca', 'servico', 'situacao', 'responsavel', 'tipoFolha'], true)) {
            $this->pagina = 1;
            if ($this->massaPasso === 'selecao') {
                $this->montarSelecaoMassa();
            }
        }
        if ($propriedade === 'massaServico' && $this->massaPasso === 'selecao') {
            $this->massaEtapas = [];
            $this->massaSelecionadas = [];
            $this->montarSelecaoMassa();
        }
    }

    /** Acrescenta ou retira uma situação do filtro (caixas do filtro e totais do topo). */
    public function alternarSituacao(string $situacao): void
    {
        $this->situacao = SelecaoSituacoes::alternar($this->situacao, $situacao, self::SITUACOES);
        $this->updated('situacao');
    }

    /** @return list<string> */
    private function situacoes(): array
    {
        return SelecaoSituacoes::ler($this->situacao, self::SITUACOES);
    }

    /** Filtro avançado ou ordem mudou: página 1 e, no modo de massa, a seleção é refeita com os filtros novos. */
    protected function filtrosMudaram(): void
    {
        $this->pagina = 1;
        if ($this->massaPasso === 'selecao') {
            $this->montarSelecaoMassa();
        }
    }

    public function limparFiltros(): void
    {
        $this->reset(['busca', 'servico', 'situacao', 'responsavel', 'tipoFolha', 'pagina']);
        $this->limparTodosOsAvancados();
        if ($this->massaPasso === 'selecao') {
            $this->montarSelecaoMassa();
        }
    }

    public function irParaPagina(int $pagina): void
    {
        $this->pagina = max(1, $pagina);
    }

    public function abrir(int $id): void
    {
        $registro = $this->registro($id);
        Gate::authorize('view', $registro);
        $this->reset(['mensagem', 'erro']);
        $this->carregar($registro);
    }

    // ---------------------------------------------------------------- alteração em massa

    public function iniciarMassa(): void
    {
        Gate::authorize('alterarEmMassa', [Registro::class, Competencia::query()->findOrFail($this->competenciaId)]);
        $this->fecharPainel();
        $this->sairMassa();
        $this->massaPasso = 'selecao';
        $this->massaServico = $this->servico;
        $this->montarSelecaoMassa();
    }

    public function sairMassa(): void
    {
        $this->reset(['massaPasso', 'massaServico', 'massaAtividades', 'massaVersoes', 'massaSelecionadas', 'massaConfirmacao',
            'massaResultado', 'massaErro', 'massaAviso', 'massaAssinatura']);
        $this->limparFormularioMassa();
    }

    /** Marca as do filtro, até o limite do lote. */
    public function marcarTodasMassa(): void
    {
        $todas = array_map(fn ($a) => (string) $a['id'], $this->massaAtividades);
        $this->massaSelecionadas = array_slice($todas, 0, AlteracaoEmMassa::LIMITE);
        $this->massaAviso = count($todas) > AlteracaoEmMassa::LIMITE
            ? 'Marcadas as primeiras '.AlteracaoEmMassa::LIMITE.' de '.count($todas).' (máximo por lote). Aplique e faça outro lote com as demais.'
            : null;
    }

    public function desmarcarTodasMassa(): void
    {
        $this->massaSelecionadas = [];
        $this->massaAviso = null;
    }

    /** Confere o lote (sem gravar) e mostra a confirmação com as empresas escolhidas. */
    public function revisarMassa(AplicarEmMassa $aplicar): void
    {
        abort_unless($this->massaPasso === 'selecao', 409);
        $this->massaErro = null;
        try {
            $alteracao = $this->alteracaoEmMassa();
            $aplicar->validar(auth()->user(), $alteracao);
        } catch (RotinaException $e) {
            $this->massaErro = $e->getMessage();

            return;
        }

        $nomes = collect($this->massaAtividades)->keyBy('id');
        $this->massaConfirmacao = [
            'empresas' => collect(array_keys($alteracao->versoes))
                ->map(fn ($id) => $nomes[$id] ?? ['id' => $id, 'codigo' => '—', 'razao_social' => "Atividade #{$id}"])
                ->sortBy('razao_social')->values()->all(),
            'semEntrega' => $alteracao->status === 'concluida'
                ? $aplicar->semEtapaEntrega(auth()->user(), $this->competenciaId, $alteracao->servico, array_keys($alteracao->versoes), $alteracao->etapas)
                : [],
            // Em revisão sem "Revisado" (02/12/2026): concluir recusa — avisa antes de aplicar.
            'semRevisado' => $alteracao->status === 'concluida'
                ? $aplicar->semRevisado(auth()->user(), $this->competenciaId, $alteracao->servico, array_keys($alteracao->versoes))
                : [],
            // Empresa com auditor sem a auditoria completa (08/12/2026): concluir recusa — avisa antes de aplicar.
            'semAuditoria' => $alteracao->status === 'concluida'
                ? $aplicar->semAuditoria(auth()->user(), $this->competenciaId, $alteracao->servico, array_keys($alteracao->versoes))
                : [],
        ];
        $this->massaAssinatura = $alteracao->assinatura();
        $this->massaSemEtapaEntrega = false;
        $this->massaPasso = 'confirmacao';
    }

    public function voltarMassa(): void
    {
        $this->massaErro = null;
        $this->massaAssinatura = null;
        $this->massaPasso = 'selecao';
        $this->montarSelecaoMassa();
    }

    public function aplicarMassa(AplicarEmMassa $aplicar): void
    {
        abort_unless($this->massaPasso === 'confirmacao', 409);
        $alteracao = $this->alteracaoEmMassa(comSegundaConfirmacao: true);
        // O que vai ser aplicado tem de ser exatamente o que foi revisado (formulário mexido depois da confirmação).
        abort_unless($this->massaAssinatura !== null && hash_equals($this->massaAssinatura, $alteracao->assinatura()), 409);
        $this->massaErro = null;
        try {
            $resultado = $aplicar->executar(auth()->user(), $alteracao);
        } catch (RotinaException $e) {
            $this->massaErro = $e->getMessage();

            return;
        }

        $this->massaResultado = $resultado->toArray();
        $this->massaAssinatura = null;
        $this->massaPasso = 'resultado';
        $this->massaSelecionadas = [];
        $this->montarSelecaoMassa();   // versões novas para o próximo lote
    }

    /** Depois do resultado: outro lote do mesmo serviço, com o formulário limpo. */
    public function novaMassa(): void
    {
        $this->reset(['massaResultado', 'massaErro', 'massaAviso', 'massaConfirmacao', 'massaSelecionadas', 'massaAssinatura']);
        $this->limparFormularioMassa();
        $this->massaPasso = 'selecao';
        $this->montarSelecaoMassa();
    }

    private function limparFormularioMassa(): void
    {
        $this->reset(['massaStatus', 'massaEtapas', 'massaPendenciasModo', 'massaPendencias', 'massaObservacoesModo',
            'massaObservacoes', 'massaMotivo', 'massaEntregaConfirmada', 'massaSemEtapaEntrega']);
        $this->massaDataConclusao = now()->toDateString();
    }

    /** Lista de atividades escolhíveis: visíveis ao usuário, do serviço escolhido, com os filtros atuais da tela. */
    private function montarSelecaoMassa(): void
    {
        $this->sanearFiltros();
        if ($this->massaServico === '' || mb_strlen($this->massaServico) > 10) {
            $this->massaServico = '';
            $this->massaAtividades = [];
            $this->massaVersoes = [];
            $this->massaSelecionadas = [];

            return;
        }

        $linhas = $this->filtrarCelulas(DB::table('registros as r'), comServico: false)
            ->join('empresas as e', 'e.id', '=', 'r.empresa_id')
            ->where('r.competencia_id', $this->competenciaId)
            ->where('r.servico_codigo', $this->massaServico)
            ->tap(fn (Builder $q) => Visibilidade::filtrar($q, auth()->user()))
            ->when(trim($this->busca) !== '', fn (Builder $q) => $this->filtrarBusca($q))
            ->tap(fn (Builder $q) => $this->catalogoFiltros()->aplicar($q, $this->condicoesAplicadas(), 'empresa'))
            ->orderBy('e.razao_social')->orderBy('r.id')
            ->get(['r.id', 'e.codigo', 'e.razao_social', 'r.tipo_folha', 'r.status', DB::raw('r.updated_at::text AS versao')]);

        $this->massaAtividades = $linhas->map(fn ($l) => [
            'id' => (int) $l->id, 'codigo' => (string) $l->codigo, 'razao_social' => (string) $l->razao_social,
            'tipo_folha' => (string) $l->tipo_folha, 'status' => (string) $l->status,
        ])->all();
        $this->massaVersoes = $linhas->mapWithKeys(fn ($l) => [(int) $l->id => $l->versao])->all();
        $ids = array_map('strval', array_keys($this->massaVersoes));
        $this->massaSelecionadas = array_values(array_intersect(array_map('strval', $this->massaSelecionadas), $ids));
    }

    private function alteracaoEmMassa(bool $comSegundaConfirmacao = false): AlteracaoEmMassa
    {
        $versoes = [];
        foreach ($this->massaSelecionadas as $id) {
            // Só ids da seleção montada no servidor (visíveis, do serviço, com os filtros): id forjado é descartado.
            if (is_scalar($id) && ctype_digit((string) $id) && array_key_exists((int) $id, $this->massaVersoes)) {
                $versoes[(int) $id] = $this->massaVersoes[(int) $id];
            }
        }
        // Segunda confirmação da gerência: só para as atividades que a confirmação mostrou sem a etapa de entrega.
        $semEtapaEntrega = $comSegundaConfirmacao && $this->massaSemEtapaEntrega
            ? array_values(array_map(fn ($l) => (int) $l['id'], $this->massaConfirmacao['semEntrega'] ?? []))
            : [];
        $etapas = [];
        foreach ($this->massaEtapas as $etapaId => $acao) {
            if (ctype_digit((string) $etapaId) && in_array($acao, ['marcar', 'desmarcar'], true)) {
                $etapas[(int) $etapaId] = $acao === 'marcar';
            }
        }

        return new AlteracaoEmMassa(
            competenciaId: $this->competenciaId,
            servico: $this->massaServico,
            versoes: $versoes,
            status: $this->massaStatus === '' ? null : $this->massaStatus,
            etapas: $etapas,
            pendenciasModo: $this->massaPendenciasModo,
            pendencias: $this->massaPendencias,
            observacoesModo: $this->massaObservacoesModo,
            observacoes: $this->massaObservacoes,
            motivo: $this->massaMotivo,
            dataConclusao: $this->massaDataConclusao,
            entregaConfirmada: $this->massaEntregaConfirmada,
            semEtapaEntrega: $semEtapaEntrega,
        );
    }

    public function fecharPainel(): void
    {
        $this->reset(['registroId', 'versao', 'statusOriginal', 'status', 'pendencias', 'observacoes', 'responsavelId',
            'dataConclusao', 'entregaConfirmada', 'semEtapaEntrega', 'motivo', 'motivoDevolucao', 'mensagem', 'erro']);
    }

    public function salvar(AtualizarRegistro $atualizar): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('update', $registro);

        try {
            $gravou = $atualizar->executar($registro->id, auth()->user(), new AlteracaoRegistro(
                versao: (string) $this->versao,
                status: $this->status,
                pendencias: $this->pendencias,
                observacoes: $this->observacoes,
                responsavelId: $this->responsavelId === '' ? null : (int) $this->responsavelId,
                dataConclusao: $this->dataConclusao,
                entregaConfirmada: $this->entregaConfirmada,
                semEtapaEntrega: $this->semEtapaEntrega,
                motivo: $this->motivo,
            ));
            $this->carregar($registro->fresh());
            $this->erro = null;
            $this->mensagem = $gravou ? 'Alterações salvas.' : 'Nada para salvar.';
        } catch (RotinaException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        }
    }

    public function marcarEtapa(int $etapaId, bool $concluida, MarcarEtapa $marcar): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('update', $registro);

        // Não recarrega o formulário (carregar()): o que a pessoa digitou e ainda não salvou continua na tela.
        // A versão não muda: marcar etapa não altera a linha de registros.
        try {
            $mudou = $marcar->executar($registro->id, $etapaId, $concluida, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($concluida ? 'Etapa marcada.' : 'Etapa desmarcada.') : 'A etapa já estava assim.';
        } catch (RotinaException $e) {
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
    public function marcarRevisado(bool $revisado, MarcarRevisado $marcar): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('update', $registro);

        try {
            $mudou = $marcar->executar($registro->id, $revisado, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($revisado ? 'Marcada como revisada.' : '“Revisado” desmarcado.') : '“Revisado” já estava assim.';
        } catch (RotinaException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        } finally {
            $this->rodadaRevisado++;
        }
    }

    /**
     * Check "Auditado" da auditoria (08/12/2026): auditor da empresa ou gerência. Não recarrega o formulário.
     */
    public function marcarAuditado(bool $auditado, MarcarAuditado $marcar): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('auditar', $registro);

        try {
            $mudou = $marcar->executar($registro->id, $auditado, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($auditado ? 'Marcada como auditada.' : '“Auditado” desmarcado.') : '“Auditado” já estava assim.';
        } catch (RotinaException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        } finally {
            $this->rodadaAuditado++;
        }
    }

    /** Devolução pela auditoria (08/12/2026): revisão interna → em andamento, com motivo. */
    public function devolverAuditoria(DevolverAuditoria $devolver): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('auditar', $registro);

        try {
            $devolver->executar($registro->id, $this->versao, $this->motivoDevolucao, auth()->user());
            $this->carregar($registro->fresh());
            $this->motivoDevolucao = '';
            $this->erro = null;
            $this->mensagem = 'Devolvida para correção (em andamento).';
        } catch (RotinaException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        }
    }

    /** Registro desta competência (nunca de outra, mesmo que o id venha do navegador). */
    private function registro(?int $id): Registro
    {
        abort_if($id === null, 404);

        return Registro::query()->where('competencia_id', $this->competenciaId)
            ->with(['competencia', 'empresa.auditor', 'servico', 'responsavel', 'revisadoPor', 'auditadoPor'])
            ->findOrFail($id);
    }

    private function carregar(Registro $registro): void
    {
        $this->registroId = $registro->id;
        $this->versao = AtualizarRegistro::versao($registro->id);
        $this->statusOriginal = $registro->status;
        $this->status = $registro->status;
        $this->pendencias = $registro->pendencias;
        $this->observacoes = $registro->observacoes;
        $this->responsavelId = (string) ($registro->responsavel_id ?? '');
        // Em revisão interna, a conclusão sugere a data em que a etapa de entrega foi marcada (editável),
        // nunca antes do 1º dia da competência (a validação da conclusão recusaria).
        $sugerida = null;
        if ($registro->status === Situacao::REVISAO_INTERNA && ($etapa = AtualizarRegistro::dataEtapaEntrega($registro->id)) !== null) {
            $sugerida = max($etapa, $registro->competencia->referencia->format('Y-m-d'));
        }
        $this->dataConclusao = $registro->data_conclusao?->format('Y-m-d') ?? $sugerida ?? now()->toDateString();
        $this->entregaConfirmada = false;
        $this->semEtapaEntrega = false;
        $this->motivo = '';
    }

    // ---------------------------------------------------------------- consulta

    private function hoje(): string
    {
        return now()->toDateString();
    }

    /** Descarta filtro desconhecido vindo da URL (link antigo ou forjado): evita erro de enum no banco. */
    private function sanearFiltros(): void
    {
        if (! in_array($this->tipoFolha, Empresa::TIPOS_FOLHA, true)) {
            $this->tipoFolha = '';
        }
        $this->situacao = SelecaoSituacoes::texto($this->situacoes());
        if ($this->responsavel !== 'eu' && $this->responsavel !== 'nenhum' && ! ctype_digit($this->responsavel)) {
            $this->responsavel = '';
        }
        if (mb_strlen($this->servico) > 10) {
            $this->servico = '';
        }
    }

    /** Filtros que valem para cada célula (atividade). */
    private function filtrarCelulas(Builder $q, bool $comServico = true): Builder
    {
        return $q
            ->when($comServico && $this->servico !== '', fn (Builder $q) => $q->where('r.servico_codigo', $this->servico))
            ->when($this->tipoFolha !== '', fn (Builder $q) => $q->where('r.tipo_folha', $this->tipoFolha))
            ->when($this->situacoes() !== [], fn (Builder $q) => $this->filtrarSituacoes($q, $this->situacoes()))
            ->tap(fn (Builder $q) => Indicadores::filtrarResponsavel($q, $this->responsavel === 'eu' ? (string) auth()->id() : $this->responsavel))
            ->tap(fn (Builder $q) => $this->catalogoFiltros()->aplicar($q, $this->condicoesAplicadas(), 'atividade'));
    }

    /**
     * OU entre as situações escolhidas. Status gravado casa pelo status (inclui os vencidos); "em atraso" é calculado
     * (prazo < hoje e status não final); "aguardando validação" pelas etapas.
     *
     * @param  list<string>  $situacoes
     */
    private function filtrarSituacoes(Builder $q, array $situacoes): Builder
    {
        $status = array_values(array_intersect($situacoes, Situacao::STATUS));

        return $q->where(function (Builder $q) use ($situacoes, $status) {
            if ($status !== []) {
                $q->orWhereIn('r.status', $status);
            }
            if (in_array(Situacao::EM_ATRASO, $situacoes, true)) {
                $q->orWhere(fn (Builder $q) => $q->whereNotIn('r.status', Situacao::STATUS_FINAIS)->where('r.prazo', '<', $this->hoje()));
            }
            if (in_array(Indicadores::AGUARDANDO_VALIDACAO, $situacoes, true)) {
                $q->orWhereRaw(Indicadores::aguardandoValidacaoSql(), Indicadores::aguardandoValidacaoBindings());
            }
            if (in_array(Indicadores::AGUARDANDO_AUDITORIA, $situacoes, true)) {
                $q->orWhereRaw(Indicadores::aguardandoAuditoriaSql());
            }
        });
    }

    private function filtrarBusca(Builder $q): Builder
    {
        $termo = '%'.addcslashes(trim($this->busca), '\\%_').'%';

        return $q->where(fn (Builder $q) => $q->where('e.codigo', 'ilike', $termo)->orWhere('e.razao_social', 'ilike', $termo));
    }

    private function temFiltroDeCelula(): bool
    {
        return $this->servico !== '' || $this->situacao !== '' || $this->responsavel !== '' || $this->tipoFolha !== ''
            || $this->catalogoFiltros()->temEscopo($this->condicoesAplicadas(), 'atividade');
    }

    /** A competência da tela, lida uma vez por requisição (render e catálogo dos filtros). */
    private function competencia(): Competencia
    {
        return $this->competenciaCache ??= Competencia::query()->findOrFail($this->competenciaId);
    }

    public function render()
    {
        $competencia = $this->competencia();
        $hoje = $this->hoje();
        $this->sanearFiltros();
        $this->prepararFiltrosEOrdenacao();

        $servicos = $this->servicos();

        $usuario = auth()->user();
        $empresas = DB::table('empresas as e')
            ->whereExists(fn (Builder $q) => Visibilidade::filtrar($this->filtrarCelulas($q->from('registros as r')
                ->whereColumn('r.empresa_id', 'e.id')->where('r.competencia_id', $competencia->id)), $usuario))
            ->when(trim($this->busca) !== '', fn (Builder $q) => $this->filtrarBusca($q))
            ->tap(fn (Builder $q) => $this->catalogoFiltros()->aplicar($q, $this->condicoesAplicadas(), 'empresa'));

        $totalEmpresas = (clone $empresas)->count();
        $paginas = max(1, (int) ceil($totalEmpresas / self::POR_PAGINA));
        $pagina = min($this->pagina, $paginas);
        $empresas = $empresas->leftJoin('usuarios as an', 'an.id', '=', 'e.analista_id')
            ->tap(fn (Builder $q) => $this->ordenacao()->aplicar($q, $this->ordem, fn (Builder $q) => $q->orderBy('e.razao_social')->orderBy('e.id')))
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA)
            ->get(['e.id', 'e.codigo', 'e.razao_social', 'an.nome as analista_nome']);

        $celulas = $this->celulas($competencia, $empresas->pluck('id')->all(), $hoje);
        // Atividades que existem mas o usuário não vê: a célula diz "fora da sua carteira", nunca "Não aplicável".
        $ocultas = $empresas->isEmpty() ? [] : DB::table('registros as r')
            ->where('r.competencia_id', $competencia->id)->whereIn('r.empresa_id', $empresas->pluck('id'))
            ->whereIn('r.servico_codigo', $servicos->pluck('codigo'))
            ->get(['r.empresa_id', 'r.servico_codigo'])
            ->map(fn ($r) => "{$r->empresa_id}|{$r->servico_codigo}")
            ->reject(fn ($k) => $celulas->has($k))->flip()->all();
        $podeMassa = Gate::allows('alterarEmMassa', [Registro::class, $competencia]);
        if ($this->massaPasso !== '' && ! $podeMassa) {
            $this->sairMassa();   // competência fechada por outra pessoa enquanto a tela estava aberta
        }

        return view('livewire.rotinas', [
            'competencia' => $competencia,
            'competencias' => Competencia::query()->orderByDesc('referencia')->get(['id', 'referencia', 'status']),
            'servicos' => $servicos,
            'empresas' => $empresas,
            'celulas' => $celulas,
            'ocultas' => $ocultas,
            'totalEmpresas' => $totalEmpresas,
            'paginaAtual' => $pagina,
            'paginas' => $paginas,
            'totais' => $this->totais($competencia, $hoje),
            'responsaveis' => $this->responsaveis($competencia),
            'painel' => $this->registroId ? $this->painel($hoje) : null,
            'podeMassa' => $podeMassa,
            'massa' => $this->massaPasso !== '' ? $this->dadosMassa($servicos) : null,
            'situacoesEscolhidas' => $this->situacoes(),
            ...$this->dadosFiltrosEOrdenacao(),
        ]);
    }

    // ---------------------------------------------------------------- filtros avançados e ordenação

    /** @return Collection<int, object> serviços com atividades nesta competência que o usuário vê, na ordem do quadro */
    private function servicos(): Collection
    {
        return $this->servicosCache ??= DB::table('servicos as s')
            ->whereIn('s.codigo', Visibilidade::servicosVisiveis(auth()->user()))
            ->whereExists(fn (Builder $q) => $q->from('registros as r')
                ->whereColumn('r.servico_codigo', 's.codigo')->where('r.competencia_id', $this->competenciaId))
            ->orderBy('s.ordem')->get(['s.codigo', 's.nome', 's.nome_curto']);
    }

    private const ETAPAS_OK_SQL = '(SELECT count(*) FILTER (WHERE re.concluida) FROM registro_etapas re WHERE re.registro_id = r.id)';

    /**
     * Campos (whitelist): "empresa" (e = empresas) filtra a linha; "atividade" (r = registros) vale para as células.
     * Opções de responsável: só quem aparece nas atividades que o usuário vê.
     */
    protected function catalogoFiltros(): FiltrosAvancados
    {
        if ($this->catalogo !== null) {
            return $this->catalogo;
        }
        $status = collect(Situacao::STATUS)->mapWithKeys(fn ($s) => [$s => Situacao::rotulo($s)])->all();
        $competencia = $this->competencia();
        // Só analistas de empresas com alguma atividade que o usuário vê nesta competência (não revela outras carteiras).
        $analistas = DB::table('usuarios as u')
            ->whereExists(fn (Builder $q) => $q->from('empresas as ea')->whereColumn('ea.analista_id', 'u.id')
                ->whereExists(fn (Builder $r) => Visibilidade::filtrar($r->from('registros as r')
                    ->whereColumn('r.empresa_id', 'ea.id')->where('r.competencia_id', $competencia->id), auth()->user())))
            ->orderBy('u.nome')->pluck('u.nome', 'u.id')->all();

        return $this->catalogo = new FiltrosAvancados([
            CampoFiltro::texto('codigo', 'Código', 'e.codigo', 'empresa'),
            CampoFiltro::texto('razao_social', 'Razão social', 'e.razao_social', 'empresa'),
            CampoFiltro::texto('grupo', 'Grupo', 'e.grupo', 'empresa'),
            CampoFiltro::numero('funcionarios', 'Funcionários', 'e.qtd_funcionarios', escopo: 'empresa'),
            CampoFiltro::listaIds('analista', 'Analista', 'e.analista_id', $analistas, 'Sem analista', escopo: 'empresa'),
            CampoFiltro::lista('servico', 'Serviço', 'r.servico_codigo', $this->servicos()->pluck('nome', 'codigo')->all(), escopo: 'atividade'),
            CampoFiltro::lista('tipo_folha', 'Tipo de folha', 'r.tipo_folha', array_combine(Empresa::TIPOS_FOLHA, Empresa::TIPOS_FOLHA), escopo: 'atividade'),
            CampoFiltro::lista('status', 'Status gravado', 'r.status', $status, escopo: 'atividade'),
            CampoFiltro::lista('situacao', 'Situação (com em atraso)', Indicadores::situacaoSql(),
                [Situacao::EM_ATRASO => Situacao::rotulo(Situacao::EM_ATRASO)] + $status, bindings: [$this->hoje()], escopo: 'atividade'),
            CampoFiltro::data('prazo', 'Prazo', 'r.prazo', 'atividade'),
            CampoFiltro::data('data_conclusao', 'Data de conclusão', 'r.data_conclusao', 'atividade'),
            CampoFiltro::listaIds('responsavel', 'Responsável', 'r.responsavel_id',
                $this->responsaveis($competencia)->pluck('nome', 'id')->all(), 'Sem responsável', escopo: 'atividade'),
            CampoFiltro::numero('etapas', 'Etapas concluídas', self::ETAPAS_OK_SQL, escopo: 'atividade'),
        ]);
    }

    /**
     * Colunas da empresa (código, razão social, tipo de folha da competência, analista) e, por serviço, o prazo da
     * célula daquela coluna ("prazo_<serviço>"; só da atividade que o usuário vê; sem atividade/prazo = por último).
     */
    protected function ordenacao(): Ordenacao
    {
        if ($this->ordenacaoCache !== null) {
            return $this->ordenacaoCache;
        }
        // Tipo de folha da competência, só das atividades que o usuário vê (como o prazo por serviço).
        $tipo = Visibilidade::filtrar(DB::table('registros as rt')->selectRaw('min(rt.tipo_folha::text)')
            ->whereColumn('rt.empresa_id', 'e.id')->where('rt.competencia_id', $this->competenciaId), auth()->user(), 'rt');
        $colunas = [
            'codigo' => 'e.codigo',
            'razao_social' => 'e.razao_social',
            'tipo_folha' => [$tipo->toSql(), $tipo->getBindings()],
            'analista' => 'an.nome',
        ];
        foreach ($this->servicos() as $s) {
            $sub = Visibilidade::filtrar(DB::table('registros as ro')->select('ro.prazo')
                ->whereColumn('ro.empresa_id', 'e.id')->where('ro.competencia_id', $this->competenciaId)
                ->where('ro.servico_codigo', $s->codigo)->limit(1), auth()->user(), 'ro');
            $colunas['prazo_'.$s->codigo] = [$sub->toSql(), $sub->getBindings()];
        }

        return $this->ordenacaoCache = new Ordenacao($colunas, ['e.id']);
    }

    /**
     * Etapas do serviço escolhido, agrupadas por tipo de folha quando o serviço tem etapas específicas (§4).
     *
     * @param  Collection<int, object>  $servicos
     * @return array<string, mixed>
     */
    private function dadosMassa(Collection $servicos): array
    {
        $etapas = $this->massaServico === '' ? collect() : DB::table('servico_etapas')
            ->where('servico_codigo', $this->massaServico)
            ->orderByRaw('tipo_folha NULLS FIRST')->orderBy('ordem')
            ->get(['id', 'tipo_folha', 'descricao', 'indica_entrega']);
        $especificos = $etapas->pluck('tipo_folha')->filter()->unique()->values();
        $grupos = $etapas->groupBy(fn ($e) => $e->tipo_folha ?? '')
            ->mapWithKeys(fn ($lista, $tipo) => [
                ($tipo === '' ? ($especificos->isEmpty() ? 'Etapas' : 'Demais tipos de folha (exceto '.$especificos->implode(', ').')') : "Tipo de folha {$tipo}") => $lista,
            ]);

        return [
            'servicos' => $servicos,
            'nomeServico' => $servicos->firstWhere('codigo', $this->massaServico)?->nome,
            'grupos' => $grupos,
            'porTipo' => $especificos->isNotEmpty(),
            'gerente' => auth()->user()->isGerente(),
        ];
    }

    /**
     * @param  list<int>  $empresaIds
     * @return Collection<string, object> chave "empresa|servico"
     */
    private function celulas(Competencia $competencia, array $empresaIds, string $hoje): Collection
    {
        if ($empresaIds === []) {
            return collect();
        }

        $base = fn () => Visibilidade::filtrar(DB::table('registros as r')
            ->where('r.competencia_id', $competencia->id)
            ->whereIn('r.empresa_id', $empresaIds), auth()->user());

        $destacados = $this->temFiltroDeCelula()
            ? $this->filtrarCelulas($base())->pluck('r.id')->flip()
            : null;

        return $base()
            ->leftJoin('usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->select('r.id', 'r.empresa_id', 'r.servico_codigo', 'r.status', 'r.prazo', 'r.tipo_folha', 'u.nome as responsavel')
            ->selectRaw("(r.status = 'revisao_interna' AND r.revisado_em IS NOT NULL) AS revisado")
            ->selectRaw("(r.status = 'revisao_interna' AND r.auditado_em IS NOT NULL) AS auditado")
            ->selectRaw('(SELECT count(*) FILTER (WHERE re.concluida) FROM registro_etapas re WHERE re.registro_id = r.id) AS etapas_ok')
            ->selectRaw('(SELECT count(*) FROM registro_etapas re WHERE re.registro_id = r.id) AS etapas_total')
            ->selectRaw(Indicadores::aguardandoValidacaoSql().' AS aguardando_validacao', Indicadores::aguardandoValidacaoBindings())
            ->get()
            ->map(function ($c) use ($hoje, $destacados) {
                $c->situacao = Situacao::de($c->prazo, $c->status, $hoje);
                // Em atraso não substitui o status na tela: mostra o status gravado e um selo "Atrasada" no canto.
                $c->atrasada = $c->situacao === Situacao::EM_ATRASO;
                $c->exibida = $c->atrasada ? $c->status : $c->situacao;
                $c->destaque = $destacados === null || isset($destacados[$c->id]);

                return $c;
            })
            ->keyBy(fn ($c) => "{$c->empresa_id}|{$c->servico_codigo}");
    }

    /**
     * @return array<string, int> status gravado → quantidade, mais em_atraso (calculado) e aguardando_validacao
     *                            (competência inteira, sem filtros; colaborador: só a carteira dele)
     */
    private function totais(Competencia $competencia, string $hoje): array
    {
        $usuario = auth()->user();
        // Pelo status gravado (inclui os vencidos), como o filtro: o número bate com a lista ao clicar.
        // "Em atraso" é calculado à parte e pode se sobrepor aos status não finais (regras §3).
        $totais = Visibilidade::filtrar(DB::table('registros as r')->where('r.competencia_id', $competencia->id), $usuario)
            ->selectRaw('r.status::text AS situacao, count(*) AS n')
            ->groupByRaw('1')
            ->pluck('n', 'situacao')
            ->map(fn ($n) => (int) $n)
            ->all();

        $totais[Situacao::EM_ATRASO] = Visibilidade::filtrar(DB::table('registros as r')->where('r.competencia_id', $competencia->id), $usuario)
            ->whereNotIn('r.status', Situacao::STATUS_FINAIS)->where('r.prazo', '<', $hoje)
            ->count();

        $totais[Indicadores::AGUARDANDO_VALIDACAO] = Visibilidade::filtrar(DB::table('registros as r')->where('r.competencia_id', $competencia->id), $usuario)
            ->whereRaw(Indicadores::aguardandoValidacaoSql(), Indicadores::aguardandoValidacaoBindings())
            ->count();

        $totais[Indicadores::AGUARDANDO_AUDITORIA] = Visibilidade::filtrar(DB::table('registros as r')->where('r.competencia_id', $competencia->id), $usuario)
            ->whereRaw(Indicadores::aguardandoAuditoriaSql())
            ->count();

        return $totais;
    }

    /** @return Collection<int, object> responsáveis das atividades que o usuário vê na competência (inclui analistas ainda inativos) */
    private function responsaveis(Competencia $competencia): Collection
    {
        return $this->responsaveisCache ??= DB::table('usuarios as u')
            ->whereExists(fn (Builder $q) => Visibilidade::filtrar($q->from('registros as r')
                ->whereColumn('r.responsavel_id', 'u.id')->where('r.competencia_id', $competencia->id), auth()->user()))
            ->orderBy('u.nome')->get(['u.id', 'u.nome']);
    }

    /** @return array<string, mixed> */
    /** @return array<string, mixed>|null null quando o usuário deixou de ver a atividade (painel fechado) */
    private function painel(string $hoje): ?array
    {
        $registro = $this->registro($this->registroId);
        $usuario = auth()->user();
        // A carteira pode ter mudado com o painel aberto: sem "view", fecha em vez de mostrar.
        if (! Gate::allows('view', $registro)) {
            $this->fecharPainel();

            return null;
        }

        $etapas = DB::table('registro_etapas as re')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 're.concluida_por')
            ->where('re.registro_id', $registro->id)
            ->orderBy('se.ordem')
            ->get(['re.etapa_id', 're.concluida', 're.concluida_em', 'se.descricao', 'se.indica_entrega', 'u.nome as concluida_por']);

        $historico = Historico::query()
            ->from('historico as h')
            ->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
            ->where('h.entidade', 'registro')->where('h.entidade_id', $registro->id)
            ->orderByDesc('h.ocorrido_em')->orderByDesc('h.id')->limit(20)
            ->get(['h.*', 'u.nome as usuario_nome'])
            ->map(fn (Historico $h) => (object) [
                'quando' => $h->ocorrido_em,
                'quem' => $h->usuario_nome ?? 'sistema',
                'texto' => self::descrever($h->acao, $h->valor_anterior ?? [], $h->valor_novo ?? []),
            ]);

        $podeEditar = Gate::allows('update', $registro);
        $gerente = $usuario->isGerente();

        // Gerente: usuários ativos que podem editar + o responsável atual (mesmo inativo, para o select mostrar).
        $opcoesResponsavel = $gerente
            ? User::query()->where(fn ($q) => $q->where('ativo', true)->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
                ->orWhere('id', $registro->responsavel_id))->orderBy('nome')->get(['id', 'nome', 'ativo'])
            : collect();

        $mudouStatus = $this->status !== $this->statusOriginal;
        $auditada = $registro->empresa->auditor_id !== null;

        return [
            'registro' => $registro,
            'situacao' => $situacao = Situacao::de($registro->prazo, $registro->status, $hoje),
            'atrasada' => $situacao === Situacao::EM_ATRASO,
            'exibida' => $situacao === Situacao::EM_ATRASO ? $registro->status : $situacao,
            'etapas' => $etapas,
            'entregaPendente' => $etapas->first(fn ($e) => $e->indica_entrega && ! $e->concluida)?->descricao,
            'entregaMarcada' => $etapas->first(fn ($e) => $e->indica_entrega && $e->concluida)?->descricao,
            // Folha (02/12/2026): a revisão interna vem antes de "Enviada ao cliente".
            'folha' => $registro->servico_codigo === Servico::FOLHA,
            'historico' => $historico,
            'podeEditar' => $podeEditar,
            'gerente' => $gerente,
            // Colaborador não mexe em concluída nem em não aplicável (decisão 23/11/2026).
            'statusTravado' => ! $gerente && in_array($this->statusOriginal, ['concluida', 'nao_aplicavel'], true),
            'etapasTravadas' => ! $podeEditar || $registro->status === 'nao_aplicavel' || ($registro->status === 'concluida' && ! $gerente),
            'pedeMotivo' => $mudouStatus && ($this->status === 'suspensa' || $this->status === 'nao_aplicavel'
                || in_array($this->statusOriginal, ['concluida', 'nao_aplicavel'], true)),
            'pedeConclusao' => $mudouStatus && $this->status === 'concluida',
            // Check "Revisado" (02/12/2026): só com o status gravado em revisão; na concluída, só o registro de quem revisou.
            'mostraRevisado' => $registro->status === Situacao::REVISAO_INTERNA,
            'faltaRevisado' => $mudouStatus && $this->status === 'concluida'
                && $registro->status === Situacao::REVISAO_INTERNA && $registro->revisado_em === null,
            // Auditoria (08/12/2026): só em empresa com auditor.
            'auditada' => $auditada,
            'mostraAuditado' => $auditada && $registro->status === Situacao::REVISAO_INTERNA,
            'podeAuditar' => Gate::allows('auditar', $registro),
            'faltaAuditoria' => $auditada && $mudouStatus && $this->status === 'concluida'
                && Auditoria::problemaAoConcluir($registro->status, 'concluida', true, $registro->revisado_em, $registro->auditado_em) !== null,
            'opcoesResponsavel' => $opcoesResponsavel,
        ];
    }

    /**
     * Texto legível de uma linha do histórico da atividade.
     *
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $novo
     */
    public static function descrever(string $acao, array $anterior, array $novo): string
    {
        $data = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : '';

        return match ($acao) {
            'status' => 'Status: '.Situacao::rotulo($anterior['status'] ?? '?').' → '.Situacao::rotulo($novo['status'] ?? '?')
                .(isset($novo['data_conclusao']) ? ' (conclusão '.$data($novo['data_conclusao']).')' : '')
                .(isset($novo['sem_etapa_entrega']) ? " — concluída sem a etapa “{$novo['sem_etapa_entrega']}”" : '')
                .(($novo['devolvida_auditoria'] ?? false) ? ' — devolvida pela auditoria' : '')
                .(isset($novo['motivo']) ? " — motivo: {$novo['motivo']}" : '')
                .(($novo['revisado'] ?? null) === false ? ' — “Revisado” desmarcado' : '')
                .(($novo['auditado'] ?? null) === false ? ' — “Auditado” desmarcado' : ''),
            'etapa' => 'Etapa “'.($novo['descricao'] ?? '?').'” '.(($novo['concluida'] ?? false) ? 'marcada' : 'desmarcada'),
            'revisado' => (($novo['revisado'] ?? false) ? 'Revisão interna: marcada como revisada' : 'Revisão interna: “Revisado” desmarcado')
                .(($novo['auditado'] ?? null) === false ? ' (e “Auditado”)' : ''),
            'auditado' => ($novo['auditado'] ?? false) ? 'Auditoria: marcada como auditada' : 'Auditoria: “Auditado” desmarcado',
            'responsavel' => 'Responsável: '.($anterior['nome'] ?? 'ninguém').' → '.($novo['nome'] ?? 'ninguém'),
            'tipo_folha' => 'Tipo de folha: '.(SalvarCliente::ROTULOS_TIPO[$anterior['tipo_folha'] ?? ''] ?? '?')
                .' → '.(SalvarCliente::ROTULOS_TIPO[$novo['tipo_folha'] ?? ''] ?? '?').' (cadastro do cliente)'
                .(($anterior['prazo'] ?? null) !== ($novo['prazo'] ?? null)
                    ? ' — prazo '.($data($anterior['prazo'] ?? null) ?: 'nenhum').' → '.($data($novo['prazo'] ?? null) ?: 'nenhum') : '')
                .(($novo['marcacoes_perdidas'] ?? []) !== []
                    ? ' — etapas marcadas que saíram: '.implode(', ', $novo['marcacoes_perdidas']) : ''),
            'anotacoes' => implode(' e ', array_map(fn ($c) => $c === 'pendencias' ? 'Pendências' : 'Observações', $novo['campos'] ?? [])).' atualizadas',
            default => ucfirst(str_replace('_', ' ', $acao)),
        }.(isset($novo['lote']) ? ' (alteração em massa)' : '');
    }
}
