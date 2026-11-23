<?php

namespace App\Livewire;

use App\Domain\Painel\ResumoPainel;
use App\Models\Competencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Painel da competência (somente leitura): totais, andamento por obrigação, analista × obrigação
 * e listas de atenção (próximos vencimentos, atrasos, aguardando documentação) das competências abertas.
 */
#[Title('Painel — Logic DP')]
class Painel extends Component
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
    }

    public function render()
    {
        $competencia = Competencia::query()->findOrFail($this->competenciaId);
        if (! in_array($this->responsavel, ['', 'eu', 'nenhum'], true) && ! ctype_digit($this->responsavel)) {
            $this->responsavel = '';
        }
        $filtro = $this->responsavel === 'eu' ? (string) auth()->id() : $this->responsavel;
        $resumo = new ResumoPainel(now()->toDateString(), $filtro);

        return view('livewire.painel', [
            'competencia' => $competencia,
            'competencias' => Competencia::query()->orderByDesc('referencia')->get(['id', 'referencia', 'status']),
            'servicos' => $resumo->servicos($competencia),
            'totais' => $resumo->totais($competencia),
            'andamento' => $resumo->andamentoPorServico($competencia),
            'analistas' => $resumo->analistaPorServico($competencia),
            'vencimentos' => $resumo->proximosVencimentos(),
            'atrasos' => $resumo->atrasos(),
            'aguardando' => $resumo->aguardandoDocumentacao(),
            'solicitacoes' => $resumo->solicitacoesPorTipo(),
            // Quem tem atividade nesta competência ou em qualquer aberta (as listas de atenção cobrem todas as abertas).
            'responsaveis' => DB::table('dp.usuarios as u')
                ->whereExists(fn ($q) => $q->from('dp.registros as r')
                    ->join('dp.competencias as c', 'c.id', '=', 'r.competencia_id')
                    ->whereColumn('r.responsavel_id', 'u.id')
                    ->where(fn ($q) => $q->where('c.id', $competencia->id)->orWhere('c.status', Competencia::ABERTA)))
                ->orderBy('u.nome')->get(['u.id', 'u.nome']),
            'limiteVencimento' => $resumo->limiteVencimento(),
            // Filtros repassados aos links para as Rotinas.
            'filtroRotinas' => $this->responsavel === '' ? [] : ['responsavel' => $this->responsavel],
        ]);
    }
}
