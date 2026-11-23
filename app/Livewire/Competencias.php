<?php

namespace App\Livewire;

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\CompetenciaException;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Competencias\PreviaAbertura;
use App\Domain\Competencias\ReabrirCompetencia;
use App\Models\Competencia;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Lista de competências; abrir (com prévia), fechar (com aviso) e reabrir (com justificativa).
 * Ações só para gerente — verificadas aqui (Policy) e no domínio/banco.
 */
#[Title('Competências — Logic DP')]
class Competencias extends Component
{
    /** abrir | fechar | reabrir | null */
    public ?string $acao = null;

    /** Referência mostrada na prévia (Y-m-d): a confirmação abre exatamente esta. */
    #[Locked]
    public ?string $referenciaPrevia = null;

    #[Locked]
    public ?int $competenciaId = null;

    public bool $confirmarNaoConcluidas = false;

    public string $justificativa = '';

    public ?string $mensagem = null;

    public ?string $erro = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Competencia::class);
    }

    public function prepararAbertura(): void
    {
        Gate::authorize('abrir', Competencia::class);
        $this->limpar();
        $this->acao = 'abrir';
        $this->referenciaPrevia = PreviaAbertura::proximaReferencia()->format('Y-m-d');
    }

    public function abrir(AbrirCompetencia $abrir): void
    {
        Gate::authorize('abrir', Competencia::class);
        if ($this->referenciaPrevia === null) {
            $this->erro = 'Abra a prévia antes de confirmar.';

            return;
        }
        $this->executar(function () use ($abrir) {
            // Se outra pessoa abriu esta competência depois da prévia, o domínio recusa — nunca abre a seguinte.
            $c = $abrir->executar($this->referenciaPrevia, auth()->user());

            return "Competência {$c->rotulo()} aberta com {$c->registros()->count()} registros.";
        });
    }

    public function prepararFechamento(int $id): void
    {
        Gate::authorize('fechar', Competencia::findOrFail($id));
        $this->limpar();
        $this->acao = 'fechar';
        $this->competenciaId = $id;
    }

    public function fechar(FecharCompetencia $fechar): void
    {
        $competencia = Competencia::findOrFail($this->competenciaId);
        Gate::authorize('fechar', $competencia);
        $this->executar(function () use ($fechar, $competencia) {
            $arquivo = $fechar->executar($competencia, auth()->user(), $this->confirmarNaoConcluidas);

            return "Competência {$competencia->rotulo()} fechada. Cópia de segurança: storage/app/private/{$arquivo}";
        });
    }

    public function prepararReabertura(int $id): void
    {
        Gate::authorize('reabrir', Competencia::findOrFail($id));
        $this->limpar();
        $this->acao = 'reabrir';
        $this->competenciaId = $id;
    }

    public function reabrir(ReabrirCompetencia $reabrir): void
    {
        $competencia = Competencia::findOrFail($this->competenciaId);
        Gate::authorize('reabrir', $competencia);
        $this->executar(function () use ($reabrir, $competencia) {
            $reabrir->executar($competencia, auth()->user(), $this->justificativa);

            return "Competência {$competencia->rotulo()} reaberta.";
        });
    }

    public function cancelar(): void
    {
        $this->limpar();
    }

    private function executar(callable $operacao): void
    {
        try {
            $this->mensagem = $operacao();
            $this->limpar(manterMensagem: true);
        } catch (CompetenciaException $e) {
            $this->erro = $e->getMessage();
        }
    }

    private function limpar(bool $manterMensagem = false): void
    {
        $this->reset(['acao', 'competenciaId', 'referenciaPrevia', 'confirmarNaoConcluidas', 'justificativa', 'erro']);
        if (! $manterMensagem) {
            $this->mensagem = null;
        }
    }

    public function render()
    {
        $hoje = now()->toDateString();
        $competencias = Competencia::query()
            ->orderByDesc('referencia')
            ->withCount([
                'registros as total' => fn ($q) => $q->where('status', '<>', 'nao_aplicavel'),
                'registros as concluidas' => fn ($q) => $q->where('status', 'concluida'),
                'registros as em_atraso' => fn ($q) => $q->whereNotIn('status', ['concluida', 'nao_aplicavel', 'suspensa'])->where('prazo', '<', $hoje),
            ])
            ->with(['abertaPor:id,nome', 'fechadaPor:id,nome'])
            ->get();

        $selecionada = $this->competenciaId ? $competencias->firstWhere('id', $this->competenciaId) : null;

        return view('livewire.competencias', [
            'competencias' => $competencias,
            'podeAbrir' => Gate::allows('abrir', Competencia::class),
            'proxima' => PreviaAbertura::proximaReferencia($hoje),
            'limite' => PreviaAbertura::podeAbrirAte($hoje),
            'previa' => $this->acao === 'abrir' && $this->referenciaPrevia ? PreviaAbertura::para(CarbonImmutable::parse($this->referenciaPrevia)) : null,
            'selecionada' => $selecionada,
            'naoConcluidas' => $this->acao === 'fechar' && $selecionada ? FecharCompetencia::naoConcluidas($selecionada) : 0,
            'historico' => $selecionada ? DB::table('dp.historico')->where('entidade', 'competencia')->where('entidade_id', $selecionada->id)
                ->orderByDesc('ocorrido_em')->limit(5)->get() : collect(),
        ]);
    }
}
