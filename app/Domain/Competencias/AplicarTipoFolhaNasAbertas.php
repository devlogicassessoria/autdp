<?php

namespace App\Domain\Competencias;

use App\Domain\Prazos\CalculadoraPrazo;
use App\Domain\Prazos\CalendarioUtil;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Feriado;
use App\Models\Historico;
use App\Models\Servico;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Troca de tipo de folha "a partir de agora" (decisão de 08/12/2026, docs/regras-negocio.md §6b): a gerência,
 * ao trocar o tipo no cadastro, pode aplicá-lo também às competências ABERTAS em que a empresa já tem atividades.
 *
 * Em cada atividade não concluída (concluída fica como foi entregue):
 * - o tipo congelado passa a ser o novo e o prazo é recalculado por ele;
 * - o novo tipo não prevê o serviço (ou há exceção da empresa) → vira `nao_aplicavel`, sem prazo;
 * - era `nao_aplicavel` porque o tipo anterior não previa o serviço e o novo prevê → volta a `pendente`.
 *   "Não aplicável" marcado pela gerência (o tipo anterior previa o serviço) continua não aplicável;
 * - as etapas passam a ser as do novo tipo: etapa com a mesma descrição leva a marcação; as demais saem.
 * Cada atividade alterada gera histórico (tipo de folha e, se mudou, status). Competência fechada nunca é tocada.
 */
class AplicarTipoFolhaNasAbertas
{
    public const ORIGEM = 'tipo de folha alterado no cadastro do cliente';

    public function __construct(private GeradorRegistros $gerador) {}

    /**
     * Competências abertas em que a empresa já tem atividades (as que a troca "agora" alcança).
     *
     * @return Collection<int, Competencia>
     */
    public static function competenciasAlcancadas(int $empresaId)
    {
        return Competencia::query()->where('status', Competencia::ABERTA)
            ->whereExists(fn ($q) => $q->from('registros as r')->whereColumn('r.competencia_id', 'competencias.id')->where('r.empresa_id', $empresaId))
            ->orderBy('referencia')->get();
    }

    /**
     * Chamar dentro da transação que já gravou o novo tipo na empresa.
     *
     * @return list<string> mensagens para a tela
     */
    public function executar(Empresa $empresa, string $tipoAnterior, User $autor): array
    {
        Gate::forUser($autor)->authorize('gerenciar');

        $calculadora = new CalculadoraPrazo(new CalendarioUtil(Feriado::datas()));
        $servicos = Servico::all()->keyBy('codigo');
        $excecoes = DB::table('empresa_servico_excecoes')->where('empresa_id', $empresa->id)->pluck('servico_codigo')->flip();
        $novoTipo = $empresa->tipo_folha;
        $mensagens = [];

        // sharedLock, como os demais escritores de registros: o fechamento (lockForUpdate) espera esta transação.
        $abertas = Competencia::query()->where('status', Competencia::ABERTA)
            ->whereExists(fn ($q) => $q->from('registros as r')->whereColumn('r.competencia_id', 'competencias.id')->where('r.empresa_id', $empresa->id))
            ->orderBy('referencia')->sharedLock()->get();

        foreach ($abertas as $competencia) {
            $registros = DB::table('registros')
                ->where('competencia_id', $competencia->id)
                ->where('empresa_id', $empresa->id)
                ->where('status', '<>', 'concluida')
                ->where('tipo_folha', '<>', $novoTipo)
                ->lockForUpdate()->orderBy('id')
                ->get(['id', 'servico_codigo', 'status', 'tipo_folha', 'prazo_base', 'prazo',
                    'revisado_em', 'revisado_por_id', 'auditado_em', 'auditado_por_id']);

            $concluidas = DB::table('registros')->where('competencia_id', $competencia->id)->where('empresa_id', $empresa->id)
                ->where('status', 'concluida')->where('tipo_folha', '<>', $novoTipo)->count();

            $alteradas = 0;
            $contagem = ['nao_aplicavel' => 0, 'pendente' => 0, 'em_andamento' => 0];
            foreach ($registros as $r) {
                $definicao = $servicos[$r->servico_codigo]->definicao();
                $excecao = isset($excecoes[$r->servico_codigo]);
                $prazo = $excecao ? null : $calculadora->prazo($definicao, $competencia->referencia, $novoTipo);
                $previaAntes = ! $excecao && $calculadora->prazo($definicao, $competencia->referencia, $r->tipo_folha) !== null;

                $status = $r->status;
                if ($prazo === null && ! in_array($r->status, ['nao_aplicavel', 'suspensa'], true)) {
                    $status = 'nao_aplicavel'; // suspensa continua suspensa (motivo registrado), só sem prazo
                } elseif ($prazo !== null && $r->status === 'nao_aplicavel' && ! $previaAntes) {
                    $status = 'pendente';
                }

                $campos = [
                    'tipo_folha' => $novoTipo,
                    'prazo_base' => $status !== 'nao_aplicavel' ? $prazo?->base->format('Y-m-d') : null,
                    'prazo' => $status !== 'nao_aplicavel' ? $prazo?->efetivo->format('Y-m-d') : null,
                    'atualizado_por' => $autor->id,
                    'updated_at' => DB::raw('clock_timestamp()'),
                ];
                DB::table('registros')->where('id', $r->id)->update($campos);

                $etapas = $this->trocarEtapas($r->id, $r->servico_codigo, $novoTipo, $status !== 'nao_aplicavel');

                // Revisão interna exige a entrega marcada (fora da folha). Se a troca de etapas a desfez, volta a em andamento.
                if ($status === 'revisao_interna' && $r->servico_codigo !== Servico::FOLHA && ! $this->entregaMarcada($r->id)) {
                    $status = 'em_andamento';
                }

                Historico::registrar('registro', $r->id, 'tipo_folha',
                    ['tipo_folha' => $r->tipo_folha, 'prazo' => $r->prazo],
                    ['tipo_folha' => $novoTipo, 'prazo' => $campos['prazo'], 'origem' => 'cadastro do cliente'] + $etapas,
                    $autor->id);
                if ($status !== $r->status) {
                    $this->mudarStatus($r, $status, $autor);
                    $contagem[$status]++;
                }
                $alteradas++;
            }

            if ($alteradas === 0 && $concluidas === 0) {
                continue;
            }
            Historico::registrar('competencia', $competencia->id, 'tipo_folha_empresa',
                ['tipo_folha' => $tipoAnterior],
                ['tipo_folha' => $novoTipo, 'empresa_id' => $empresa->id, 'atividades' => $alteradas, 'concluidas_mantidas' => $concluidas],
                $autor->id);

            $texto = "Competência {$competencia->rotulo()}: novo tipo de folha aplicado a {$alteradas} atividade(s)";
            $detalhes = array_filter([
                $contagem['nao_aplicavel'] > 0 ? "{$contagem['nao_aplicavel']} passou(aram) a “não aplicável”" : null,
                $contagem['pendente'] > 0 ? "{$contagem['pendente']} passou(aram) a aplicável (pendente)" : null,
                $contagem['em_andamento'] > 0 ? "{$contagem['em_andamento']} saiu(íram) da revisão interna (a entrega deixou de estar marcada)" : null,
            ]);
            $mensagens[] = $texto.($detalhes === [] ? '' : ' — '.implode('; ', $detalhes)).'.';
            if ($concluidas > 0) {
                $mensagens[] = "Atenção: em {$competencia->rotulo()}, {$concluidas} atividade(s) já concluída(s) mantêm o tipo anterior (entrega já feita).";
            }
        }

        return $mensagens;
    }

