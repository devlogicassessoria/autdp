<?php

namespace App\Domain\Rotinas;

use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Domain\Prazos\Data;
use App\Domain\Prazos\Situacao;
use App\Domain\Revisao\Auditoria;
use App\Domain\Revisao\Revisado;
use App\Models\Competencia;
use App\Models\Feriado;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\Servico;
use App\Models\User;
use App\Support\TextoLivre;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Grava status, anotações e responsável de uma atividade (registros), com histórico.
 *
 * Regras (docs/regras-negocio.md §3 e decisões de 23/11/2026):
 * - em andamento grava a data de início; aguardando documentação exige pendências; suspensa exige motivo;
 * - revisão interna exige a etapa de entrega marcada, para todos (30/11/2026) — menos na folha, em que a revisão vem
 *   antes de "Enviada ao cliente" e é recusada com a entrega já marcada (02/12/2026);
 * - concluir a partir da revisão exige "Revisado" marcado, para todos; mudar de status limpa o "Revisado",
 *   menos ao concluir (02/12/2026, ver Revisado);
 * - empresa com auditor: concluir só a partir da revisão com "Revisado" e "Auditado", para todos; o "Auditado" segue
 *   o "Revisado" ao mudar de status (08/12/2026, ver Auditoria);
 * - concluída exige confirmação de entrega/transmissão e data; sem a etapa de entrega marcada,
 *   só o gerente conclui, com segunda confirmação;
 * - "não aplicável" (marcar ou desfazer), desfazer conclusão e trocar responsável: só gerente;
 * - competência fechada: RegistroPolicy nega e o trigger do banco recusa.
 */
class AtualizarRegistro
{
    public function __construct(private GeradorRegistros $gerador) {}

    /** Versão do registro para a trava otimista (updated_at com microssegundos). */
    public static function versao(int $registroId): ?string
    {
        return DB::table('registros')->where('id', $registroId)->value(DB::raw('updated_at::text'));
    }

