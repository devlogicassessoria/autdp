<?php

namespace App\Livewire\Concerns;

use App\Support\FiltrosAvancados;
use App\Support\Ordenacao;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Filtros avançados por condição + ordenação pelas colunas (02/12/2026), para as telas de lista.
 *
 * - $f (URL): condições aplicadas, sempre saneadas pelo catálogo do servidor antes de consultar.
 * - $fPrivado: condições aplicadas de campos que não podem ir para a URL (LGPD: CNPJ/CPF). Ficam só no estado
 *   da tela; ao abrir um link elas não vêm junto (e, forjadas na URL, são descartadas).
 * - $condicoes: o formulário do painel "Filtros avançados" (rascunho); só vale depois de "Aplicar".
 * - $ordem (URL): "-coluna" (maior→menor) · "coluna" (menor→maior) · "" (padrão).
 *
 * A tela implementa catalogoFiltros() e ordenacao() e chama prepararFiltrosEOrdenacao() no começo do render().
 * filtrosMudaram() volta à página 1 (a tela pode acrescentar, ex.: refazer a seleção da alteração em massa).
 */
trait FiltrosEOrdenacao
{
    /** @var list<array{c: string, o: string, v: list<string>}> */
    #[Url]
    public array $f = [];

    /** @var list<array{c: string, o: string, v: list<string>}> */
    #[Locked]
    public array $fPrivado = [];

    /** @var list<array{k: int, c: string, o: string, v: list<string>}> */
    public array $condicoes = [];

    #[Url(except: '')]
    public string $ordem = '';

    #[Locked]
    public int $proximaChave = 0;

    #[Locked]
    public bool $formularioIniciado = false;

    /**
     * Linha do formulário → condição aplicada a partir dela (remover uma linha tira só a condição dela).
     *
     * @var array<int, array{c: string, o: string, v: list<string>}>
     */
    #[Locked]
    public array $aplicadaPorLinha = [];

    abstract protected function catalogoFiltros(): FiltrosAvancados;

    abstract protected function ordenacao(): Ordenacao;

    protected function filtrosMudaram(): void
    {
        $this->pagina = 1;
    }

    /** Condições válidas (o que vale na consulta): as da URL e as fora dela. @return list<array{c: string, o: string, v: list<string>}> */
    protected function condicoesAplicadas(): array
    {
        return $this->catalogoFiltros()->ler([...$this->f, ...$this->fPrivado]);
    }

    /** Saneia URL e formulário; na 1ª vez, o formulário mostra o que veio na URL. */
    protected function prepararFiltrosEOrdenacao(): void
    {
        $catalogo = $this->catalogoFiltros();
        [$this->f] = $this->separar($catalogo->ler($this->f));   // campo fora da URL que chegue nela: descartado
        [, $this->fPrivado] = $this->separar($catalogo->ler($this->fPrivado));
        $this->ordem = $this->ordenacao()->sanear($this->ordem);
        if (! $this->formularioIniciado) {
            $this->condicoes = $catalogo->paraFormulario($this->f, $this->proximaChave);
            $this->aplicadaPorLinha = [];
            foreach ($this->condicoes as $i => $linha) {
                $this->aplicadaPorLinha[$linha['k']] = $this->f[$i];
            }
            $this->formularioIniciado = true;
        } else {
            $this->condicoes = FiltrosAvancados::sanearFormulario($this->condicoes, $this->proximaChave);
        }
    }

    /**
     * @param  list<array{c: string, o: string, v: list<string>}>  $condicoes
     * @return array{0: list<array{c: string, o: string, v: list<string>}>, 1: list<array{c: string, o: string, v: list<string>}>} [na URL, fora dela]
     */
    private function separar(array $condicoes): array
    {
        $catalogo = $this->catalogoFiltros();
        $url = $fora = [];
        foreach ($condicoes as $c) {
            if ($catalogo->campo($c['c'])?->naUrl ?? true) {
                $url[] = $c;
            } else {
                $fora[] = $c;
            }
        }

        return [$url, $fora];
    }

