<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Solicitação por demanda (solicitacoes): admissão, férias, rescisão, 13º avulso, afastamento, rubricas, outra.
 * Não pertence a competência. Gravada só pelas classes de App\Domain\Solicitacoes.
 */
class Solicitacao extends Model
{
    protected $table = 'solicitacoes';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'recebida_em' => 'date',
            'documentacao_completa' => 'boolean',
            'documentacao_completa_em' => 'date',
            'prazo' => 'date',
            'entrega_confirmada' => 'boolean',
            'concluida_em' => 'date',
            'revisado_em' => 'datetime',
            'auditado_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<Empresa, $this> */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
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

    /** Documentação ainda incompleta: sem prazo (regras §5). */
    public function documentacaoIncompleta(): bool
    {
        return ! $this->documentacao_completa && $this->documentacao_completa_em === null;
    }
}
