<?php

namespace App\Domain\Painel;

use App\Domain\Prazos\Situacao;
use App\Domain\Rotinas\Indicadores;
use App\Domain\Solicitacoes\Catalogo;
use App\Models\Competencia;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Números do Painel. Somente leitura; "em atraso" é sempre calculado com $hoje (CLAUDE.md, regra 3).
 *
 * - Totais, andamento por obrigação e analista × obrigação: da competência escolhida.
 * - Listas de atenção (próximos vencimentos, atrasos, aguardando documentação): de todas as
 *   competências ABERTAS — em dezembro, as guias de 11 vencem enquanto 12 já está aberta.
 *
 * Percentual concluído = concluídas ÷ aplicáveis (tudo que não é "não aplicável"), como no fechamento.
 */
class ResumoPainel
{
    public const LIMITE_LISTA = 50;

    public const DIAS_VENCIMENTO = 7;

    /** Situações na ordem de exibição das barras e colunas. */
    public const ORDEM = ['concluida', 'em_andamento', 'aguardando_documentacao', 'pendente', 'suspensa', Situacao::EM_ATRASO];

    /** @var array<int, Collection<int, object>> */
    private array $cache = [];

    /**
     * @param  string  $responsavel  '' todos · 'nenhum' · id do usuário (como string)
     */
    public function __construct(
        private string $hoje,
        private string $responsavel = '',
    ) {}

    private function filtrar(Builder $q): Builder
    {
        return Indicadores::filtrarResponsavel($q, $this->responsavel);
    }

    /**
     * Contagem por responsável × serviço × situação efetiva (base dos três blocos da competência).
     *
     * @return Collection<int, object{responsavel_id: ?int, servico_codigo: string, situacao: string, n: int}>
     */
    private function contagens(Competencia $competencia): Collection
    {
        return $this->cache[$competencia->id] ??= $this->filtrar(DB::table('dp.registros as r')->where('r.competencia_id', $competencia->id))
            ->selectRaw('r.responsavel_id, r.servico_codigo, '.Indicadores::situacaoSql().' AS situacao, count(*)::int AS n', [$this->hoje])
            ->groupByRaw('1, 2, 3')
            ->get();
    }

    /** @return array<string, int> */
    public function totais(Competencia $competencia): array
    {
        $porSituacao = $this->contagens($competencia)->groupBy('situacao')->map->sum('n');
        $aplicaveis = (int) $porSituacao->except('nao_aplicavel')->sum();
        $concluidas = (int) ($porSituacao['concluida'] ?? 0);

        return [
            'aplicaveis' => $aplicaveis,
            'concluidas' => $concluidas,
            'percentual' => $aplicaveis > 0 ? (int) floor($concluidas * 100 / $aplicaveis) : 0,
            'em_atraso' => (int) ($porSituacao[Situacao::EM_ATRASO] ?? 0),
            // Pelo status gravado (como a lista): inclui as que já estão em atraso.
            'aguardando_documentacao' => $this->filtrar(DB::table('dp.registros as r')->where('r.competencia_id', $competencia->id))
                ->where('r.status', 'aguardando_documentacao')->count(),
            Indicadores::AGUARDANDO_VALIDACAO => $this->filtrar(DB::table('dp.registros as r')->where('r.competencia_id', $competencia->id))
                ->whereRaw(Indicadores::aguardandoValidacaoSql(), Indicadores::aguardandoValidacaoBindings())->count(),
            // Só desta competência (aberta ou fechada), mesmo critério de "em atraso".
            'vencendo' => $this->filtrar(DB::table('dp.registros as r')->where('r.competencia_id', $competencia->id))
                ->whereNotIn('r.status', Situacao::STATUS_FINAIS)
                ->whereBetween('r.prazo', [$this->hoje, $this->limiteVencimento()])->count(),
        ];
    }

    /**
     * Serviços que existem na competência, na ordem do catálogo (colunas vêm de dp.servicos).
     *
     * @return Collection<int, object{codigo: string, nome: string, nome_curto: string}>
     */
    public function servicos(Competencia $competencia): Collection
    {
        return DB::table('dp.servicos as s')
            ->whereExists(fn (Builder $q) => $q->from('dp.registros as r')
                ->whereColumn('r.servico_codigo', 's.codigo')->where('r.competencia_id', $competencia->id))
            ->orderBy('s.ordem')->get(['s.codigo', 's.nome', 's.nome_curto']);
    }

    /**
     * Andamento por obrigação: aplicáveis, quantidade por situação e percentual concluído.
     *
     * @return array<string, array{aplicaveis: int, concluidas: int, percentual: int, situacoes: array<string, int>}>
     */
    public function andamentoPorServico(Competencia $competencia): array
    {
        $porServico = $this->contagens($competencia)->groupBy('servico_codigo');
        $resultado = [];
        foreach ($this->servicos($competencia) as $s) {
            $resultado[$s->codigo] = $this->resumir($porServico[$s->codigo] ?? collect());
        }

        return $resultado;
    }

