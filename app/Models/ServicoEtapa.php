<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServicoEtapa extends Model
{
    protected $table = 'dp.servico_etapas';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['indica_entrega' => 'boolean', 'ordem' => 'integer'];
    }

    /** @return BelongsTo<Servico, $this> */
    public function servico(): BelongsTo
    {
        return $this->belongsTo(Servico::class, 'servico_codigo');
    }
}
