<div wire:poll.60s class="sino">
    <details>
        <summary aria-label="Avisos do Onvio não conferidos: {{ $total }}">🔔 @if ($total > 0)<span class="contador">{{ $total }}</span>@endif</summary>
        <div class="sino-lista">
            <strong>Avisos do Onvio não conferidos</strong>
            @forelse ($ultimos as $a)
                <a href="{{ route('onvio', ['onvio' => $a->onvio_id]) }}">
                    <span>{{ $a->tipo }} — {{ $a->cliente_onvio ?? 'cliente ?' }}</span>
                    <small class="suave">{{ $a->status }} · {{ \Illuminate\Support\Carbon::parse($a->ultimo_evento_em)->timezone(config('app.timezone'))->format('d/m H:i') }}</small>
                </a>
            @empty
                <p class="suave">Nada a conferir.</p>
            @endforelse
            <a href="{{ route('onvio', ['situacao' => 'nao_conferidas']) }}"><strong>Ver todos</strong></a>
        </div>
    </details>
</div>
