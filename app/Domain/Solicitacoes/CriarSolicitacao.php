<?php

namespace App\Domain\Solicitacoes;

use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Registra uma solicitação por demanda (regras §5):
 * - prazo = 1º dia útil após o recebimento; documentação incompleta → sem prazo e "aguardando documentação";
 * - responsável padrão do cadastro, ou outro escolhido por quem lança (depois, só a gerência troca);
 * - etapas copiadas do modelo do tipo; histórico "criacao".
 */
class CriarSolicitacao
{
    public function executar(NovaSolicitacao $n, User $usuario, ?string $hoje = null): Solicitacao
    {
        Gate::forUser($usuario)->authorize('create', Solicitacao::class);
        $hoje = Regras::hoje($hoje);

        if (! array_key_exists($n->tipo, Catalogo::TIPOS)) {
            throw new SolicitacaoException('Tipo de solicitação inválido.');
        }
        $empresa = Regras::empresa($n->empresaId);
        $funcionario = Regras::texto($n->funcionarioNome, 'o nome do funcionário', Regras::TAMANHO_FUNCIONARIO, obrigatorio: true);
        $titulo = Regras::texto($n->titulo, 'título', Regras::TAMANHO_TITULO);
        $observacoes = Regras::texto($n->observacoes, 'observações');
        $canal = Regras::canal($n->canal);
        $recebida = Regras::data($n->recebidaEm, 'a data de recebimento', $hoje);

        $pendente = Regras::texto($n->documentacaoPendente, 'o que falta da documentação', obrigatorio: ! $n->documentacaoCompleta);
        if ($n->documentacaoCompleta) {
            $pendente = null;
        }

        $responsavelId = $n->responsavelId === null
            ? Regras::responsavelPadrao($n->tipo, $empresa)
            : Regras::responsavelEscolhido($n->responsavelId)->id;

        return DB::transaction(function () use ($n, $usuario, $empresa, $funcionario, $titulo, $observacoes, $canal, $recebida, $pendente, $responsavelId) {
            $prazo = Regras::prazo($recebida, $n->documentacaoCompleta, null);

            $s = Solicitacao::query()->create([
                'tipo' => $n->tipo,
                'empresa_id' => $empresa->id,
                'funcionario_nome' => $funcionario,
                'titulo' => $titulo,
                'canal' => $canal,
                'recebida_em' => $recebida,
                'documentacao_completa' => $n->documentacaoCompleta,
                'documentacao_pendente' => $pendente,
                'prazo' => $prazo,
                'responsavel_id' => $responsavelId,
                'status' => $n->documentacaoCompleta ? 'pendente' : 'aguardando_documentacao',
                'observacoes' => $observacoes,
                'criada_por' => $usuario->id,
            ]);

            $etapas = DB::affectingStatement(
                'INSERT INTO dp.solicitacao_etapas (solicitacao_id, ordem, descricao, indica_entrega)
                 SELECT ?, ordem, descricao, indica_entrega FROM dp.solicitacao_modelo_etapas WHERE tipo = ?::dp.tipo_solicitacao',
                [$s->id, $n->tipo],
            );
            // Sem modelo (deploy sem a carga de etapas) a regra da etapa de entrega ficaria furada.
            $comEntrega = DB::table('dp.solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->exists();
            if ($etapas === 0 || ! $comEntrega) {
                throw new SolicitacaoException('Checklist deste tipo não está cadastrado (rode o SolicitacaoEtapasSeeder). Avise a gerência.');
            }

            // Sem o nome do funcionário nem textos livres no histórico (que não se apaga).
            Historico::registrar('solicitacao', $s->id, 'criacao', null, [
                'tipo' => $n->tipo, 'empresa_id' => $empresa->id, 'recebida_em' => $recebida, 'prazo' => $prazo,
                'responsavel_id' => $responsavelId, 'documentacao_completa' => $n->documentacaoCompleta,
            ], $usuario->id);

            return $s;
        });
    }
}
