<?php

namespace App\Domain\Rotinas;

use App\Domain\Prazos\Situacao;
use App\Models\Competencia;
use App\Models\Registro;
use App\Models\User;
use App\Support\TextoLivre;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Alteração em massa nas Rotinas (docs/regras-negocio.md §3, "Alteração em massa nas Rotinas", 30/11/2026).
 *
 * - Lote: confere tudo o que vale para o lote inteiro (competência aberta, permissão, seleção, status permitido,
 *   motivo, textos LGPD, data e confirmação de conclusão) antes de gravar qualquer atividade.
 * - Atividade: cada uma na sua transação — etapas primeiro (MarcarEtapa), depois status e anotações (AtualizarRegistro),
 *   com as mesmas regras da edição individual. Recusa de uma não desfaz as outras.
 * - O servidor refaz a seleção: o id tem de ser da competência e do serviço, passar em RegistroPolicy::update
 *   (inclui a carteira do colaborador) e estar na versão lida ao montar a seleção.
 * - Nunca mexe em prazo, responsável, "não aplicável" nem desfaz conclusão.
 */
class AplicarEmMassa
{
    public function __construct(
        private AtualizarRegistro $atualizar,
        private MarcarEtapa $marcar,
    ) {}

    /**
     * Confere o lote sem gravar nada.
     *
     * @throws RotinaException|AuthorizationException
     */
    public function validar(User $usuario, AlteracaoEmMassa $a, ?string $hoje = null): Competencia
    {
        $hoje ??= now()->toDateString();
        $competencia = Competencia::query()->findOrFail($a->competenciaId);
        if (! $competencia->isAberta()) {
            throw new RotinaException('Competência fechada: somente leitura. Nada foi alterado.');
        }
        Gate::forUser($usuario)->authorize('alterarEmMassa', [Registro::class, $competencia]);

        if ($a->servico === '' || ! DB::table('registros')->where('competencia_id', $competencia->id)->where('servico_codigo', $a->servico)->exists()) {
            throw new RotinaException('Escolha o serviço.');
        }
        if ($a->versoes === []) {
            throw new RotinaException('Selecione ao menos uma empresa.');
        }
        if (count($a->versoes) > AlteracaoEmMassa::LIMITE) {
            throw new RotinaException('Selecione no máximo '.AlteracaoEmMassa::LIMITE.' atividades por vez.');
        }
        if ($a->status !== null && ! in_array($a->status, AlteracaoEmMassa::STATUS, true)) {
            throw new RotinaException('Status não permitido na alteração em massa ("não aplicável" e desfazer conclusão só na edição individual).');
        }
        if (! in_array($a->pendenciasModo, AlteracaoEmMassa::MODOS_TEXTO, true) || ! in_array($a->observacoesModo, AlteracaoEmMassa::MODOS_TEXTO, true)) {
            throw new RotinaException('Opção inválida para pendências ou observações.');
        }

        $etapasDoServico = $this->etapasDoServico($a->servico);
        foreach (array_keys($a->etapas) as $etapaId) {
            if (! $etapasDoServico->has($etapaId)) {
                throw new RotinaException('Etapa inválida para este serviço.');
            }
        }

        if ($a->status === null && $a->etapas === []
            && $a->pendenciasModo === AlteracaoEmMassa::NAO_ALTERAR && $a->observacoesModo === AlteracaoEmMassa::NAO_ALTERAR) {
            throw new RotinaException('Escolha ao menos uma alteração (status, etapas, pendências ou observações).');
        }

        foreach (['Pendências' => [$a->pendenciasModo, $a->pendencias], 'Observações' => [$a->observacoesModo, $a->observacoes]] as $rotulo => [$modo, $texto]) {
            $texto = TextoLivre::normalizar($texto);
            if ($modo === AlteracaoEmMassa::ACRESCENTAR && $texto === null) {
                throw new RotinaException("{$rotulo}: informe o texto a acrescentar.");
            }
            if ($modo !== AlteracaoEmMassa::NAO_ALTERAR && ($problema = TextoLivre::problema($texto, $rotulo)) !== null) {
                throw new RotinaException($problema);
            }
        }

        if ($a->status === 'suspensa') {
            $motivo = TextoLivre::normalizar($a->motivo);
            if ($motivo === null) {
                throw new RotinaException('Informe o motivo da suspensão (vale para todas as atividades e fica no histórico).');
            }
            if (($problema = TextoLivre::problema($motivo, 'Motivo')) !== null) {
                throw new RotinaException($problema);
            }
        }

        if ($a->status === 'concluida') {
            AtualizarRegistro::validarConclusao($a->entregaConfirmada, $a->dataConclusao, $competencia, $hoje);
        }

        return $competencia;
    }

