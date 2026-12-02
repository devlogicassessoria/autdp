<div wire:poll.{{ \App\Livewire\SinoOnvio::INTERVALO_POLL }}s.keep-alive>
    <details class="menu sino" wire:ignore.self>
        <summary wire:click="marcarVisto" aria-label="Avisos novos do Onvio: {{ $naoVistos }}" title="Avisos do Onvio">
            <span class="icone" aria-hidden="true">🔔</span>@if ($naoVistos > 0)<span class="contador">{{ $naoVistos }}</span>@endif
        </summary>
        <div class="menu-lista">
            <div class="titulo">Avisos do Onvio não conferidos ({{ $naoConferidos }})</div>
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

    @if ($alerta)
        {{-- Pop-up de alerta: fica aberto até a pessoa fechar ou ir ao Onvio. Nunca move o foco (um Enter sem querer
             não leva ao Onvio); o role="alert" faz o leitor de tela anunciar. A chave muda com aviso mais novo, o que
             recria o elemento (anuncia de novo e avisa o navegador). Esc só com o foco dentro do pop-up.
             Sem o título do aviso (pode ter nome de empregado): só tipo, cliente, evento e horário. --}}
        <div class="alerta-onvio" data-alerta-onvio role="region" aria-labelledby="alerta-onvio-titulo"
            wire:key="alerta-onvio-{{ $alerta['chave'] }}"
            x-data="{
                podeAtivar: ('Notification' in window) && Notification.permission === 'default',
                fechar() {
                    let dentro = $el.contains(document.activeElement);
                    this.$wire.fecharAlerta();
                    if (dentro) document.querySelector('.sino > summary')?.focus();
                },
                ativar() { Notification.requestPermission().then(() => this.podeAtivar = Notification.permission === 'default') },
            }"
            x-init="
                if (document.hidden && ('Notification' in window) && Notification.permission === 'granted') {
                    let n = new Notification('Logic DP — Onvio', { body: $el.dataset.resumo, tag: 'logic-dp-onvio' });
                    n.onclick = () => { window.focus(); n.close() };
                }
            "
            @keydown.escape.stop="fechar()"
            data-resumo="{{ $alerta['total'] === 1 ? '1 aviso novo' : $alerta['total'].' avisos novos' }} do Onvio: {{ $alerta['itens']->pluck('tipo')->unique()->join(', ') }}">
            <div role="alert">
            <div class="alerta-onvio-topo">
                <strong id="alerta-onvio-titulo"><span aria-hidden="true">🔔</span>
                    {{ $alerta['total'] === 1 ? '1 aviso novo do Onvio' : $alerta['total'].' avisos novos do Onvio' }}</strong>
            </div>
            <ul id="alerta-onvio-lista">
                @foreach ($alerta['itens'] as $a)
                    <li>
                        <a href="{{ route('onvio', ['onvio' => $a->onvio_id]) }}">{{ $a->tipo }} — {{ $a->cliente_onvio ?? 'cliente ?' }}</a>
                        <small class="suave">
                            <span class="evento">{{ \App\Domain\Onvio\NotificacoesOnvio::rotuloEvento($a->ultimo_evento) }}</span>
                            · {{ \Illuminate\Support\Carbon::parse($a->ultimo_evento_em)->timezone(config('app.timezone'))->format('d/m H:i') }}
                        </small>
                    </li>
                @endforeach
                @if ($alerta['total'] > count($alerta['itens']))
                    <li class="suave">e mais {{ $alerta['total'] - count($alerta['itens']) }}…</li>
                @endif
            </ul>
            </div>
            <button type="button" class="fechar" aria-label="Fechar alerta" @click="fechar()">×</button>
            <div class="alerta-onvio-acoes">
                <a class="botao" href="{{ $alerta['link'] }}">Ver no Onvio</a>
                <button type="button" class="secundario" @click="fechar()">Fechar</button>
                <button type="button" class="link" x-show="podeAtivar" x-cloak @click="ativar()">Ativar alerta do navegador</button>
            </div>
        </div>
    @endif
</div>
