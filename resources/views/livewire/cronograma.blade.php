@php
    use Illuminate\Support\Carbon;
    $rotinas = fn ($p) => route('rotinas', ['competencia' => $competencia->id, 'servico' => $p->servico_codigo]
        + ($p->tipo_folha ? ['tipoFolha' => $p->tipo_folha] : []) + $filtroRotinas);
    $estadoTexto = ['ok' => 'tudo concluído', 'atraso' => 'vencido com pendências', 'aberto' => 'em aberto'];
@endphp
<div>
    <div class="cabecalho">
        <h1>Cronograma de prazos</h1>
        <x-ajuda titulo="Cronograma de prazos">
            <p>Cada prazo mostra as atividades <strong>concluídas / previstas</strong>:
                <span class="ev ev-ok">verde</span> tudo concluído · <span class="ev">azul</span> em aberto · <span class="ev ev-atraso">vermelho</span> vencido com pendências.
                Dias em cinza não são úteis.</p>
            <p>Fechamento da folha por tipo: <strong>doméstica</strong> no 2º dia útil · <strong>com variáveis</strong> no 3º dia útil ·
                <strong>fixa</strong> e <strong>pró-labore</strong> no dia 30. Prazo em dia não útil passa para o próximo dia útil.</p>
        </x-ajuda>
        <select aria-label="Competência" autocomplete="off" onchange="window.location = this.value">
            @foreach ($competencias as $c)
                <option value="{{ route('cronograma', $c->id) }}" @selected($c->id === $competencia->id)>
                    Competência {{ $c->referencia->format('m/Y') }}{{ $c->status === 'fechada' ? ' (fechada)' : '' }}
                </option>
            @endforeach
        </select>
        <select aria-label="Responsável" wire:model.live="responsavel">
            <option value="">Toda a equipe</option>
            <option value="eu">Minhas atividades</option>
            <option value="nenhum">Sem responsável</option>
            @foreach ($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
        </select>
        <div class="direita">
            <form method="POST" action="{{ route('competencias.excel', $competencia->id) }}" class="inline">@csrf<button type="submit" class="secundario">Exportar Excel</button></form>
        </div>
    </div>

    <div class="meses">
        @foreach ($meses as $mes)
            <section class="cartao" style="margin-bottom:0">
            <h2 class="mes">{{ $mes['rotulo'] }}</h2>
            <div class="rolagem">
                <table class="calendario">
                    <thead><tr>@foreach (['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'] as $d)<th>{{ $d }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($mes['semanas'] as $semana)
                            <tr>
                                @foreach ($semana as $dia)
                                    @if ($dia === null)
                                        <td class="vazio"></td>
                                    @else
                                        <td class="{{ $dia['util'] ? '' : 'nao-util' }} {{ $dia['hoje'] ? 'hoje' : '' }}">
                                            <b>{{ $dia['dia'] }}</b>
                                            @if ($dia['feriado'])<small class="suave">{{ $dia['feriado'] }}</small>@endif
                                            @foreach ($dia['prazos'] as $p)
                                                <a class="ev ev-{{ $p->estado }}" href="{{ $rotinas($p) }}"
                                                    title="{{ $p->nome }}: {{ $p->concluidas }} de {{ $p->previstas }} concluídas{{ $p->suspensas ? " ({$p->suspensas} suspensa(s) à parte)" : '' }} — {{ $estadoTexto[$p->estado] }}">
                                                    {{ $p->nome_curto }}: {{ $p->concluidas }}/{{ $p->previstas }}@if ($p->suspensas) <small>+{{ $p->suspensas }} susp.</small>@endif
                                                </a>
                                            @endforeach
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            </section>
        @endforeach
    </div>

    <section class="cartao tabela" style="margin-top:16px">
        <div class="cartao-topo"><h2>Prazos da competência</h2></div>
        @if ($prazos === [])
            <div class="vazio">Nenhuma atividade com prazo.</div>
        @else
            <div class="rolagem">
            <table>
                <thead><tr><th>Prazo</th><th>Obrigação</th><th class="num">Previstas</th><th class="num">Concluídas</th><th class="num">Em aberto</th><th class="num">Suspensas</th><th>Situação</th></tr></thead>
                <tbody>
                    @foreach ($prazos as $p)
                        <tr wire:key="prazo-{{ $p->prazo }}-{{ $p->servico_codigo }}-{{ $p->tipo_folha }}">
                            <td>{{ Carbon::parse($p->prazo)->format('d/m/Y') }} <small class="suave">{{ Carbon::parse($p->prazo)->locale('pt_BR')->isoFormat('ddd') }}</small></td>
                            <td><a href="{{ $rotinas($p) }}">{{ $p->nome }}</a></td>
                            <td class="num">{{ $p->previstas }}</td>
                            <td class="num">{{ $p->concluidas }}</td>
                            <td class="num {{ $p->estado === 'atraso' ? 'atraso' : '' }}">{{ $p->abertas }}</td>
                            <td class="num">{{ $p->suspensas }}</td>
                            <td><span class="ev ev-{{ $p->estado }}">{{ $estadoTexto[$p->estado] }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </section>
</div>