    /**
     * Atividades selecionadas (e visíveis ao usuário) que, depois de aplicar as etapas do lote, ainda ficariam sem
     * a etapa de entrega — para a tela pedir a segunda confirmação da gerência ou avisar o colaborador antes de aplicar.
     * Etapa que o próprio lote desmarca conta como não marcada.
     *
     * @param  list<int>  $ids
     * @param  array<int, bool>  $etapas
     * @return list<array{id: int, codigo: string, razao_social: string, etapa: string}>
     */
    public function semEtapaEntrega(User $usuario, int $competenciaId, string $servico, array $ids, array $etapas): array
    {
        if ($ids === []) {
            return [];
        }
        $marcadas = array_keys(array_filter($etapas));
        $desmarcadas = array_keys(array_filter($etapas, fn ($m) => ! $m));

        return Visibilidade::filtrar(DB::table('registros as r'), $usuario)
            ->join('empresas as e', 'e.id', '=', 'r.empresa_id')
            ->join('registro_etapas as re', 're.registro_id', '=', 'r.id')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('r.competencia_id', $competenciaId)->where('r.servico_codigo', $servico)
            ->whereIn('r.id', $ids)
            ->whereNotIn('r.status', ['concluida', 'nao_aplicavel'])
            ->where('se.indica_entrega', true)
            ->where(fn (Builder $q) => $q->where('re.concluida', false)
                ->when($desmarcadas !== [], fn (Builder $q) => $q->orWhereIn('re.etapa_id', $desmarcadas)))
            ->when($marcadas !== [], fn ($q) => $q->whereNotIn('re.etapa_id', $marcadas))
            ->orderBy('e.razao_social')->orderBy('r.id')
            ->get(['r.id', 'e.codigo', 'e.razao_social', 'se.descricao as etapa'])
            ->map(fn ($l) => ['id' => (int) $l->id, 'codigo' => (string) $l->codigo, 'razao_social' => (string) $l->razao_social, 'etapa' => (string) $l->etapa])
            ->all();
    }

    /**
     * Atividades selecionadas (e visíveis ao usuário) em revisão interna sem "Revisado" (02/12/2026): concluir em massa
     * as recusa. A tela lista na confirmação, antes de aplicar.
     *
     * @param  list<int>  $ids
     * @return list<array{id: int, codigo: string, razao_social: string}>
     */
    public function semRevisado(User $usuario, int $competenciaId, string $servico, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Visibilidade::filtrar(DB::table('registros as r'), $usuario)
            ->join('empresas as e', 'e.id', '=', 'r.empresa_id')
            ->where('r.competencia_id', $competenciaId)->where('r.servico_codigo', $servico)
            ->whereIn('r.id', $ids)
            ->where('r.status', Situacao::REVISAO_INTERNA)->whereNull('r.revisado_em')
            ->orderBy('e.razao_social')->orderBy('r.id')
            ->get(['r.id', 'e.codigo', 'e.razao_social'])
            ->map(fn ($l) => ['id' => (int) $l->id, 'codigo' => (string) $l->codigo, 'razao_social' => (string) $l->razao_social])
            ->all();
    }

