<?php

namespace App\Domain\Competencias;

use App\Domain\Prazos\Data;
use App\Models\Competencia;
use App\Models\Historico;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Abre a competência e gera um registro por empresa elegível × serviço do mês (só gerente).
 */
class AbrirCompetencia
{
    public function __construct(private GeradorRegistros $gerador) {}

    public function executar(DateTimeInterface|string $referencia, User $gerente, ?string $hoje = null): Competencia
    {
        Gate::forUser($gerente)->authorize('abrir', Competencia::class);
        $ref = CarbonImmutable::instance(Data::competencia($referencia));

        return DB::transaction(function () use ($ref, $gerente, $hoje) {
            // Uma abertura por vez (evita duas competências/sequência quebrada em cliques simultâneos).
            DB::statement('LOCK TABLE competencias IN SHARE ROW EXCLUSIVE MODE');

            if (Competencia::query()->where('referencia', $ref->format('Y-m-d'))->exists()) {
                throw new CompetenciaException("A competência {$ref->format('m/Y')} já existe.");
            }

            $esperada = PreviaAbertura::proximaReferencia($hoje);
            if (! $ref->equalTo($esperada)) {
                throw new CompetenciaException("A próxima competência a abrir é {$esperada->format('m/Y')}, não {$ref->format('m/Y')}.");
            }

            $limite = PreviaAbertura::podeAbrirAte($hoje);
            if ($ref->greaterThan($limite)) {
                throw new CompetenciaException("A competência {$ref->format('m/Y')} só pode ser aberta a partir de ".PreviaAbertura::liberadaEm($ref)->format('d/m/Y').'.');
            }

            $previa = PreviaAbertura::para($ref);
            if ($previa->bloqueada()) {
                throw new CompetenciaException('Corrija o tipo de folha antes de abrir: '.implode('; ', $previa->semTipoFolha).'.');
            }

            $competencia = Competencia::create([
                'referencia' => $ref->format('Y-m-d'),
                'status' => Competencia::ABERTA,
                'aberta_em' => now(),
                'aberta_por' => $gerente->id,
            ]);

            $totais = $this->gerador->gerar($competencia);

            Historico::registrar('competencia', $competencia->id, 'abertura', null,
                ['referencia' => $ref->format('Y-m-d')] + $totais, $gerente->id);

            return $competencia;
        });
    }
}
