<?php

namespace App\Livewire;

use App\Domain\Competencias\CompetenciaEscolhida;
use App\Domain\Cronograma\CronogramaCompetencia;
use App\Models\Competencia;
use App\Models\Feriado;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Cronograma de prazos da competência (somente leitura): calendário com concluídas/previstas por obrigação
 * em cada data de prazo, dias não úteis e feriados; tabela equivalente abaixo.
 */
#[Title('Cronograma — Logic DP')]
class Cronograma extends Component
{
    #[Locked]
    public int $competenciaId;

    /** '' todos · 'eu' · 'nenhum' · id do usuário */
    #[Url(except: '')]
    public string $responsavel = '';

    public function mount(Competencia $competencia): void
    {
        Gate::authorize('viewAny', Competencia::class);
        $this->competenciaId = $competencia->id;
        CompetenciaEscolhida::lembrar($competencia);
    }

    public function render()
    {
        $competencia = Competencia::query()->findOrFail($this->competenciaId);
        if (! in_array($this->responsavel, ['', 'eu', 'nenhum'], true) && ! ctype_digit($this->responsavel)) {
            $this->responsavel = '';
        }
        $filtro = $this->responsavel === 'eu' ? (string) auth()->id() : $this->responsavel;

        $feriados = Feriado::query()->orderBy('data')->get(['data', 'descricao'])
            ->mapWithKeys(fn ($f) => [substr((string) $f->data, 0, 10) => $f->descricao])->all();
        $cronograma = new CronogramaCompetencia(now()->toDateString(), $feriados, $filtro);
        $prazos = $cronograma->prazos($competencia);

        return view('livewire.cronograma', [
            'competencia' => $competencia,
            'competencias' => Competencia::query()->orderByDesc('referencia')->get(['id', 'referencia', 'status']),
            'prazos' => $prazos,
            'meses' => $cronograma->meses($competencia, $prazos),
            'responsaveis' => DB::table('usuarios as u')
                ->whereExists(fn ($q) => $q->from('registros as r')->whereColumn('r.responsavel_id', 'u.id')
                    ->where('r.competencia_id', $competencia->id))
                ->orderBy('u.nome')->get(['u.id', 'u.nome']),
            'filtroRotinas' => $this->responsavel === '' ? [] : ['responsavel' => $this->responsavel],
        ]);
    }
}
