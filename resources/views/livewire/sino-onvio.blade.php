<div wire:poll.60s>
    <details class="menu sino" wire:ignore.self>
        <summary aria-label="Avisos do Onvio não conferidos: {{ $total }}" title="Avisos do Onvio não conferidos">
            <span class="icone" aria-hidden="true">🔔</span>@if ($total > 0)<span class="contador">{{ $total }}</span>@endif
        </summary>
        <div class="menu-lista">
            <div class="titulo">Avisos do Onvio não conferidos</div>
            @forelse ($ultimos as $a)
                <a href="{{ route('onvio', ['onvio' => $a->onvio_id]) }}">
                    <span>{{ $a->tipo }} — {{ $a->cliente_onvio ?? 'cliente ?' }}</span>
                    <small class="suave">{{ $a->status }} · {{ \Illuminate\Support\Carbon::parse($a->ultimo_evento_em)->timezone(config('app.timezone'))->format('d/m H:i') }}</small>
                </a>
            @empty
                <p class="suave" style="padding:8px;margin:0">Nada a conferir.</p>
            @endforelse
            <a href="{{ route('onvio', ['situacao' => 'nao_conferidas']) }}"><strong>Ver todos</strong></a>
        </div>
    </details>
</div>
