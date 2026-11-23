<?php

namespace App\Domain\Rotinas;

use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Domain\Prazos\Data;
use App\Domain\Prazos\Situacao;
use App\Models\Competencia;
use App\Models\Feriado;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use App\Support\TextoLivre;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Grava status, anotações e responsável de uma atividade (dp.registros), com histórico.
 *
 * Regras (docs/regras-negocio.md §3 e decisões de 23/11/2026):
 * - em andamento grava a data de início; aguardando documentação exige pendências; suspensa exige motivo;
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
        return DB::table('dp.registros')->where('id', $registroId)->value(DB::raw('updated_at::text'));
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

            DB::table('dp.registros')->where('id', $registro->id)->update($campos + [
                'atualizado_por' => $usuario->id,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            foreach ($historico as [$acao, $anterior, $novo]) {
                Historico::registrar('registro', $registro->id, $acao, $anterior, $novo, $usuario->id);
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
     * @return array<string, mixed> dados da conclusão para o histórico
     */
    private function conclusao(Registro $registro, User $usuario, AlteracaoRegistro $a, string $hoje): array
    {
        if (! $a->entregaConfirmada) {
            throw new RotinaException('Para concluir, confirme que a entrega/transmissão foi feita.');
        }
        if ($a->dataConclusao === null || trim($a->dataConclusao) === '') {
            throw new RotinaException('Informe a data de conclusão.');
        }
        try {
            $data = Data::de($a->dataConclusao);
        } catch (InvalidArgumentException) {
            throw new RotinaException('Data de conclusão inválida.');
        }
        if ($data > Data::de($hoje)) {
            throw new RotinaException('A data de conclusão não pode ser futura.');
        }
        if ($data < Data::de($registro->competencia->referencia)) {
            throw new RotinaException('A data de conclusão não pode ser anterior ao início da competência ('.$registro->competencia->referencia->format('d/m/Y').').');
        }

        $dados = ['data_conclusao' => $data->format('Y-m-d'), 'entrega_confirmada' => true];

        $entregaPendente = DB::table('dp.registro_etapas as re')
            ->join('dp.servico_etapas as se', 'se.id', '=', 're.etapa_id')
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

    private function validarTexto(?string $texto, string $rotulo): void
    {
        $problema = TextoLivre::problema($texto, $rotulo);
        if ($problema !== null) {
            throw new RotinaException($problema);
        }
    }
}