    /** Grava o novo status com histórico; "Revisado"/"Auditado" só existem em revisão interna ou concluída (CHECK do banco). */
    private function mudarStatus(object $r, string $status, User $autor): void
    {
        $campos = ['status' => $status];
        $anterior = ['status' => $r->status];
        $novo = ['status' => $status, 'motivo' => self::ORIGEM];
        if ($r->auditado_em !== null) {
            $campos += ['auditado_em' => null, 'auditado_por_id' => null];
            $anterior += ['auditado' => true, 'auditado_por_id' => $r->auditado_por_id, 'auditado_em' => $r->auditado_em];
            $novo['auditado'] = false;
        }
        if ($r->revisado_em !== null) {
            $campos += ['revisado_em' => null, 'revisado_por_id' => null];
            $anterior += ['revisado' => true, 'revisado_por_id' => $r->revisado_por_id, 'revisado_em' => $r->revisado_em];
            $novo['revisado'] = false;
        }
        DB::table('registros')->where('id', $r->id)->update($campos);
        Historico::registrar('registro', $r->id, 'status', $anterior, $novo, $autor->id);
    }

    private function entregaMarcada(int $registroId): bool
    {
        return DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('re.registro_id', $registroId)->where('se.indica_entrega', true)->where('re.concluida', true)->exists();
    }

    /**
     * Etapas do novo tipo: cria as que faltam (se aplicável) e remove as que não pertencem a ele. A marcação passa
     * para a etapa de mesma descrição ou, na etapa de entrega, para a entrega do novo tipo (os nomes variam:
     * "Enviada ao cliente" × "Enviado ao cliente").
     *
     * @return array<string, mixed> resumo para o histórico
     */
    private function trocarEtapas(int $registroId, string $servico, string $tipo, bool $aplicavel): array
    {
        if ($aplicavel) {
            $this->gerador->criarEtapasDoRegistro($registroId);
        }

        $atuais = DB::table('registro_etapas as re')->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->where('re.registro_id', $registroId)
            ->get(['re.etapa_id', 're.concluida', 're.concluida_em', 're.concluida_por', 'se.descricao', 'se.tipo_folha', 'se.indica_entrega']);
        $temEspecificas = DB::table('servico_etapas')->where('servico_codigo', $servico)->where('tipo_folha', $tipo)->exists();
        $doNovoTipo = fn ($e) => $temEspecificas ? $e->tipo_folha === $tipo : $e->tipo_folha === null;

        $ficam = $atuais->filter($doNovoTipo);
        $saem = $atuais->reject($doNovoTipo);
        if ($saem->isEmpty()) {
            return [];
        }

        $levadas = [];
        $perdidas = [];
        foreach ($saem->where('concluida', true) as $velha) {
            $nova = $ficam->first(fn ($e) => mb_strtolower($e->descricao) === mb_strtolower($velha->descricao))
                ?? ($velha->indica_entrega ? $ficam->firstWhere('indica_entrega', true) : null);
            if ($nova === null) {
                $perdidas[] = $velha->descricao;

                continue;
            }
            if (! $nova->concluida) {
                DB::table('registro_etapas')->where('registro_id', $registroId)->where('etapa_id', $nova->etapa_id)
                    ->update(['concluida' => true, 'concluida_em' => $velha->concluida_em, 'concluida_por' => $velha->concluida_por]);
                $nova->concluida = true;
            }
            $levadas[] = $velha->descricao;
        }
        DB::table('registro_etapas')->where('registro_id', $registroId)->whereIn('etapa_id', $saem->pluck('etapa_id'))->delete();

        return array_filter([
            'etapas_removidas' => $saem->pluck('descricao')->values()->all(),
            'marcacoes_levadas' => $levadas,
            'marcacoes_perdidas' => $perdidas,
        ]);
    }
}
