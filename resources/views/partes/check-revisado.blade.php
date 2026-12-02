{{-- Check "Revisado" da revisão interna (02/12/2026), no painel das Rotinas e das Solicitações.
     Parâmetros: $item (registro ou solicitação, com revisado_em e revisadoPor), $travado (somente leitura),
     $rodada (contador #[Locked] incrementado a cada clique), $dica (opcional, mostrada enquanto não revisado).
     wire:key com o estado e a rodada: a cada clique a caixa é trocada pela do servidor, inclusive quando recusado. --}}
@php $marcado = $item->revisado_em !== null; @endphp
<h2>Revisão interna <small class="gravando-aviso" wire:loading wire:target="marcarRevisado">gravando…</small></h2>
<div class="revisado" wire:key="revisado-{{ $item->id }}-{{ $marcado ? 1 : 0 }}-{{ $rodada }}" wire:loading.class="gravando" wire:target="marcarRevisado">
    <label class="opcao">
        <input type="checkbox" @checked($marcado) @disabled($travado)
            wire:change="marcarRevisado($event.target.checked)"
            wire:loading.attr="disabled" wire:target="marcarRevisado">
        Revisado
    </label>
    @if ($marcado)
        <small class="suave">Revisado por {{ $item->revisadoPor?->nome ?? '—' }} em {{ $item->revisado_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</small>
    @elseif (! empty($dica))
        <small class="suave">{{ $dica }}</small>
    @else
        <small class="suave">Marque depois de revisar. Para concluir a partir da revisão, “Revisado” precisa estar marcado.</small>
    @endif
</div>