    /**
     * Atividades selecionadas (e visíveis ao usuário) de empresa com auditor que não estão em revisão com "Revisado"
     * e "Auditado" (08/12/2026): concluir em massa as recusa. As em revisão sem "Revisado" já saem em semRevisado().
     *
     * @param  list<int>  $ids
     * @return list<array{id: int, codigo: string, razao_social: string}>
     */
    public function semAuditoria(User $usuario, int $competenciaId, string $servico, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Visibilidade::filtrar(DB::table('registros as r'), $usuario)
            ->join('empresas as e', 'e.id', '=', 'r.empresa_id')
            ->where('r.competencia_id', $competenciaId)->where('r.servico_codigo', $servico)
            ->whereIn('r.id', $ids)
            ->whereNotNull('e.auditor_id')
            ->whereNotIn('r.status', ['concluida', 'nao_aplicavel'])
            ->where(fn (Builder $q) => $q->where('r.status', '<>', Situacao::REVISAO_INTERNA)
                ->orWhere(fn (Builder $q) => $q->whereNotNull('r.revisado_em')->whereNull('r.auditado_em')))
            ->orderBy('e.razao_social')->orderBy('r.id')
            ->get(['r.id', 'e.codigo', 'e.razao_social'])
            ->map(fn ($l) => ['id' => (int) $l->id, 'codigo' => (string) $l->codigo, 'razao_social' => (string) $l->razao_social])
            ->all();
    }

    /**
     * @return ResultadoEmMassa aplicadas, sem alteração e recusadas (com motivo)
     *
     * @throws RotinaException|AuthorizationException lote inteiro recusado, nada gravado
     */
    public function executar(User $usuario, AlteracaoEmMassa $a, ?string $hoje = null): ResultadoEmMassa
    {
        $hoje ??= now()->toDateString();
        $competencia = $this->validar($usuario, $a, $hoje);
        $lote = (string) Str::uuid();
        $etapasDoServico = $this->etapasDoServico($a->servico);
        $tiposEspecificos = $etapasDoServico->pluck('tipo_folha')->filter()->unique()->values()->all();

        $ids = array_map('intval', array_keys($a->versoes));
        // Uma consulta para o lote: só atividades desta competência e serviço que o usuário vê têm nome na tela.
        // Id forjado (outra carteira, outro serviço ou outra competência) aparece só como "Atividade #id".
        $doServico = fn () => DB::table('registros as r')->whereIn('r.id', $ids)
            ->where('r.competencia_id', $competencia->id)->where('r.servico_codigo', $a->servico);
        $visiveis = Visibilidade::filtrar($doServico(), $usuario)->join('empresas as e', 'e.id', '=', 'r.empresa_id')
            ->get(['r.id', 'e.codigo', 'e.razao_social'])->keyBy(fn ($l) => (int) $l->id);
        $existentes = $doServico()->pluck('r.id')->map(fn ($id) => (int) $id)->flip();
        // Ordem estável na tela de resultado: razão social, depois id.
        usort($ids, fn ($x, $y) => [($visiveis[$x]->razao_social ?? "\u{FFFF}"), $x] <=> [($visiveis[$y]->razao_social ?? "\u{FFFF}"), $y]);

        $resultado = new ResultadoEmMassa($lote);
        foreach ($ids as $id) {
            $linha = [
                'id' => $id,
                'codigo' => (string) ($visiveis[$id]->codigo ?? '—'),
                'razao_social' => (string) ($visiveis[$id]->razao_social ?? "Atividade #{$id}"),
            ];
            if (! $existentes->has($id)) {
                $resultado->recusadas[] = $linha + ['motivo' => 'A atividade não é desta competência e deste serviço.'];

                continue;
            }
            if (! $visiveis->has($id)) {
                $resultado->recusadas[] = $linha + ['motivo' => 'Atividade fora da sua carteira.'];

                continue;
            }
            try {
                $mudou = DB::transaction(fn () => $this->aplicarNaAtividade(
                    $id, $a->versoes[$id] ?? null, $usuario, $a, $competencia, $etapasDoServico, $tiposEspecificos, $lote, $hoje));
                $mudou ? $resultado->aplicadas[] = $linha : $resultado->semAlteracao[] = $linha;
            } catch (RotinaException $e) {
                $resultado->recusadas[] = $linha + ['motivo' => $e->getMessage()];
            } catch (AuthorizationException) {
                $resultado->recusadas[] = $linha + ['motivo' => 'Sem permissão para alterar esta atividade.'];
            } catch (QueryException $e) {
                // Só o código técnico: a mensagem do banco pode trazer valores (pendências, observações).
                Log::warning('Alteração em massa: erro de banco numa atividade', ['lote' => $lote, 'registro_id' => $id, 'sqlstate' => $e->getCode()]);
                $resultado->recusadas[] = $linha + ['motivo' => 'Erro ao gravar esta atividade; nada foi alterado nela. Tente de novo ou use a edição individual.'];
            }
        }

        return $resultado;
    }

