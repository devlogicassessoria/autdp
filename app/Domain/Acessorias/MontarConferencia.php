<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use App\Domain\Prazos\Situacao;
use App\Services\Acessorias\ClienteAcessorias;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monta a conferência DP × Acessórias de uma competência (§6c), para a tela e o comando.
 * SOMENTE LEITURA: só faz SELECT. Poucas queries fixas (sem N+1), independentemente do número de empresas.
 *
 * Linhas: empresa × serviço (folha, fgts, inss) com registro do DP na competência ou entrega na fotografia.
 */
class MontarConferencia
{
    private ClassificadorConferencia $classificador;

    public function __construct(?ClassificadorConferencia $classificador = null)
    {
        $this->classificador = $classificador
            ?? new ClassificadorConferencia((int) config('dp.acessorias.dias_guia_nao_lida', ClassificadorConferencia::DIAS_GUIA_NAO_LIDA_PADRAO));
    }

    /**
     * Filtros opcionais: servico, situacao (SituacaoConferencia), alerta (AlertaConferencia) e
     * analista_id (analista da empresa, carteira §6b).
     *
     * @param  array{servico?: string|null, situacao?: string|null, alerta?: string|null, analista_id?: int|null}  $filtros
     * @param  DateTimeInterface|string|null  $hoje  null = hoje em America/Sao_Paulo
     */
    public function executar(DateTimeInterface|string $competencia, array $filtros = [], DateTimeInterface|string|null $hoje = null): Conferencia
    {
        $ref = Data::competencia($competencia);
        $refTexto = $ref->format('Y-m-d');
        $hoje = Data::de($hoje ?? Carbon::now('America/Sao_Paulo')->toDateString());

        $servicos = SincronizarConferencia::SERVICOS;
        if (! empty($filtros['servico'])) {
            $servicos = array_values(array_intersect($servicos, [$filtros['servico']]));
        }

        // 1. Competência
        $comp = DB::table('competencias')->where('referencia', $refTexto)->first(['id', 'status']);
        $fechada = $comp?->status === 'fechada';

        // 2. Registros do DP (folha/fgts/inss)
        $registros = $comp === null || $servicos === [] ? collect() : DB::table('registros as r')
            ->leftJoin('usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->where('r.competencia_id', $comp->id)
            ->whereIn('r.servico_codigo', $servicos)
            ->get(['r.id', 'r.empresa_id', 'r.servico_codigo', 'r.status', 'r.prazo', 'r.data_conclusao', 'r.responsavel_id', 'u.nome as responsavel_nome']);

        // 3. Fotografia do Acessórias
        $entregas = $servicos === [] ? collect() : DB::table('acessorias_entregas')
            ->where('competencia', $refTexto)
            ->whereIn('servico_codigo', $servicos)
            ->orderBy('id')
            ->get();

        // 4. Consultas
        $consultas = DB::table('acessorias_consultas')->where('competencia', $refTexto)
            ->get(['empresa_id', 'resultado', 'consultado_em'])->keyBy('empresa_id');

        // 5. Empresas envolvidas (cadastro atual + analista)
        $ids = $registros->pluck('empresa_id')->merge($entregas->pluck('empresa_id'))->unique()->values()->all();
        $empresas = $ids === [] ? collect() : DB::table('empresas as e')
            ->leftJoin('usuarios as a', 'a.id', '=', 'e.analista_id')
            ->whereIn('e.id', $ids)
            ->get(['e.id', 'e.codigo', 'e.razao_social', 'e.documento', 'e.tipo_folha', 'e.analista_id', 'a.nome as analista_nome'])
            ->keyBy('id');

        // 6. Documentos repetidos entre empresas ativas
        $repetidos = array_fill_keys(DB::table('empresas')
            ->where('ativo', true)
            ->whereNotNull('documento')
            ->groupByRaw("upper(regexp_replace(documento, '[^0-9A-Za-z]', '', 'g'))")
            ->havingRaw('count(*) > 1')
            ->selectRaw("upper(regexp_replace(documento, '[^0-9A-Za-z]', '', 'g')) as doc")
            ->pluck('doc')
            ->all(), true);

        // 7. Última sincronização
        $ultima = DB::table('acessorias_sincronizacoes')->where('competencia', $refTexto)
            ->orderByDesc('iniciada_em')->orderByDesc('id')->first();

        $registroPorChave = $registros->keyBy(fn ($r) => $r->empresa_id.'|'.$r->servico_codigo);
        $entregasPorChave = $entregas->groupBy(fn ($e) => $e->empresa_id.'|'.$e->servico_codigo);
        $chaves = $registroPorChave->keys()->merge($entregasPorChave->keys())->unique();

        $linhas = [];
        foreach ($chaves as $chave) {
            [$empresaId, $servico] = explode('|', (string) $chave);
            $empresa = $empresas[(int) $empresaId] ?? null;
            if ($empresa === null) {
                continue;
            }
            if (! empty($filtros['analista_id']) && (int) $empresa->analista_id !== (int) $filtros['analista_id']) {
                continue;
            }

            $linha = $this->linha($empresa, $servico, $registroPorChave[$chave] ?? null, $entregasPorChave[$chave] ?? collect(),
                $consultas[(int) $empresaId] ?? null, $repetidos, $fechada, $hoje);
            if ($linha === null) {
                continue;
            }
            if (! empty($filtros['situacao']) && $linha->situacao() !== $filtros['situacao']) {
                continue;
            }
            if (! empty($filtros['alerta']) && ! $linha->resultado->temAlerta($filtros['alerta'])) {
                continue;
            }
            $linhas[] = $linha;
        }

        $ordem = array_flip(SincronizarConferencia::SERVICOS);
        usort($linhas, fn (LinhaConferencia $a, LinhaConferencia $b) => [$a->razaoSocial, $a->codigo, $ordem[$a->servico]] <=> [$b->razaoSocial, $b->codigo, $ordem[$b->servico]]);

        return new Conferencia($ref, $comp !== null, $fechada, $ultima, $linhas);
    }

    /**
     * @param  Collection<int, object>  $entregas
     * @param  array<string, true>  $repetidos
     */
    private function linha(object $empresa, string $servico, ?object $registro, $entregas, ?object $consulta, array $repetidos, bool $fechada, \DateTimeImmutable $hoje): ?LinhaConferencia
    {
        $doc = $empresa->documento === null ? null : ClienteAcessorias::normalizarDocumento((string) $empresa->documento);
        $problema = match (true) {
            $doc === null => RegistroDp::SEM_DOCUMENTO,
            isset($repetidos[$doc]) => RegistroDp::DOCUMENTO_REPETIDO,
            default => null,
        };

        $fotografia = $entregas->map(fn ($e) => EntregaFotografia::daLinha($e))->values()->all();
        $situacaoConsulta = $consulta === null ? ConsultaAcessorias::NAO_CONSULTADA : (string) $consulta->resultado;

        $dp = $registro === null ? null : new RegistroDp((string) $registro->status, $registro->data_conclusao, $problema, $fechada);
        $resultado = $this->classificador->classificar(
            $dp,
            $situacaoConsulta,
            array_map(fn (EntregaFotografia $e) => $e->paraClassificador(), $fotografia),
            $hoje,
        );
        if ($resultado === null) {
            return null;
        }

        $prazo = $registro?->prazo === null ? null : Data::de((string) $registro->prazo);

        return new LinhaConferencia(
            empresaId: (int) $empresa->id,
            codigo: (string) $empresa->codigo,
            razaoSocial: (string) $empresa->razao_social,
            documento: $empresa->documento,
            tipoFolha: (string) $empresa->tipo_folha,
            analistaId: $empresa->analista_id === null ? null : (int) $empresa->analista_id,
            analistaNome: $empresa->analista_nome,
            problemaCadastro: $problema,
            servico: $servico,
            registroId: $registro === null ? null : (int) $registro->id,
            status: $registro?->status,
            prazo: $prazo,
            emAtraso: $registro !== null && Situacao::emAtraso($prazo, (string) $registro->status, $hoje),
            dataConclusao: $dp?->dataConclusao,
            responsavelId: $registro?->responsavel_id === null ? null : (int) $registro->responsavel_id,
            responsavelNome: $registro?->responsavel_nome,
            competenciaFechada: $fechada,
            consulta: $situacaoConsulta,
            consultadoEm: $consulta === null ? null : Carbon::parse((string) $consulta->consultado_em),
            entregas: $fotografia,
            resultado: $resultado,
        );
    }
}
