<?php

namespace App\Livewire;

use App\Domain\Equipe\ConfigurarVisibilidade;
use App\Domain\Rotinas\Visibilidade;
use App\Models\Historico;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Equipe (só a gerência): o que cada pessoa vê de cada serviço nas Rotinas (decisão de 07/12/2026, regras §3),
 * independente do papel. Os serviços aparecem agrupados (servicos.grupo). Regras em ConfigurarVisibilidade.
 */
#[Title('Equipe — Logic DP')]
class Equipe extends Component
{
    #[Locked]
    public ?int $usuarioId = null;

    /** @var array<string, string> servico_codigo → padrao|todas|carteira|nenhuma */
    public array $escolhas = [];

    public ?string $mensagem = null;

    public ?string $erro = null;

    public function mount(): void
    {
        Gate::authorize('gerenciar');
    }

    public function abrir(int $id): void
    {
        Gate::authorize('gerenciar');
        $this->erro = null;
        $usuario = User::query()->findOrFail($id);
        if ($usuario->isGerente()) {
            $this->erro = 'O gerente vê sempre todas as rotinas.';

            return;
        }
        $this->usuarioId = $usuario->id;
        $configurados = DB::table('usuario_visibilidade')->where('usuario_id', $usuario->id)->pluck('escopo', 'servico_codigo')->all();
        $this->escolhas = $this->servicos()->mapWithKeys(fn ($s) => [$s->codigo => $configurados[$s->codigo] ?? ConfigurarVisibilidade::PADRAO])->all();
        $this->mensagem = null;
        $this->erro = null;
    }

    /** Aplica a mesma opção a todos os serviços de um grupo. */
    public function aplicarAoGrupo(string $grupo, string $escopo): void
    {
        foreach ($this->servicos()->where('grupo', $grupo) as $s) {
            $this->escolhas[$s->codigo] = $escopo;
        }
    }

    public function salvar(ConfigurarVisibilidade $configurar): void
    {
        Gate::authorize('gerenciar');
        $this->mensagem = null;
        $this->erro = null;
        try {
            $n = $configurar->salvar(User::query()->findOrFail($this->usuarioId), $this->escolhas, auth()->user());
            $this->mensagem = $n > 0 ? 'Visibilidade salva.' : 'Nada mudou.';
        } catch (DomainException $e) {
            $this->erro = $e->getMessage();
        }
    }

    public function fecharPainel(): void
    {
        $this->reset(['usuarioId', 'escolhas', 'mensagem', 'erro']);
    }

    /** @return Collection<int, object> */
    private function servicos(): Collection
    {
        return DB::table('servicos')->orderBy('ordem')->get(['codigo', 'nome', 'nome_curto', 'grupo']);
    }

    /**
     * Escopo efetivo de um grupo para a lista: o mesmo em todos os serviços do grupo, ou null ("Misto");
     * e se algum serviço do grupo tem configuração própria.
     *
     * @return array{0: ?string, 1: bool}
     */
    private function resumo(User $u, Collection $lista, Collection $configs): array
    {
        if ($u->isGerente()) {
            return [Visibilidade::TODAS, false];
        }
        $cfg = $configs->pluck('escopo', 'servico_codigo');
        $padrao = Visibilidade::padraoDoPapel($u);
        $efetivos = $lista->map(fn ($s) => $cfg[$s->codigo] ?? $padrao)->unique();

        return [$efetivos->count() === 1 ? $efetivos->first() : null, $lista->contains(fn ($s) => isset($cfg[$s->codigo]))];
    }

    public function render()
    {
        Gate::authorize('gerenciar');
        $servicos = $this->servicos();
        $usuarios = User::query()->orderByDesc('ativo')->orderBy('nome')->get();
        $configs = DB::table('usuario_visibilidade')->get()->groupBy('usuario_id');

        $usuario = $this->usuarioId ? $usuarios->firstWhere('id', $this->usuarioId) : null;
        $historico = $usuario
            ? Historico::query()->from('historico as h')->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
                ->where('h.entidade', 'usuario')->where('h.entidade_id', $usuario->id)->where('h.acao', 'visibilidade')
                ->orderByDesc('h.ocorrido_em')->limit(20)->get(['h.*', 'u.nome as quem'])
            : collect();

        return view('livewire.equipe', [
            'servicos' => $servicos,
            'grupos' => $servicos->groupBy('grupo'),
            'usuarios' => $usuarios,
            'resumos' => $usuarios->mapWithKeys(fn (User $u) => [$u->id => $servicos->groupBy('grupo')
                ->map(fn ($lista) => $this->resumo($u, $lista, $configs[$u->id] ?? collect()))->all()])->all(),
            'usuario' => $usuario,
            'historico' => $historico,
            'nomes' => $servicos->pluck('nome_curto', 'codigo'),
        ]);
    }
}
