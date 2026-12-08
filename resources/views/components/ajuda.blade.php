{{-- Ajuda da tela: botão "?" que abre uma janela com as instruções (as telas não têm legendas fixas; o texto completo
     fica em docs/manual-usuario.md). Uso: <x-ajuda titulo="Rotinas">…</x-ajuda>.
     <details> nativo: funciona sem JavaScript; com Alpine, fecha também com Esc e com clique fora. --}}
@props(['titulo' => 'Ajuda'])
<details class="ajuda" wire:ignore x-data @keydown.escape.window="$el.open = false" @click.outside="$el.open = false">
    <summary class="ajuda-botao" aria-label="Ajuda: {{ $titulo }}" title="Ajuda">?</summary>
    <div class="ajuda-janela" role="dialog" aria-label="{{ $titulo }}">
        <div class="ajuda-topo"><strong>{{ $titulo }}</strong>
            <button type="button" class="fechar" onclick="this.closest('details').open = false" aria-label="Fechar ajuda">✕</button></div>
        <div class="ajuda-texto">{{ $slot }}</div>
    </div>
</details>
