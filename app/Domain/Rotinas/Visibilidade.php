<?php

namespace App\Domain\Rotinas;

use App\Models\Registro;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quem vê (e abre) cada atividade nas Rotinas — decisões de 30/11 e 07/12/2026 (docs/regras-negocio.md §3,
 * "Visibilidade nas Rotinas").
 *
 * Por serviço, cada usuário tem um escopo (usuario_visibilidade, definido pela gerência na tela Equipe):
 * - todas: vê todas as atividades do serviço;
 * - carteira: só a atividade de que é responsável (registros.responsavel_id) ou de empresa de que é o analista
 *   (empresas.analista_id, o atual) ou o auditor (empresas.auditor_id, o atual — 08/12/2026);
 * - nenhuma: não vê o serviço.
 * Sem configuração vale o padrão do papel: gerente e visualizador "todas", colaborador e auditor "carteira".
 * O gerente vê sempre tudo (não pode ser restringido). O escopo não dá permissão de escrita: isso continua com o papel.
 *
 * Único lugar da condição: a RegistroPolicy, o quadro, os totais, os filtros e os links das outras telas usam esta classe.
 */
final class Visibilidade
{
    /**
     * Atividades cuja visibilidade já foi conferida no banco, sob a trava da linha, dentro de confirmadaDurante():
     * evita repetir a mesma consulta a cada etapa e no salvamento da mesma atividade (alteração em massa).
     *
     * @var array<string, true> "usuario:registro"
     */
    private static array $confirmadas = [];

    public const TODAS = 'todas';

    public const CARTEIRA = 'carteira';

    public const NENHUMA = 'nenhuma';

    public const ESCOPOS = [self::TODAS, self::CARTEIRA, self::NENHUMA];

    public const ROTULOS = [
        self::TODAS => 'Todas as rotinas',
        self::CARTEIRA => 'Só as da carteira dele',
        self::NENHUMA => 'Não vê',
    ];

    /** Escopos já calculados nesta requisição, por instância de usuário. @var \WeakMap<User, array<string, string>>|null */
    private static ?\WeakMap $cache = null;

    /** Escopo de quem não tem configuração para o serviço. */
    public static function padraoDoPapel(User $usuario): string
    {
        return in_array($usuario->papel, [User::PAPEL_COLABORADOR, User::PAPEL_AUDITOR], true) ? self::CARTEIRA : self::TODAS;
    }

    /**
     * Escopo efetivo de cada serviço do catálogo para o usuário.
     *
     * @return array<string, string> servico_codigo → todas|carteira|nenhuma
     */
    public static function escopos(User $usuario): array
    {
        self::$cache ??= new \WeakMap;

        return self::$cache[$usuario] ??= self::calcular($usuario);
    }

    /** Esquece os escopos calculados (depois de a gerência alterar a configuração). */
    public static function esquecer(?User $usuario = null): void
    {
        if ($usuario === null) {
            self::$cache = null;
        } elseif (self::$cache !== null) {
            unset(self::$cache[$usuario]);
        }
    }

    /** @return array<string, string> */
    private static function calcular(User $usuario): array
    {
        $servicos = DB::table('servicos')->orderBy('ordem')->pluck('codigo')->all();
        $padrao = self::padraoDoPapel($usuario);
        if ($usuario->isGerente()) {
            return array_fill_keys($servicos, self::TODAS);
        }
        $configurados = DB::table('usuario_visibilidade')->where('usuario_id', $usuario->id)->pluck('escopo', 'servico_codigo')->all();

        return array_combine($servicos, array_map(fn ($s) => $configurados[$s] ?? $padrao, $servicos)) ?: [];
    }

    /** @return list<string> serviços que o usuário vê (todas ou carteira), na ordem do catálogo */
    public static function servicosVisiveis(User $usuario): array
    {
        return array_keys(array_filter(self::escopos($usuario), fn ($e) => $e !== self::NENHUMA));
    }

    public static function veTudo(User $usuario): bool
    {
        return ! in_array(self::CARTEIRA, self::escopos($usuario), true) && ! in_array(self::NENHUMA, self::escopos($usuario), true);
    }

    /**
     * Restringe uma consulta sobre registros às atividades que o usuário vê.
     *
     * @template T of Builder|EloquentBuilder
     *
     * @param  T  $q
     * @param  string  $alias  nome/alias da tabela registros na consulta (ex.: "r")
     * @return T
     */
    public static function filtrar(Builder|EloquentBuilder $q, User $usuario, string $alias = 'r'): Builder|EloquentBuilder
    {
        if (self::veTudo($usuario)) {
            return $q;
        }
        $escopos = self::escopos($usuario);
        $todas = array_keys(array_filter($escopos, fn ($e) => $e === self::TODAS));
        $carteira = array_keys(array_filter($escopos, fn ($e) => $e === self::CARTEIRA));
        if ($todas === [] && $carteira === []) {
            return $q->whereRaw('false');
        }

        return $q->where(function ($w) use ($alias, $todas, $carteira, $usuario) {
            if ($todas !== []) {
                $w->orWhereIn("{$alias}.servico_codigo", $todas);
            }
            if ($carteira !== []) {
                $w->orWhere(fn ($c) => $c->whereIn("{$alias}.servico_codigo", $carteira)
                    ->where(fn ($d) => $d->where("{$alias}.responsavel_id", $usuario->id)
                        ->orWhereExists(fn (Builder $e) => $e->from('empresas as empresa_visivel')
                            ->whereColumn('empresa_visivel.id', "{$alias}.empresa_id")
                            ->where(fn (Builder $p) => $p->where('empresa_visivel.analista_id', $usuario->id)
                                ->orWhere('empresa_visivel.auditor_id', $usuario->id)))));
            }
        });
    }

    public static function podeVer(User $usuario, Registro $registro): bool
    {
        return self::veTudo($usuario)
            || isset(self::$confirmadas["{$usuario->id}:{$registro->id}"])
            || Registro::query()->whereKey($registro->id)->visiveisPara($usuario)->exists();
    }

    /**
     * Executa $acao reaproveitando uma conferência de visibilidade já feita para esta atividade.
     * Só chame depois de conferir podeVer() com a linha de registros travada (lockForUpdate) na mesma transação:
     * a carteira não muda por essa atividade até o fim da transação da atividade.
     *
     * @template T
     *
     * @param  callable(): T  $acao
     * @return T
     */
    public static function confirmadaDurante(User $usuario, Registro $registro, callable $acao): mixed
    {
        $chave = "{$usuario->id}:{$registro->id}";
        self::$confirmadas[$chave] = true;
        try {
            return $acao();
        } finally {
            unset(self::$confirmadas[$chave]);
        }
    }

    /**
     * Quais destes ids o usuário vê (para os links "abrir em Rotinas" das outras telas).
     *
     * @param  iterable<int|null>  $ids
     * @return array<int, true>
     */
    public static function idsVisiveis(User $usuario, iterable $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : iterator_to_array($ids, false)))));
        if ($ids === []) {
            return [];
        }
        if (self::veTudo($usuario)) {
            return array_fill_keys($ids, true);
        }

        return array_fill_keys(
            Registro::query()->whereKey($ids)->visiveisPara($usuario)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            true,
        );
    }
}
