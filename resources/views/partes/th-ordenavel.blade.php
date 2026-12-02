{{--
    Cabeçalho de coluna ordenável (aria-sort + botão). Clicar alterna maior→menor, menor→maior e a ordem padrão.
    Parâmetros: $ordenacao (App\Support\Ordenacao), $ordem (valor atual), $coluna (chave), $rotulo, $classe (opcional).
--}}
<th class="{{ $classe ?? '' }}" aria-sort="{{ $ordenacao->ariaSort($ordem, $coluna) }}">
    @include('partes.botao-ordenar')
</th>
