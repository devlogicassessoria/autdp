<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Feriado extends Model
{
    protected $table = 'dp.feriados';

    protected $primaryKey = 'data';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['data', 'descricao', 'abrangencia'];

    /**
     * Lista de datas (Y-m-d) para injetar nas classes de App\Domain\Prazos.
     *
     * @return list<string>
     */
    public static function datas(): array
    {
        return static::query()->orderBy('data')->pluck('data')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }
}