    public function adicionarCondicao(): void
    {
        $this->condicoes = FiltrosAvancados::sanearFormulario($this->condicoes, $this->proximaChave);
        if (count($this->condicoes) >= FiltrosAvancados::LIMITE_CONDICOES) {
            return;
        }
        $campo = array_values($this->catalogoFiltros()->campos())[0] ?? null;
        if ($campo === null) {
            return;
        }
        $this->condicoes[] = ['k' => ++$this->proximaChave, 'c' => $campo->chave, 'o' => $campo->operadores()[0], 'v' => []];
    }

    /** Tira a linha do formulário e só a condição aplicada a partir dela; rascunhos das outras linhas não são aplicados. */
    public function removerCondicao(int $chave): void
    {
        $this->condicoes = array_values(array_filter(
            FiltrosAvancados::sanearFormulario($this->condicoes, $this->proximaChave),
            fn ($c) => $c['k'] !== $chave,
        ));
        $aplicada = $this->aplicadaPorLinha[$chave] ?? null;
        unset($this->aplicadaPorLinha[$chave]);
        if ($aplicada === null) {
            return;
        }
        foreach (['f', 'fPrivado'] as $propriedade) {
            $i = array_search($aplicada, $this->{$propriedade}, true);
            if ($i !== false) {
                $lista = $this->{$propriedade};
                array_splice($lista, $i, 1);
                $this->{$propriedade} = $lista;
                $this->filtrosMudaram();

                return;
            }
        }
    }

    public function aplicarFiltros(): void
    {
        $catalogo = $this->catalogoFiltros();
        $this->condicoes = FiltrosAvancados::sanearFormulario($this->condicoes, $this->proximaChave);
        $aplicadas = [];
        $this->aplicadaPorLinha = [];
        foreach ($this->condicoes as $linha) {
            if (count($aplicadas) >= FiltrosAvancados::LIMITE_CONDICOES) {
                break;
            }
            if (($c = $catalogo->condicao($linha)) !== null) {
                $aplicadas[] = $c;
                $this->aplicadaPorLinha[$linha['k']] = $c;
            }
        }
        [$this->f, $this->fPrivado] = $this->separar($aplicadas);
        $this->filtrosMudaram();
    }

    public function limparFiltrosAvancados(): void
    {
        $this->f = [];
        $this->fPrivado = [];
        $this->condicoes = [];
        $this->aplicadaPorLinha = [];
        $this->filtrosMudaram();
    }

    public function ordenarPor(string $coluna): void
    {
        $this->ordem = $this->ordenacao()->proxima($this->ordem, $coluna);
        $this->filtrosMudaram();
    }

    /**
     * Trocar o campo ou o operador de uma linha limpa os valores (o tipo do valor muda).
     * Filtro ou ordem mudando pela URL (voltar/avançar do navegador): página 1.
     */
    public function updatedFiltrosEOrdenacao(string $propriedade): void
    {
        if (preg_match('/^(f|ordem)(\.|$)/', $propriedade)) {
            $this->filtrosMudaram();

            return;
        }
        if (! preg_match('/^condicoes\.(\d+)\.(c|o)$/', $propriedade, $m)) {
            return;
        }
        $i = (int) $m[1];
        $this->condicoes = FiltrosAvancados::sanearFormulario($this->condicoes, $this->proximaChave);
        if (! isset($this->condicoes[$i])) {
            return;
        }
        $campo = $this->catalogoFiltros()->campo($this->condicoes[$i]['c']);
        if ($m[2] === 'c' || $campo === null || ! in_array($this->condicoes[$i]['o'], $campo->operadores(), true)) {
            $this->condicoes[$i]['o'] = $campo?->operadores()[0] ?? FiltrosAvancados::IGUAL;
        }
        $this->condicoes[$i]['v'] = [];
    }

    /** Dados para os partials partes/filtros-avancados e partes/th-ordenavel. @return array<string, mixed> */
    protected function dadosFiltrosEOrdenacao(): array
    {
        return [
            'catalogo' => $this->catalogoFiltros(),
            'aplicadas' => [...$this->f, ...$this->fPrivado],
            'ordenacao' => $this->ordenacao(),
        ];
    }

    /** "Limpar filtros" das telas: também os avançados. */
    protected function limparTodosOsAvancados(): void
    {
        $this->reset(['f', 'fPrivado', 'condicoes', 'aplicadaPorLinha']);
    }
}