    /**
     * @return bool false quando não havia nada a gravar
     */
    public function executar(int $registroId, User $usuario, AlteracaoRegistro $a, ?string $hoje = null): bool
    {
        $hoje ??= now()->toDateString();

        return DB::transaction(function () use ($registroId, $usuario, $a, $hoje) {
            $registro = Registro::query()->lockForUpdate()->findOrFail($registroId);
            // Trava a competência antes da Policy: um fechamento em andamento termina antes e a Policy já vê "fechada".
            $registro->setRelation('competencia', Competencia::query()->sharedLock()->findOrFail($registro->competencia_id));
            Gate::forUser($usuario)->authorize('update', $registro);

            if (self::versao($registroId) !== $a->versao) {
                throw new RotinaException('Esta atividade foi alterada por outra pessoa enquanto você editava. Reabra a atividade para ver a versão atual.');
            }

            $campos = [];
            $historico = [];
            $motivo = TextoLivre::normalizar($a->motivo);
            $this->validarTexto($motivo, 'Motivo');

            $this->status($registro, $usuario, $a, $motivo, $hoje, $campos, $historico);
            $this->anotacoes($registro, $a, $campos, $historico);
            $this->responsavel($registro, $usuario, $a, $campos, $historico);

            if ($campos === []) {
                return false;
            }

            DB::table('registros')->where('id', $registro->id)->update($campos + [
                'atualizado_por' => $usuario->id,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            foreach ($historico as [$acao, $anterior, $novo]) {
                Historico::registrar('registro', $registro->id, $acao, $anterior, self::marcarLote($novo, $a->lote), $usuario->id);
            }

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $campos
     * @param  list<array{0: string, 1: array<string, mixed>|null, 2: array<string, mixed>}>  $historico
     */
    private function status(Registro $registro, User $usuario, AlteracaoRegistro $a, ?string $motivo, string $hoje, array &$campos, array &$historico): void
    {
        $de = $registro->status;
        $para = $a->status;
        if ($de === $para) {
            return;
        }
        if (! in_array($para, Situacao::STATUS, true)) {
            throw new RotinaException('Status inválido.');
        }

        $exigirGerente = function (string $mensagem) use ($usuario) {
            if (! $usuario->isGerente()) {
                throw new RotinaException($mensagem);
            }
        };
        $exigirMotivo = function (string $mensagem) use ($motivo) {
            if ($motivo === null) {
                throw new RotinaException($mensagem);
            }
        };

        if ($de === 'nao_aplicavel' || $para === 'nao_aplicavel') {
            $exigirGerente('Só a gerência altera a aplicabilidade de um serviço.');
            $exigirMotivo('Informe o motivo da mudança de aplicabilidade (fica no histórico).');
        }
        if ($de === 'concluida') {
            $exigirGerente('Atividade concluída: só a gerência pode desfazer a conclusão.');
            $exigirMotivo('Informe o motivo para desfazer a conclusão (fica no histórico).');
            $campos['entrega_confirmada'] = false;
            $campos['data_conclusao'] = null;
        }
        if ($para === 'suspensa') {
            $exigirMotivo('Informe o motivo da suspensão (fica no histórico).');
        }

        $novo = ['status' => $para];
        $anterior = ['status' => $de];

        if ($para === 'nao_aplicavel' && $registro->prazo !== null) {
            // Igual aos gerados como não aplicáveis na abertura: sem prazo.
            $campos['prazo_base'] = null;
            $campos['prazo'] = null;
            $anterior['prazo'] = $registro->prazo->format('Y-m-d');
        }

        if ($de === 'nao_aplicavel') {
            $prazo = (new CalculadoraPrazo(new CalendarioUtil(Feriado::datas())))
                ->prazo($registro->servico->definicao(), $registro->competencia->referencia, $registro->tipo_folha);
            if ($prazo === null) {
                throw new RotinaException("Pelo tipo de folha ({$registro->tipo_folha}), este serviço não se aplica e não tem regra de prazo.");
            }
            $campos['prazo_base'] = $prazo->base->format('Y-m-d');
            $campos['prazo'] = $prazo->efetivo->format('Y-m-d');
            $novo['prazo'] = $campos['prazo'];
            // Etapas antes de validar a conclusão (que confere a etapa de entrega).
            $this->gerador->criarEtapasDoRegistro($registro->id);
        }

        if ($para === 'em_andamento' && $registro->data_inicio === null) {
            $campos['data_inicio'] = $hoje;
            $novo['data_inicio'] = $hoje;
        }

        $auditada = Auditoria::auditorDaEmpresa($registro->empresa_id) !== null;

        if ($para === Situacao::REVISAO_INTERNA) {
            $registro->servico_codigo === Servico::FOLHA
                ? $this->recusarFolhaJaEnviada($registro, $auditada)
                : $this->exigirEntregaParaRevisao($registro);
        }

        if (($problema = Revisado::problemaAoConcluir($de, $para, $registro->revisado_em)) !== null) {
            throw new RotinaException($problema);
        }
        if (($problema = Auditoria::problemaAoConcluir($de, $para, $auditada, $registro->revisado_em, $registro->auditado_em)) !== null) {
            throw new RotinaException($problema);
        }
        if ($registro->auditado_em !== null && ! Auditoria::mantemAoMudar($para)) {
            $campos['auditado_em'] = null;
            $campos['auditado_por_id'] = null;
            $anterior += [
                'auditado' => true,
                'auditado_por_id' => $registro->auditado_por_id,
                'auditado_em' => $registro->auditado_em->toIso8601String(),
            ];
            $novo['auditado'] = false;
        }
        if ($registro->revisado_em !== null && ! Revisado::mantemAoMudar($para)) {
            $campos['revisado_em'] = null;
            $campos['revisado_por_id'] = null;
            $anterior += [
                'revisado' => true,
                'revisado_por_id' => $registro->revisado_por_id,
                'revisado_em' => $registro->revisado_em->toIso8601String(),
            ];
            $novo['revisado'] = false;
        }

        if ($para === 'concluida') {
            $novo += $this->conclusao($registro, $usuario, $a, $hoje);
            $campos['entrega_confirmada'] = true;
            $campos['data_conclusao'] = $novo['data_conclusao'];
        }

        if ($motivo !== null && ($para === 'suspensa' || $de === 'concluida' || $de === 'nao_aplicavel' || $para === 'nao_aplicavel')) {
            $novo['motivo'] = $motivo;
        }

        $campos['status'] = $para;
        if ($de === 'concluida') {
            $anterior['data_conclusao'] = $registro->data_conclusao?->format('Y-m-d');
        }
        $historico[] = ['status', $anterior, $novo];
    }

    /**
     * Confirmação de entrega e data de conclusão (não futura, não anterior ao 1º dia da competência).
     * Também usada pela alteração em massa, que confere o lote antes de gravar qualquer atividade.
     *
     * @return string data de conclusão (Y-m-d)
     */
    public static function validarConclusao(bool $entregaConfirmada, ?string $dataConclusao, Competencia $competencia, string $hoje): string
    {
        if (! $entregaConfirmada) {
            throw new RotinaException('Para concluir, confirme que a entrega/transmissão foi feita.');
        }
        if ($dataConclusao === null || trim($dataConclusao) === '') {
            throw new RotinaException('Informe a data de conclusão.');
        }
        try {
            $data = Data::de($dataConclusao);
        } catch (InvalidArgumentException) {
            throw new RotinaException('Data de conclusão inválida.');
        }
        if ($data > Data::de($hoje)) {
            throw new RotinaException('A data de conclusão não pode ser futura.');
        }
        if ($data < Data::de($competencia->referencia)) {
            throw new RotinaException('A data de conclusão não pode ser anterior ao início da competência ('.$competencia->referencia->format('d/m/Y').').');
        }

        return $data->format('Y-m-d');
    }

    /**
     * Revisão interna (30/11/2026): só com a etapa de entrega marcada — para todos, inclusive a gerência.
     */
    private function exigirEntregaParaRevisao(Registro $registro): void
    {
        $entregas = DB::table('registro_etapas as re')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('re.registro_id', $registro->id)
            ->where('se.indica_entrega', true)
            ->orderBy('se.ordem')
            ->get(['se.descricao', 're.concluida']);

        if ($entregas->isEmpty()) {
            throw new RotinaException('Esta atividade não tem etapa de entrega: não pode ir para revisão interna.');
        }
        $pendente = $entregas->first(fn ($e) => ! $e->concluida);
        if ($pendente !== null) {
            throw new RotinaException("Marque a etapa “{$pendente->descricao}” antes de pôr em revisão interna.");
        }
    }

    /**
     * Folha (02/12/2026): a revisão interna é feita antes do envio ao cliente — com a etapa de entrega já marcada,
     * não entra em revisão (desmarca a etapa ou conclui direto).
     */
    private function recusarFolhaJaEnviada(Registro $registro, bool $auditada): void
    {
        $enviada = DB::table('registro_etapas as re')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('re.registro_id', $registro->id)
            ->where('se.indica_entrega', true)
            ->where('re.concluida', true)
            ->orderBy('se.ordem')
            ->value('se.descricao');

        if ($enviada !== null) {
            throw new RotinaException($auditada
                ? "Na folha, a revisão interna é feita antes do envio ao cliente. Empresa com auditoria: desmarque “{$enviada}” para pôr em revisão."
                : "Na folha, a revisão interna é feita antes do envio ao cliente. Desmarque “{$enviada}” ou conclua direto.");
        }
    }

    /**
     * Data em que a etapa de entrega foi marcada (Y-m-d, fuso da aplicação), ou null se não está marcada.
     * A tela sugere essa data ao concluir uma atividade que estava em revisão interna.
     */
    public static function dataEtapaEntrega(int $registroId): ?string
    {
        $quando = DB::table('registro_etapas as re')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('re.registro_id', $registroId)
            ->where('se.indica_entrega', true)
            ->where('re.concluida', true)
            ->max('re.concluida_em');

        return $quando === null ? null : Carbon::parse($quando)->timezone(config('app.timezone'))->toDateString();
    }

    /**
     * @return array<string, mixed> dados da conclusão para o histórico
     */
    private function conclusao(Registro $registro, User $usuario, AlteracaoRegistro $a, string $hoje): array
    {
        $data = self::validarConclusao($a->entregaConfirmada, $a->dataConclusao, $registro->competencia, $hoje);

        $dados = ['data_conclusao' => $data, 'entrega_confirmada' => true];

        $entregaPendente = DB::table('registro_etapas as re')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('re.registro_id', $registro->id)
            ->where('se.indica_entrega', true)
            ->where('re.concluida', false)
            ->value('se.descricao');

        if ($entregaPendente !== null) {
            if (! $usuario->isGerente()) {
                throw new RotinaException("Marque a etapa “{$entregaPendente}” antes de concluir. Só a gerência conclui sem ela.");
            }
            if (! $a->semEtapaEntrega) {
                throw new RotinaException("A etapa “{$entregaPendente}” não está marcada. Confirme para concluir mesmo assim.");
            }
            $dados['sem_etapa_entrega'] = $entregaPendente;
        }

        return $dados;
    }

    /**
     * @param  array<string, mixed>  $campos
     * @param  list<array{0: string, 1: array<string, mixed>|null, 2: array<string, mixed>}>  $historico
     */
    private function anotacoes(Registro $registro, AlteracaoRegistro $a, array &$campos, array &$historico): void
    {
        $alterados = [];
        foreach (['pendencias' => 'Pendências', 'observacoes' => 'Observações'] as $campo => $rotulo) {
            $valor = TextoLivre::normalizar($a->{$campo});
            if ($valor !== TextoLivre::normalizar($registro->{$campo})) {
                // Só valida o que mudou: texto antigo não trava a edição de outros campos.
                $this->validarTexto($valor, $rotulo);
                $campos[$campo] = $valor;
                $alterados[] = $campo;
            }
        }

        $status = $campos['status'] ?? $registro->status;
        $pendencias = array_key_exists('pendencias', $campos) ? $campos['pendencias'] : TextoLivre::normalizar($registro->pendencias);
        if ($status === 'aguardando_documentacao' && $pendencias === null) {
            throw new RotinaException('Aguardando documentação: descreva em Pendências o que falta do cliente.');
        }

        // Só os nomes dos campos, nunca o texto: um dado sensível apagado da atividade
        // não pode ficar guardado no histórico, que não se apaga (LGPD; CLAUDE.md regras 6 e 8).
        if ($alterados !== []) {
            $historico[] = ['anotacoes', null, ['campos' => $alterados]];
        }
    }

    /**
     * @param  array<string, mixed>  $campos
     * @param  list<array{0: string, 1: array<string, mixed>|null, 2: array<string, mixed>}>  $historico
     */
    private function responsavel(Registro $registro, User $usuario, AlteracaoRegistro $a, array &$campos, array &$historico): void
    {
        if ($a->responsavelId === $registro->responsavel_id) {
            return;
        }
        if (! $usuario->isGerente()) {
            throw new RotinaException('Só a gerência troca o responsável da atividade.');
        }

        $novo = null;
        if ($a->responsavelId !== null) {
            $novo = User::query()->whereKey($a->responsavelId)->where('ativo', true)
                ->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])->first();
            if ($novo === null) {
                throw new RotinaException('Responsável inválido: escolha um usuário ativo que possa editar.');
            }
        }

        $campos['responsavel_id'] = $novo?->id;
        $historico[] = [
            'responsavel',
            ['responsavel_id' => $registro->responsavel_id, 'nome' => $registro->responsavel?->nome],
            ['responsavel_id' => $novo?->id, 'nome' => $novo?->nome],
        ];
    }

    /**
     * Marca a linha do histórico como alteração em massa (só o identificador do lote, nenhum texto).
     *
     * @param  array<string, mixed>  $novo
     * @return array<string, mixed>
     */
    public static function marcarLote(array $novo, ?string $lote): array
    {
        return $lote === null ? $novo : $novo + ['em_massa' => true, 'lote' => $lote];
    }

    private function validarTexto(?string $texto, string $rotulo): void
    {
        $problema = TextoLivre::problema($texto, $rotulo);
        if ($problema !== null) {
            throw new RotinaException($problema);
        }
    }
}
