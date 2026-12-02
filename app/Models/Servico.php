<?php

namespace App\Models;

use App\Domain\Prazos\DefinicaoServico;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Servico extends Model
{
    /** Fechamento da folha: na folha, a revisão interna vem antes de "Enviada ao cliente" (02/12/2026). */
    public const FOLHA = 'folha';

    protected $table = 'servicos';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'regra_prazo' => 'array',
            'mes_competencia' => 'integer',
            'ordem' => 'integer',
        ];
    }

    /**
     * tipos_aplicaveis vem do Postgres como literal de array ("{variavel,fixa}").
     *
     * @return list<string>
     */
    public function tiposAplicaveis(): array
    {
        $bruto = trim((string) $this->getRawOriginal('tipos_aplicaveis'), '{}');

        return $bruto === '' ? [] : explode(',', $bruto);
    }

    public function definicao(): DefinicaoServico
    {
        return new DefinicaoServico($this->codigo, $this->regra_prazo, $this->tiposAplicaveis(), $this->mes_competencia);
    }

    /** @return HasMany<ServicoEtapa, $this> */
    public function etapas(): HasMany
    {
        return $this->hasMany(ServicoEtapa::class, 'servico_codigo')->orderBy('ordem');
    }
}
