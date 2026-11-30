<?php

namespace App\Domain\Rotinas;

use App\Models\Registro;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Quem vê (e abre) cada atividade nas Rotinas — decisão de 30/11/2026 (docs/regras-negocio.md §3, "Visibilidade nas Rotinas").
 *
 * Gerente e visualizador veem tudo. Colaborador vê só a atividade de que é responsável
 * (registros.responsavel_id) ou de empresa de que é o analista (empresas.analista_id, o atual).
 * Atividade sem responsável de empresa sem analista: só a gerência (e o visualizador, que só lê).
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

    public static function veTudo(User $usuario): bool
    {
        return in_array($usuario->papel, [User::PAPEL_GERENTE, User::PAPEL_VISUALIZADOR], true);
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

        return $q->where(fn ($w) => $w
            ->where("{$alias}.responsavel_id", $usuario->id)
            ->orWhereExists(fn (Builder $e) => $e->from('empresas as empresa_visivel')
                ->whereColumn('empresa_visivel.id', "{$alias}.empresa_id")
                ->where('empresa_visivel.analista_id', $usuario->id)));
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
