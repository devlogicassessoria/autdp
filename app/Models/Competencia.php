<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $referencia
 * @property string $status aberta|fechada
 */
class Competencia extends Model
{
    public const ABERTA = 'aberta';

    public const FECHADA = 'fechada';

    protected $table = 'dp.competencias';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'referencia' => 'date',
            'aberta_em' => 'datetime',
            'fechada_em' => 'datetime',
        ];
    }

    public function isAberta(): bool
    {
        return $this->status === self::ABERTA;
    }

    /** "11/2026" */
    public function rotulo(): string
    {
        return $this->referencia->format('m/Y');
    }

    /** @return HasMany<Registro, $this> */
    public function registros(): HasMany
    {
        return $this->hasMany(Registro::class);
    }

    /** @return BelongsTo<User, $this> */
    public function abertaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aberta_por');
    }

    /** @return BelongsTo<User, $this> */
    public function fechadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fechada_por');
    }
}