    /**
     * Analista × obrigação: uma linha por responsável (e "sem responsável"), uma célula por serviço.
     *
     * @return list<array{responsavel_id: ?int, nome: string, total: array<string, int>, servicos: array<string, array<string, int>>}>
     */
    public function analistaPorServico(Competencia $competencia): array
    {
        $contagens = $this->contagens($competencia)->where('situacao', '<>', 'nao_aplicavel');
        $nomes = DB::table('dp.usuarios')->whereIn('id', $contagens->pluck('responsavel_id')->filter()->unique())->pluck('nome', 'id');

        $linhas = [];
        foreach ($contagens->groupBy(fn ($c) => $c->responsavel_id ?? 0) as $id => $grupo) {
            $linhas[] = [
                'responsavel_id' => $id === 0 ? null : (int) $id,
                'nome' => $id === 0 ? 'Sem responsável' : ($nomes[$id] ?? "Usuário {$id}"),
                'total' => $this->resumir($grupo),
                'servicos' => $grupo->groupBy('servico_codigo')->map(fn ($g) => $this->resumir($g))->all(),
            ];
        }

        // Alfabético em português (acentos e maiúsculas); "sem responsável" por último.
        $collator = new \Collator('pt_BR');
        usort($linhas, fn ($a, $b) => ($a['responsavel_id'] === null) <=> ($b['responsavel_id'] === null)
            ?: $collator->compare($a['nome'], $b['nome']));

        return $linhas;
    }

    /**
     * @param  Collection<int, object>  $contagens
     * @return array{aplicaveis: int, concluidas: int, percentual: int, situacoes: array<string, int>, em_atraso: int}
     */
    private function resumir(Collection $contagens): array
    {
        $situacoes = array_fill_keys(self::ORDEM, 0);
        foreach ($contagens as $c) {
            if ($c->situacao !== 'nao_aplicavel') {
                $situacoes[$c->situacao] = ($situacoes[$c->situacao] ?? 0) + (int) $c->n;
            }
        }
        $aplicaveis = array_sum($situacoes);

        return [
            'aplicaveis' => $aplicaveis,
            'concluidas' => $situacoes['concluida'],
            'em_atraso' => $situacoes[Situacao::EM_ATRASO],
            'percentual' => $aplicaveis > 0 ? (int) floor($situacoes['concluida'] * 100 / $aplicaveis) : 0,
            'situacoes' => $situacoes,
        ];
    }

    // ---------------------------------------------------------------- listas de atenção (competências abertas)

    /** Janela de vencimento: de hoje (inclusive) até hoje + DIAS_VENCIMENTO (inclusive). */
    public function limiteVencimento(): string
    {
        return date('Y-m-d', strtotime($this->hoje.' +'.self::DIAS_VENCIMENTO.' days'));
    }

    /** Registros não finais de competências abertas, com dados para listar. */
    private function naoFinais(): Builder
    {
        return DB::table('dp.registros as r')
            ->join('dp.competencias as c', 'c.id', '=', 'r.competencia_id')
            ->where('c.status', Competencia::ABERTA)
            ->whereNotIn('r.status', Situacao::STATUS_FINAIS);
    }

    private function listar(Builder $q): array
    {
        $q = $this->filtrar($q);
        $total = (clone $q)->count();
        $itens = $q
            ->join('dp.empresas as e', 'e.id', '=', 'r.empresa_id')
            ->join('dp.servicos as s', 's.codigo', '=', 'r.servico_codigo')
            ->leftJoin('dp.usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->orderBy('r.prazo')->orderBy('e.razao_social')->orderBy('s.ordem')
            ->limit(self::LIMITE_LISTA)
            ->get(['r.id', 'r.competencia_id', 'c.referencia', 'r.status', 'r.prazo', 'r.pendencias',
                'e.codigo', 'e.razao_social', 's.nome_curto', 'u.nome as responsavel'])
            ->map(function ($i) {
                $i->situacao = Situacao::de($i->prazo, $i->status, $this->hoje);
                $i->dias = (int) round((strtotime($i->prazo ?? $this->hoje) - strtotime($this->hoje)) / 86400);

                return $i;
            });

        return ['total' => $total, 'itens' => $itens];
    }

    /** Prazo de hoje até hoje + 7 dias, ainda não finalizados. */
    public function proximosVencimentos(): array
    {
        return $this->listar($this->naoFinais()->whereBetween('r.prazo', [$this->hoje, $this->limiteVencimento()]));
    }

    /** Prazo vencido e status não final; os mais antigos primeiro. */
    public function atrasos(): array
    {
        return $this->listar($this->naoFinais()->where('r.prazo', '<', $this->hoje));
    }

    public function aguardandoDocumentacao(): array
    {
        return $this->listar($this->naoFinais()->where('r.status', 'aguardando_documentacao'));
    }

    // ---------------------------------------------------------------- solicitações por demanda

    /**
     * Solicitações em aberto por tipo (não dependem de competência).
     *
     * @return array<string, array{abertas: int, em_atraso: int, aguardando_documentacao: int}>
     */
    public function solicitacoesPorTipo(): array
    {
        $linhas = $this->filtrar(DB::table('dp.solicitacoes as r'))
            ->whereNotIn('r.status', Situacao::STATUS_FINAIS)
            ->groupBy('r.tipo')
            ->selectRaw("r.tipo::text AS tipo, count(*)::int AS abertas,
                count(*) FILTER (WHERE r.prazo < ?::date)::int AS em_atraso,
                count(*) FILTER (WHERE r.status = 'aguardando_documentacao')::int AS aguardando_documentacao", [$this->hoje])
            ->get()->keyBy('tipo');

        $resultado = [];
        foreach (Catalogo::TIPOS as $tipo => $_) {
            $l = $linhas[$tipo] ?? null;
            $resultado[$tipo] = ['abertas' => $l->abertas ?? 0, 'em_atraso' => $l->em_atraso ?? 0, 'aguardando_documentacao' => $l->aguardando_documentacao ?? 0];
        }

        return $resultado;
    }
}