    /**
     * Uma atividade, dentro da transação dela: tudo ou nada.
     *
     * @param  Collection<int, object>  $etapasDoServico
     * @param  list<string>  $tiposEspecificos
     */
    private function aplicarNaAtividade(int $id, ?string $versao, User $usuario, AlteracaoEmMassa $a, Competencia $competencia,
        Collection $etapasDoServico, array $tiposEspecificos, string $lote, string $hoje): bool
    {
        $registro = Registro::query()->lockForUpdate()
            ->where('competencia_id', $competencia->id)->where('servico_codigo', $a->servico)->find($id);
        if ($registro === null) {
            throw new RotinaException('A atividade não é desta competência e deste serviço.');
        }
        $registro->setRelation('competencia', Competencia::query()->sharedLock()->findOrFail($registro->competencia_id));
        // Confere de novo a carteira com a linha travada (pode ter mudado desde o início do lote).
        if (! Visibilidade::podeVer($usuario, $registro)) {
            throw new RotinaException('Atividade fora da sua carteira.');
        }

        // Daqui em diante a Policy (aqui, em MarcarEtapa e em AtualizarRegistro) reaproveita essa conferência.
        return Visibilidade::confirmadaDurante($usuario, $registro, fn () => $this->aplicarConferida(
            $registro, $versao, $usuario, $a, $etapasDoServico, $tiposEspecificos, $lote, $hoje));
    }

    /**
     * @param  Collection<int, object>  $etapasDoServico
     * @param  list<string>  $tiposEspecificos
     */
    private function aplicarConferida(Registro $registro, ?string $versao, User $usuario, AlteracaoEmMassa $a,
        Collection $etapasDoServico, array $tiposEspecificos, string $lote, string $hoje): bool
    {
        if (! Gate::forUser($usuario)->allows('update', $registro)) {
            throw new RotinaException('Sem permissão para alterar esta atividade.');
        }
        if ($versao === null) {
            throw new RotinaException('A atividade não estava na seleção montada na tela; recarregue a seleção.');
        }
        if (AtualizarRegistro::versao($registro->id) !== $versao) {
            throw new RotinaException('Alterada por outra pessoa depois que a seleção foi montada; recarregue a seleção.');
        }

        if ($a->status !== null && $a->status !== $registro->status) {
            if ($registro->status === 'nao_aplicavel') {
                throw new RotinaException('Atividade não aplicável: tornar aplicável só na edição individual (gerência).');
            }
            if ($registro->status === 'concluida') {
                throw new RotinaException($usuario->isGerente()
                    ? 'Atividade concluída: desfazer a conclusão só na edição individual.'
                    : 'Atividade concluída: só a gerência altera, e na edição individual.');
            }
        }

        $mudou = false;
        foreach ($this->etapasDaAtividade($registro, $a->etapas, $etapasDoServico, $tiposEspecificos) as $etapaId => $marcar) {
            $mudou = $this->marcar->executar($registro->id, $etapaId, $marcar, $usuario, $lote) || $mudou;
        }

        $mudou = $this->atualizar->executar($registro->id, $usuario, new AlteracaoRegistro(
            versao: $versao,
            status: $a->status ?? $registro->status,
            pendencias: $this->texto($registro->pendencias, $a->pendenciasModo, $a->pendencias),
            observacoes: $this->texto($registro->observacoes, $a->observacoesModo, $a->observacoes),
            responsavelId: $registro->responsavel_id,
            dataConclusao: $a->dataConclusao,
            entregaConfirmada: $a->entregaConfirmada,
            semEtapaEntrega: $usuario->isGerente() && in_array($registro->id, $a->semEtapaEntrega, true),
            motivo: $a->status === 'suspensa' ? $a->motivo : null,
            lote: $lote,
        ), $hoje) || $mudou;

        return $mudou;
    }

