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

    protected $table = 'empresas';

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

    /**
     * Auditor da empresa (08/12/2026): com ele, a auditoria é obrigatória antes de concluir.
     *
     * @return BelongsTo<User, $this>
     */
    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }
}
