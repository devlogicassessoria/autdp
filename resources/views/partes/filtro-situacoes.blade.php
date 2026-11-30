{{--
    Filtro de situação com várias escolhas (OU entre elas). Cada caixa chama alternarSituacao() no servidor.
    Parâmetros: $opcoes (valor => rótulo), $escolhidas (lista), $nenhuma (texto quando nada está escolhido).
    wire:ignore.self: o Livewire não fecha o menu a cada clique; o conteúdo continua sendo atualizado.
    wire:key com o estado: a caixa é trocada pela do servidor (um total do topo também muda a seleção).
--}}
@php
    $resumo = match (count($escolhidas)) {
        0 => $nenhuma,
        1 => $opcoes[$escolhidas[0]] ?? $escolhidas[0],
        default => count($escolhidas).' situações',
    };
@endphp
<details class="multi" wire:ignore.self>
    <summary aria-label="Situação: {{ $resumo }}">Situação: <strong>{{ $resumo }}</strong></summary>
    <div class="multi-opcoes" role="group" aria-label="Situações (marque uma ou mais)">
        @foreach ($opcoes as $valor => $rotulo)
            @php $marcada = in_array($valor, $escolhidas, true); @endphp
            <label class="opcao" wire:key="situacao-{{ $valor }}-{{ $marcada ? 1 : 0 }}">
                <input type="checkbox" value="{{ $valor }}" @checked($marcada) wire:change="alternarSituacao('{{ $valor }}')">
                <span class="s-{{ $valor }} marcador"></span>{{ $rotulo }}
            </label>
        @endforeach
        <small class="suave">Mostra o que estiver em qualquer uma das marcadas.</small>
    </div>
</details>
