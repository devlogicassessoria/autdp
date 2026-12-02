{{--
    Botão de ordenar por uma coluna: maior→menor, menor→maior, ordem padrão (fica na URL).
    O aria-label diz o estado atual e o próximo (vale também quando vários botões dividem um cabeçalho, como nas Rotinas).
    Parâmetros: $ordenacao (App\Support\Ordenacao), $ordem (valor atual), $coluna, $rotulo, $descricao (opcional, para o leitor de tela).
--}}
@php
    $estado = $ordenacao->ariaSort($ordem, $coluna);
    $seta = ['descending' => '▼', 'ascending' => '▲'][$estado] ?? '';
    $atual = ['none' => '', 'descending' => 'ordenado de maior para menor; ', 'ascending' => 'ordenado de menor para maior; '][$estado];
    $proximo = ['none' => 'maior para menor', 'descending' => 'menor para maior', 'ascending' => 'ordem padrão'][$estado];
@endphp
<button type="button" class="ordenar {{ $estado !== 'none' ? 'ativo' : '' }}" wire:click="ordenarPor(@js($coluna))"
    aria-label="{{ $descricao ?? $rotulo }}: {{ $atual }}clique para ordenar {{ $proximo === 'ordem padrão' ? 'na ordem padrão' : 'de '.$proximo }}">{{ $rotulo }}<span class="seta" aria-hidden="true">{{ $seta }}</span></button>