    /**
     * Etapas do lote que valem para esta atividade: as do grupo do tipo de folha dela (§4: algumas etapas são
     * específicas por tipo). Etapas escolhidas só para outro tipo de folha são ignoradas; se o lote escolheu etapas
     * e nenhuma é do tipo desta atividade, ou se uma do tipo dela não está no checklist, a atividade é recusada.
     *
     * @param  array<int, bool>  $escolhidas
     * @param  Collection<int, object>  $etapasDoServico
     * @param  list<string>  $tiposEspecificos
     * @return array<int, bool>
     */
    private function etapasDaAtividade(Registro $registro, array $escolhidas, Collection $etapasDoServico, array $tiposEspecificos): array
    {
        if ($escolhidas === []) {
            return [];
        }
        if ($registro->status === 'nao_aplicavel') {
            throw new RotinaException('Atividade não aplicável: as etapas não se aplicam.');
        }

        $grupo = in_array($registro->tipo_folha, $tiposEspecificos, true) ? $registro->tipo_folha : null;
        $checklist = DB::table('registro_etapas')->where('registro_id', $registro->id)->pluck('etapa_id')->map(fn ($e) => (int) $e)->flip();

        $valem = [];
        foreach ($escolhidas as $etapaId => $marcar) {
            $etapa = $etapasDoServico[$etapaId];
            if ($etapa->tipo_folha !== $grupo) {
                continue;
            }
            if (! $checklist->has($etapaId)) {
                throw new RotinaException("A etapa “{$etapa->descricao}” não existe no checklist desta atividade (tipo de folha {$registro->tipo_folha}).");
            }
            $valem[$etapaId] = $marcar;
        }

        if ($valem === []) {
            $nomes = collect(array_keys($escolhidas))->map(fn ($e) => $etapasDoServico[$e]->descricao)->unique()->implode('”, “');
            throw new RotinaException("Etapa inexistente no tipo de folha desta atividade ({$registro->tipo_folha}): “{$nomes}”.");
        }

        return $valem;
    }

    /** Novo valor de pendências/observações conforme a opção do lote. */
    private function texto(?string $atual, string $modo, ?string $informado): ?string
    {
        $informado = TextoLivre::normalizar($informado);
        $atual = TextoLivre::normalizar($atual);

        return match ($modo) {
            AlteracaoEmMassa::SUBSTITUIR => $informado,
            AlteracaoEmMassa::ACRESCENTAR => $atual === null ? $informado : $atual."\n".$informado,
            default => $atual,
        };
    }

    /** @return Collection<int, object> etapas do serviço por id (id, tipo_folha, descricao, indica_entrega) */
    private function etapasDoServico(string $servico): Collection
    {
        return DB::table('servico_etapas')->where('servico_codigo', $servico)
            ->orderByRaw('tipo_folha NULLS FIRST')->orderBy('ordem')
            ->get(['id', 'tipo_folha', 'descricao', 'indica_entrega'])
            ->keyBy(fn ($e) => (int) $e->id);
    }
}
