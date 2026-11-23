<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Auditoria (dp.historico). Somente inclusão.
 */
class Historico extends Model
{
    protected $table = 'dp.historico';

    public $timestamps = false;

    protected $fillable = ['entidade', 'entidade_id', 'acao', 'valor_anterior', 'valor_novo', 'usuario_id'];

    protected function casts(): array
    {
        return [
            'valor_anterior' => 'array',
            'valor_novo' => 'array',
            'ocorrido_em' => 'datetime',
        ];
    }

    public static function registrar(string $entidade, int $entidadeId, string $acao, ?array $anterior, ?array $novo, ?int $usuarioId = null): self
    {
        return static::create([
            'entidade' => $entidade,
            'entidade_id' => $entidadeId,
            'acao' => $acao,
            'valor_anterior' => $anterior,
            'valor_novo' => $novo,
            'usuario_id' => $usuarioId,
        ]);
    }
}
