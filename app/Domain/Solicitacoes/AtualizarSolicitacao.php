<?php

namespace App\Domain\Solicitacoes;

use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Domain\Revisao\Revisado;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Edita uma solicitação, com histórico (regras §3, §5 e decisões de 23/11/2026):
 * - documentação completa em X → prazo = 1º dia útil após X; enquanto incompleta, sem prazo e "aguardando documentação";
 * - revisão interna exige a etapa de entrega marcada e a documentação completa (30/11/2026);
 * - concluir a partir da revisão exige "Revisado" marcado, para todos; mudar de status limpa o "Revisado",
 *   menos ao concluir (02/12/2026, ver Revisado);
 * - empresa com auditor (a empresa atual): concluir só a partir da revisão com "Revisado" e "Auditado", para todos;
 *   o "Auditado" segue o "Revisado" ao mudar de status; trocar a empresa de uma solicitação em revisão limpa os dois
 *   (08/12/2026, ver Auditoria);
 * - concluir exige confirmação de entrega e data; sem a etapa de entrega marcada, só gerente (2ª confirmação);
 * - desfazer conclusão: só gerente, com motivo; suspensa (inclusive "lançada por engano"): motivo. Nunca se exclui;
 * - responsável, empresa e data de recebimento: só gerente troca depois de criada; tipo não muda (etapas copiadas).
 */
class AtualizarSolicitacao
{
    public static function versao(int $id): ?string
    {
        return DB::table('solicitacoes')->where('id', $id)->value(DB::raw('updated_at::text'));
    }

    /**
     * Data em que a etapa de entrega foi marcada (Y-m-d, fuso da aplicação), ou null se não está marcada.
     * A tela sugere essa data ao concluir uma solicitação que estava em revisão interna.
     */
    public static function dataEtapaEntrega(int $id): ?string
    {
        $quando = DB::table('solicitacao_etapas')->where('solicitacao_id', $id)
            ->where('indica_entrega', true)->where('concluida', true)->max('concluida_em');

        return $quando === null ? null : Carbon::parse($quando)->timezone(config('app.timezone'))->toDateString();
    }

