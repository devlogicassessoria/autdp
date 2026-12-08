<div>
    <div class="cabecalho">
        <h1>Competências</h1>
        <x-ajuda titulo="Competências">
            <ul>
                <li>Abrir uma competência gera as atividades de todas as empresas ativas (aplicável → pendente com prazo; senão, não aplicável).</li>
                <li>A do mês seguinte pode ser aberta a partir do início da última semana do mês (últimos 7 dias).</li>
                <li>A abertura fica bloqueada enquanto houver empresa sem tipo de folha: sem o tipo, todos os serviços dela ficariam “não aplicável”.</li>
                <li>Fechada, a competência fica somente leitura e uma planilha Excel é salva como cópia de segurança. Só a gerência reabre, com justificativa (fica no histórico).</li>
            </ul>
        </x-ajuda>
        @if ($podeAbrir && $acao === null && $proxima->lessThanOrEqualTo($limite))
            <div class="direita">
                <button type="button" wire:click="prepararAbertura">Abrir competência {{ $proxima->format('m/Y') }}</button>
            </div>
        @endif
    </div>

    @if ($mensagem)
        <div class="aviso ok" role="status">{{ $mensagem }}</div>
    @endif
    @if ($erro)
        <div class="aviso erro" role="alert">{{ $erro }}</div>
    @endif

    @if ($podeAbrir && $acao === null && $proxima->greaterThan($limite))
        <div class="aviso info">A próxima competência ({{ $proxima->format('m/Y') }}) poderá ser aberta a partir de {{ \App\Domain\Competencias\PreviaAbertura::liberadaEm($proxima)->format('d/m/Y') }}.</div>
    @endif

    {{-- Abrir: prévia antes de confirmar --}}
    @if ($acao === 'abrir' && $previa)
        <section class="cartao">
            <h2>Abrir competência {{ $previa->referencia->format('m/Y') }}</h2>
            <div class="grade">
                <div><b>{{ $previa->empresas }}</b> empresas entram</div>
                <div><b>{{ $previa->registrosPrevistos }}</b> registros (empresa × serviço)</div>
                <div><b>{{ count($previa->entraram) }}</b> entraram{{ $previa->anterior ? ' desde '.$previa->anterior->format('m/Y') : '' }}</div>
                <div><b>{{ count($previa->sairam) }}</b> saíram</div>
                <div><b>{{ count($previa->revisar) }}</b> marcadas para revisar</div>
            </div>
            <p>Serviços da competência: {{ implode(' · ', $previa->servicos) }}</p>

            @if ($previa->bloqueada())
                <div class="aviso erro">
                    <strong>Abertura bloqueada:</strong> {{ count($previa->semTipoFolha) }} empresa(s) sem tipo de folha.
                    <ul class="lista">@foreach ($previa->semTipoFolha as $item)<li>{{ $item }}</li>@endforeach</ul>
                </div>
            @endif

            @foreach (['Entraram' => $previa->entraram, 'Saíram' => $previa->sairam, 'Marcadas para revisar' => $previa->revisar] as $titulo => $itens)
                @if ($itens)
                    <strong>{{ $titulo }}</strong>
                    <ul class="lista">@foreach ($itens as $item)<li>{{ $item }}</li>@endforeach</ul>
                @endif
            @endforeach

            <div class="acoes">
                <button type="button" wire:click="abrir" wire:loading.attr="disabled" @disabled($previa->bloqueada())>Confirmar abertura</button>
                <button type="button" class="secundario" wire:click="cancelar">Cancelar</button>
            </div>
        </section>
    @endif

    {{-- Fechar: aviso de atividades não concluídas --}}
    @if ($acao === 'fechar' && $selecionada)
        <section class="cartao">
            <h2>Fechar competência {{ $selecionada->rotulo() }}</h2>
            @if ($naoConcluidas > 0)
                <div class="aviso atencao">Há <strong>{{ $naoConcluidas }}</strong> atividade(s) não concluída(s).</div>
                <label><input type="checkbox" wire:model.live="confirmarNaoConcluidas"> Fechar mesmo assim</label>
            @endif
            <div class="acoes">
                <button type="button" class="perigo" wire:click="fechar" wire:loading.attr="disabled"
                    @disabled($naoConcluidas > 0 && ! $confirmarNaoConcluidas)>Fechar competência</button>
                <button type="button" class="secundario" wire:click="cancelar">Cancelar</button>
            </div>
        </section>
    @endif

    {{-- Reabrir: justificativa obrigatória --}}
    @if ($acao === 'reabrir' && $selecionada)
        <section class="cartao">
            <h2>Reabrir competência {{ $selecionada->rotulo() }}</h2>
            <label for="justificativa">Justificativa</label>
            <textarea id="justificativa" rows="3" wire:model="justificativa"></textarea>
            <div class="acoes">
                <button type="button" wire:click="reabrir" wire:loading.attr="disabled">Reabrir</button>
                <button type="button" class="secundario" wire:click="cancelar">Cancelar</button>
            </div>
            @if ($historico->isNotEmpty())
                <strong>Últimos eventos</strong>
                <ul class="lista">
                    @foreach ($historico as $h)
                        <li>{{ \Illuminate\Support\Carbon::parse($h->ocorrido_em)->format('d/m/Y H:i') }} — {{ $h->acao }}</li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    <section class="cartao tabela">
        @if ($competencias->isEmpty())
            <div class="vazio">Nenhuma competência aberta ainda.</div>
        @else
            <div class="rolagem">
            <table class="competencias">
                <thead>
                    <tr>
                        <th>Competência</th><th>Status</th><th class="num">Atividades</th><th class="num">Concluídas</th>
                        <th class="num">Em atraso</th><th>Aberta</th><th>Fechada</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($competencias as $c)
                        <tr wire:key="competencia-{{ $c->id }}">
                            <td><strong>{{ $c->rotulo() }}</strong></td>
                            <td><span class="selo {{ $c->status }}">{{ $c->status === 'aberta' ? 'Aberta' : 'Fechada' }}</span></td>
                            <td class="num">{{ $c->total }}</td>
                            <td class="num">{{ $c->concluidas }}</td>
                            <td class="num {{ $c->em_atraso ? 'atraso' : '' }}">{{ $c->em_atraso }}</td>
                            <td>{{ $c->aberta_em?->format('d/m/Y') }}<small class="suave">{{ $c->abertaPor?->nome }}</small></td>
                            <td>{{ $c->fechada_em?->format('d/m/Y') }}<small class="suave">{{ $c->fechadaPor?->nome }}</small></td>
                            <td class="acoes-linha"><div class="grupo">
                                <a class="botao secundario pequeno-btn" href="{{ route('painel', $c->id) }}">Painel</a>
                                <a class="botao secundario pequeno-btn" href="{{ route('rotinas', $c->id) }}">Rotinas</a>
                                <form method="POST" action="{{ route('competencias.excel', $c->id) }}" class="inline">@csrf<button type="submit" class="secundario pequeno-btn">Excel</button></form>
                                @can('fechar', $c)
                                    <button type="button" class="secundario pequeno-btn" wire:click="prepararFechamento({{ $c->id }})">Fechar</button>
                                @endcan
                                @can('reabrir', $c)
                                    <button type="button" class="secundario pequeno-btn" wire:click="prepararReabertura({{ $c->id }})">Reabrir</button>
                                @endcan
                            </div></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </section>
</div>
