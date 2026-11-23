<?php

namespace App\Models;

use Database\Factories\EmpresaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Empresa extends Model
{
    /** @use HasFactory<EmpresaFactory> */
    use HasFactory;

    public const TIPOS_FOLHA = ['variavel', 'fixa', 'domestica', 'prolabore', 'sem_folha'];

    protected $table = 'dp.empresas';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'codigo_dominio' => 'boolean',
            'qtd_funcionarios' => 'integer',
            'inicio_competencia' => 'date',
            'saida_competencia' => 'date',
            'ativo' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function analista(): BelongsTo
    {
        return $this->belongsTo(User::class, 'analista_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsavelRescisao(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resp_rescisao_id');
    }
}
