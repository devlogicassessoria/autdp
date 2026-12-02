{{--
    Filtros avançados por condição (campo + operador + valores; todas combinadas com E). Peça única das telas de lista.
    Parâmetros: $catalogo (App\Support\FiltrosAvancados), $condicoes (formulário), $aplicadas (o que vale na lista).
    O servidor valida tudo ao aplicar; o que estiver incompleto ou inválido é ignorado.
    wire:ignore.self: o Livewire não fecha o painel a cada atualização.
--}}
@php
    use App\Support\CampoFiltro;
    use App\Support\FiltrosAvancados;
    $campos = $catalogo->campos();
    $porEscopo = collect($campos)->groupBy(fn ($c) => $c->escopo ?? '');
    $nomesEscopo = ['empresa' => 'Empresa', 'atividade' => 'Atividade'];
    $limite = FiltrosAvancados::LIMITE_CONDICOES;
@endphp
<details class="avancados" wire:ignore.self @if ($aplicadas !== []) open @endif>
    <summary aria-label="Filtros avançados{{ $aplicadas !== [] ? ': '.count($aplicadas).' condição(ões) aplicada(s)' : '' }}">
        Filtros avançados @if ($aplicadas !== [])<span class="contador">{{ count($aplicadas) }}</span>@endif
    </summary>
    <div class="avancados-corpo" role="group" aria-label="Condições dos filtros avançados">
        @if ($aplicadas !== [])
            <p class="aplicadas"><span class="suave">Aplicado:</span>
                @foreach ($aplicadas as $a)<span class="selo">{{ $catalogo->descrever($a) }}</span>@endforeach
            </p>
        @endif

        @forelse ($condicoes as $i => $cond)
            @php
                $campo = $catalogo->campo($cond['c']);
                $op = $cond['o'];
                $valida = $catalogo->condicao($cond) !== null;
                $n = $i + 1;
            @endphp
            <div class="condicao" wire:key="condicao-{{ $cond['k'] }}">
                @if ($i > 0)<span class="suave e">e</span>@endif
                <select aria-label="Campo da condição {{ $n }}" wire:model.live="condicoes.{{ $i }}.c">
                    @unless ($campo)<option value="">Escolha o campo…</option>@endunless
                    @foreach ($porEscopo as $escopo => $lista)
                        @if ($escopo !== '')<optgroup label="{{ $nomesEscopo[$escopo] ?? $escopo }}">@endif
                        @foreach ($lista as $c)<option value="{{ $c->chave }}">{{ $c->rotulo }}</option>@endforeach
                        @if ($escopo !== '')</optgroup>@endif
                    @endforeach
                </select>
                @if ($campo)
                    <select aria-label="Operador da condição {{ $n }}" wire:model.live="condicoes.{{ $i }}.o">
                        @foreach ($campo->operadores() as $o)<option value="{{ $o }}">{{ FiltrosAvancados::ROTULOS_OPERADOR[$o] }}</option>@endforeach
                    </select>

                    @php
                        $tipoInput = match ($campo->tipo) { CampoFiltro::DATA => 'date', CampoFiltro::MES => 'month', CampoFiltro::NUMERO => 'number', default => 'text' };
                    @endphp
                    @if ($campo->tipo === CampoFiltro::SIM_NAO)
                        <select aria-label="Valor da condição {{ $n }}" wire:model="condicoes.{{ $i }}.v.0">
                            <option value="">Escolha…</option><option value="sim">Sim</option><option value="nao">Não</option>
                        </select>
                    @elseif ($campo->tipo === CampoFiltro::LISTA && $op === FiltrosAvancados::IGUAL)
                        <select aria-label="Valor da condição {{ $n }}" wire:model="condicoes.{{ $i }}.v.0">
                            <option value="">Escolha…</option>
                            @foreach ($campo->opcoesComNulo() as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
                        </select>
                    @elseif ($campo->tipo === CampoFiltro::LISTA)
                        <div class="caixas" role="group" aria-label="Valores da condição {{ $n }} (marque um ou mais)">
                            @foreach ($campo->opcoesComNulo() as $v => $r)
                                <label class="opcao"><input type="checkbox" value="{{ $v }}" wire:model="condicoes.{{ $i }}.v"> {{ $r }}</label>
                            @endforeach
                        </div>
                    @elseif ($op === FiltrosAvancados::ENTRE)
                        <input type="{{ $tipoInput }}" @if ($tipoInput === 'number') step="any" @endif aria-label="De (condição {{ $n }}; vazio = sem limite)" placeholder="de" wire:model="condicoes.{{ $i }}.v.0">
                        <span class="suave">e</span>
                        <input type="{{ $tipoInput }}" @if ($tipoInput === 'number') step="any" @endif aria-label="Até (condição {{ $n }}; vazio = sem limite)" placeholder="até" wire:model="condicoes.{{ $i }}.v.1">
                    @elseif ($op === FiltrosAvancados::IGUAL)
                        <input type="{{ $tipoInput }}" @if ($tipoInput === 'number') step="any" @endif aria-label="Valor da condição {{ $n }}" wire:model="condicoes.{{ $i }}.v.0">
                    @else
                        <input type="text" class="lista" aria-label="Valores da condição {{ $n }}, separados por vírgula ou ponto e vírgula"
                            placeholder="{{ match ($campo->tipo) { CampoFiltro::DATA => 'dd/mm/aaaa; dd/mm/aaaa', CampoFiltro::MES => 'mm/aaaa; mm/aaaa', default => 'valores separados por vírgula ou ;' } }}"
                            wire:model="condicoes.{{ $i }}.v.0">
                    @endif
                @endif
                <button type="button" class="secundario pequeno-btn" wire:click="removerCondicao({{ $cond['k'] }})" aria-label="Remover a condição {{ $n }}">✕</button>
                @unless ($valida)<small class="suave">incompleta — não aplicada</small>@endunless
            </div>
        @empty
            <p class="suave">Nenhuma condição. Use “Adicionar condição” para filtrar por qualquer campo.</p>
        @endforelse

        <div class="acoes">
            <button type="button" class="secundario pequeno-btn" wire:click="adicionarCondicao" @disabled(count($condicoes) >= $limite)>+ Adicionar condição</button>
            <button type="button" class="pequeno-btn" wire:click="aplicarFiltros">Aplicar</button>
            <button type="button" class="secundario pequeno-btn" wire:click="limparFiltrosAvancados">Limpar</button>
        </div>
        <small class="suave">Todas as condições precisam ser atendidas (E) e se somam aos filtros acima. “Exceto” também aceita lista e mostra os vazios;
            “entre” inclui as pontas e um lado vazio fica sem limite. Texto sem diferença de maiúsculas e acentos. Até {{ $limite }} condições.</small>
    </div>
</details>