    public function executar(int $id, User $usuario, AlteracaoSolicitacao $a, ?string $hoje = null): bool
    {
        $hoje = Regras::hoje($hoje);

        return DB::transaction(function () use ($id, $usuario, $a, $hoje) {
            $s = Solicitacao::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($usuario)->authorize('update', $s);
            if (self::versao($id) !== $a->versao) {
                throw new SolicitacaoException('Esta solicitação foi alterada por outra pessoa enquanto você editava. Reabra para ver a versão atual.');
            }

            $gerente = $usuario->isGerente();
            $exigirGerente = function (string $mensagem) use ($gerente) {
                if (! $gerente) {
                    throw new SolicitacaoException($mensagem);
                }
            };
            $motivo = Regras::texto($a->motivo, 'o motivo');
            $campos = [];
            $historico = [];
            $cadastro = [];

            // ---- empresa e recebimento (gerente)
            $empresaId = $a->empresaId ?? $s->empresa_id;
            if ($empresaId !== $s->empresa_id) {
                $exigirGerente('Só a gerência troca a empresa de uma solicitação.');
                $campos['empresa_id'] = Regras::empresa($empresaId)->id;
                $cadastro['empresa_id'] = [$s->empresa_id, $empresaId];
            }
            $recebidaAtual = $s->recebida_em->format('Y-m-d');
            $recebida = $a->recebidaEm === null ? $recebidaAtual : Regras::data($a->recebidaEm, 'a data de recebimento', $hoje);
            if ($recebida !== $recebidaAtual) {
                $exigirGerente('Só a gerência altera a data de recebimento (muda o prazo).');
                $campos['recebida_em'] = $recebida;
                $cadastro['recebida_em'] = [$recebidaAtual, $recebida];
            }

            // ---- textos e canal (nomes dos campos no histórico, nunca o conteúdo)
            $textos = [
                'funcionario_nome' => Regras::texto($a->funcionarioNome, 'o nome do funcionário', Regras::TAMANHO_FUNCIONARIO, obrigatorio: true),
                'titulo' => Regras::texto($a->titulo, 'título', Regras::TAMANHO_TITULO),
                'observacoes' => Regras::texto($a->observacoes, 'observações'),
                'documentacao_pendente' => Regras::texto($a->documentacaoPendente, 'o que falta da documentação'),
            ];
            foreach ($textos as $campo => $valor) {
                if ($valor !== $s->{$campo}) {
                    $campos[$campo] = $valor;
                    $cadastro[$campo] = true;
                }
            }
            $canal = Regras::canal($a->canal);
            if ($canal !== $s->canal) {
                $campos['canal'] = $canal;
                $cadastro['canal'] = [$s->canal, $canal];
            }

            // ---- documentação completa e prazo
            $completaEmAtual = $s->documentacao_completa_em?->format('Y-m-d');
            $completaEm = $s->documentacao_completa ? null : ($a->documentacaoCompletaEm === null || trim($a->documentacaoCompletaEm) === ''
                ? null
                : Regras::data($a->documentacaoCompletaEm, 'a data da documentação completa', $hoje, $recebida, 'ao recebimento'));
            if ($completaEm !== $completaEmAtual) {
                // Uma vez gravada, a data só muda pela gerência: ela define o prazo (e o atraso).
                if ($completaEmAtual !== null) {
                    $exigirGerente('Só a gerência corrige ou apaga a data de documentação completa (muda o prazo).');
                }
                $campos['documentacao_completa_em'] = $completaEm;
            }
            if ($s->status === 'concluida' && $a->status === 'concluida'
                && (array_key_exists('documentacao_completa_em', $campos) || array_key_exists('recebida_em', $campos))) {
                throw new SolicitacaoException('Solicitação concluída: desfaça a conclusão antes de mudar datas ou documentação.');
            }
            if (isset($campos['recebida_em']) && $s->concluida_em !== null && $a->status === 'concluida' && $recebida > $s->concluida_em->format('Y-m-d')) {
                throw new SolicitacaoException('A data de recebimento não pode ser posterior à conclusão.');
            }
            if (isset($campos['recebida_em']) && $completaEm !== null && $completaEm < $recebida) {
                throw new SolicitacaoException('A documentação completa não pode ser anterior ao recebimento.');
            }
            $prazo = Regras::prazo($recebida, $s->documentacao_completa, $completaEm);
            $prazoAtual = $s->prazo?->format('Y-m-d');
            if ($prazo !== $prazoAtual) {
                $campos['prazo'] = $prazo;
            }
            if (array_key_exists('documentacao_completa_em', $campos) || array_key_exists('prazo', $campos)) {
                $historico[] = ['documentacao',
                    ['documentacao_completa_em' => $completaEmAtual, 'prazo' => $prazoAtual],
                    ['documentacao_completa_em' => $completaEm, 'prazo' => $prazo]];
            }

            // ---- status (documentação acabou de ficar completa e continuava "aguardando" → pendente)
            $para = $a->status;
            if ($completaEmAtual === null && $completaEm !== null && $s->status === 'aguardando_documentacao' && $para === 'aguardando_documentacao') {
                $para = 'pendente';
            }
            $auditada = Auditoria::auditorDaEmpresa($campos['empresa_id'] ?? $s->empresa_id) !== null;
            // A revisão e a auditoria eram da empresa anterior: trocar a empresa e concluir no mesmo salvar não vale.
            if (array_key_exists('empresa_id', $campos) && $s->status !== 'concluida' && $para === 'concluida'
                && ($s->revisado_em !== null || $auditada)) {
                throw new SolicitacaoException('Trocar a empresa recomeça a revisão e a auditoria: salve a troca antes de concluir.');
            }
            $this->status($s, $usuario, $a, $para, $motivo, $completaEm ?? $recebida, $hoje, $auditada, $campos, $historico);

            // Auditoria (08/12/2026): a revisão e a auditoria eram da empresa anterior — trocar a empresa recomeça.
            if (array_key_exists('empresa_id', $campos) && ($campos['status'] ?? $s->status) === Situacao::REVISAO_INTERNA
                && ! array_key_exists('revisado_em', $campos) && $s->revisado_em !== null) {
                $anteriorRev = ['revisado' => true, 'revisado_por_id' => $s->revisado_por_id, 'revisado_em' => $s->revisado_em->toIso8601String()];
                $novoRev = ['revisado' => false, 'empresa_trocada' => true];
                $campos += ['revisado_em' => null, 'revisado_por_id' => null];
                if ($s->auditado_em !== null) {
                    $anteriorRev += ['auditado' => true, 'auditado_por_id' => $s->auditado_por_id, 'auditado_em' => $s->auditado_em->toIso8601String()];
                    $novoRev['auditado'] = false;
                    $campos += ['auditado_em' => null, 'auditado_por_id' => null];
                }
                $historico[] = ['revisado', $anteriorRev, $novoRev];
            }

            $statusFinal = $campos['status'] ?? $s->status;
            $incompleta = ! $s->documentacao_completa && $completaEm === null;
            if ($incompleta && $statusFinal === Situacao::REVISAO_INTERNA) {
                throw new SolicitacaoException('Informe quando a documentação ficou completa antes de pôr em revisão interna.');
            }
            if ($incompleta && $statusFinal === 'concluida') {
                throw new SolicitacaoException('Informe quando a documentação ficou completa antes de concluir.');
            }
            if ($incompleta && ! in_array($statusFinal, ['aguardando_documentacao', 'suspensa', 'concluida'], true)) {
                throw new SolicitacaoException('Documentação incompleta: mantenha "aguardando documentação" ou informe quando ela ficou completa.');
            }
            $pendente = array_key_exists('documentacao_pendente', $campos) ? $campos['documentacao_pendente'] : $s->documentacao_pendente;
            if ($statusFinal === 'aguardando_documentacao' && $pendente === null) {
                throw new SolicitacaoException('Aguardando documentação: descreva o que falta do cliente.');
            }

            // ---- responsável (gerente)
            if ($a->responsavelId !== $s->responsavel_id) {
                $exigirGerente('Só a gerência troca o responsável da solicitação.');
                $novo = $a->responsavelId === null ? null : Regras::responsavelEscolhido($a->responsavelId);
                $campos['responsavel_id'] = $novo?->id;
                $historico[] = ['responsavel',
                    ['responsavel_id' => $s->responsavel_id, 'nome' => $s->responsavel?->nome],
                    ['responsavel_id' => $novo?->id, 'nome' => $novo?->nome]];
            }

            if ($cadastro !== []) {
                $historico[] = ['cadastro', null, ['campos' => array_keys($cadastro)] + array_filter($cadastro, 'is_array')];
            }
            if ($campos === []) {
                return false;
            }

            DB::table('solicitacoes')->where('id', $s->id)->update($campos + ['updated_at' => DB::raw('clock_timestamp()')]);
            foreach ($historico as [$acao, $anterior, $novo]) {
                Historico::registrar('solicitacao', $s->id, $acao, $anterior, $novo, $usuario->id);
            }

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $campos
     * @param  list<array{0: string, 1: array<string, mixed>|null, 2: array<string, mixed>}>  $historico
     */
    private function status(Solicitacao $s, User $usuario, AlteracaoSolicitacao $a, string $para, ?string $motivo, string $inicio, string $hoje, bool $auditada, array &$campos, array &$historico): void
    {
        $de = $s->status;
        if ($de === $para) {
            return;
        }
        if (! in_array($para, Catalogo::STATUS, true)) {
            throw new SolicitacaoException('Status inválido para solicitação.');
        }

        $novo = ['status' => $para];
        $anterior = ['status' => $de];

        if ($de === 'concluida') {
            if (! $usuario->isGerente()) {
                throw new SolicitacaoException('Solicitação concluída: só a gerência pode desfazer a conclusão.');
            }
            if ($motivo === null) {
                throw new SolicitacaoException('Informe o motivo para desfazer a conclusão (fica no histórico).');
            }
            $campos['entrega_confirmada'] = false;
            $campos['concluida_em'] = null;
            $anterior['concluida_em'] = $s->concluida_em?->format('Y-m-d');
            $novo['motivo'] = $motivo;
        }
        if ($para === 'suspensa') {
            if ($motivo === null) {
                throw new SolicitacaoException('Informe o motivo da suspensão ou cancelamento (fica no histórico).');
            }
            $novo['motivo'] = $motivo;
        }

        if ($para === Situacao::REVISAO_INTERNA) {
            // Revisão interna (30/11/2026): só com a etapa de entrega marcada — para todos, inclusive a gerência.
            $entregas = DB::table('solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)
                ->orderBy('ordem')->get(['descricao', 'concluida']);
            if ($entregas->isEmpty()) {
                throw new SolicitacaoException('Esta solicitação não tem etapa de entrega: não pode ir para revisão interna.');
            }
            $pendente = $entregas->first(fn ($e) => ! $e->concluida);
            if ($pendente !== null) {
                throw new SolicitacaoException("Marque a etapa “{$pendente->descricao}” antes de pôr em revisão interna.");
            }
        }

        if (($problema = Revisado::problemaAoConcluir($de, $para, $s->revisado_em)) !== null) {
            throw new SolicitacaoException($problema);
        }
        if ($s->revisado_em !== null && ! Revisado::mantemAoMudar($para)) {
            $campos['revisado_em'] = null;
            $campos['revisado_por_id'] = null;
            $anterior += [
                'revisado' => true,
                'revisado_por_id' => $s->revisado_por_id,
                'revisado_em' => $s->revisado_em->toIso8601String(),
            ];
            $novo['revisado'] = false;
        }
        if (($problema = Auditoria::problemaAoConcluir($de, $para, $auditada, $s->revisado_em, $s->auditado_em)) !== null) {
            throw new SolicitacaoException($problema);
        }
        if ($s->auditado_em !== null && ! Auditoria::mantemAoMudar($para)) {
            $campos['auditado_em'] = null;
            $campos['auditado_por_id'] = null;
            $anterior += [
                'auditado' => true,
                'auditado_por_id' => $s->auditado_por_id,
                'auditado_em' => $s->auditado_em->toIso8601String(),
            ];
            $novo['auditado'] = false;
        }

        if ($para === 'concluida') {
            if (! $a->entregaConfirmada) {
                throw new SolicitacaoException('Para concluir, confirme que os documentos foram entregues ao cliente.');
            }
            // Não antes do recebimento nem da documentação completa ($inicio).
            $data = Regras::data($a->dataConclusao, 'a data de conclusão', $hoje, $inicio, 'ao recebimento/documentação completa');
            $entregaPendente = DB::table('solicitacao_etapas')
                ->where('solicitacao_id', $s->id)->where('indica_entrega', true)->where('concluida', false)
                ->value('descricao');
            if ($entregaPendente !== null) {
                if (! $usuario->isGerente()) {
                    throw new SolicitacaoException("Marque a etapa “{$entregaPendente}” antes de concluir. Só a gerência conclui sem ela.");
                }
                if (! $a->semEtapaEntrega) {
                    throw new SolicitacaoException("A etapa “{$entregaPendente}” não está marcada. Confirme para concluir mesmo assim.");
                }
                $novo['sem_etapa_entrega'] = $entregaPendente;
            }
            $campos['entrega_confirmada'] = true;
            $campos['concluida_em'] = $data;
            $novo['concluida_em'] = $data;
        }

        $campos['status'] = $para;
        $historico[] = ['status', $anterior, $novo];
    }
}
