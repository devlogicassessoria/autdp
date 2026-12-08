<?php

namespace App\Models;

use App\Domain\Rotinas\Visibilidade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um registro por empresa × serviço × competência (registros).
 */
class Registro extends Model
{
    protected $table = 'registros';

    protected $guarded = ['id', 'competencia_id', 'empresa_id', 'servico_codigo', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'prazo_base' => 'date',
            'prazo' => 'date',
            'data_inicio' => 'date',
            'data_conclusao' => 'date',
            'entrega_confirmada' => 'boolean',
            'revisado_em' => 'datetime',
            'auditado_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<Competencia, $this> */
    public function competencia(): BelongsTo
    {
        return $this->belongsTo(Competencia::class);
    }

    /** @return BelongsTo<Empresa, $this> */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** @return BelongsTo<Servico, $this> */
    public function servico(): BelongsTo
    {
        return $this->belongsTo(Servico::class, 'servico_codigo');
    }

    /** @return BelongsTo<User, $this> */
    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    /**
     * Quem marcou "Revisado" na revisão interna (02/12/2026).
     *
     * @return BelongsTo<User, $this>
     */
    public function revisadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por_id');
    }

    /**
     * Quem marcou "Auditado" na auditoria (08/12/2026).
     *
     * @return BelongsTo<User, $this>
     */
    public function auditadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditado_por_id');
    }

    /**
     * Atividades que o usuário vê nas Rotinas (condição única em Visibilidade).
     *
     * @param  Builder<Registro>  $query
     */
    public function scopeVisiveisPara(Builder $query, User $usuario): void
    {
        Visibilidade::filtrar($query, $usuario, $this->getTable());
    }
}
