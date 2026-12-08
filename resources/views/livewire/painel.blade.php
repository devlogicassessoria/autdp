@php
    use App\Domain\Painel\ResumoPainel;
    use App\Domain\Prazos\Situacao;
    use App\Domain\Rotinas\Indicadores;
    use Illuminate\Support\Carbon;
    $rotinas = fn (array $filtros = []) => route('rotinas', ['competencia' => $competencia->id] + $filtros + $filtroRotinas);
    $data = fn ($d) => $d ? Carbon::parse($d)->format('d/m/Y') : '—';
    $listas = [
        ['titulo' => 'Em atraso', 'lista' => $atrasos, 'vazio' => 'Nenhuma atividade em atraso.', 'tipo' => 'atraso'],
        ['titulo' => 'Vencem até '.$data($limiteVencimento), 'lista' => $vencimentos, 'vazio' => 'Nada vence nos próximos dias.', 'tipo' => 'vencimento'],
        ['titulo' => 'Aguardando documentação', 'lista' => $aguardando, 'vazio' => 'Nenhuma atividade aguardando documentação.', 'tipo' => 'documentacao'],
    ];
@endphp
<div>
    <div class="cabecalho">
        <h1>Painel</h1>
        <x-ajuda titulo="Painel">
            <ul>
                <li>Analista × obrigação: <strong>concluídas / aplicáveis</strong>; em vermelho, as em atraso.</li>
                <li>Listas de atenção (atrasos, vencimentos nos próximos 7 dias, aguardando documentação) cobrem todas as competências abertas.</li>
                <li>Competência fechada: números congelados no fechamento; atrasos calculados para hoje.</li>
                <li>“Fora da sua carteira”: a atividade aparece sem link.</li>
            </ul>
        </x-ajuda>
        <select aria-label="Competência" autocomplete="off" onchange="window.location = this.value">
            @foreach ($competencias as $c)
                <option value="{{ route('painel', $c->id) }}" @selected($c->id === $competencia->id)>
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

    @if (! $competencia->isAberta())
        <div class="aviso atencao">Competência {{ $competencia->rotulo() }} fechada.</div>
    @endif

    {{-- Totais da competência --}}
    <div class="totais">
        <a class="total s-concluida" href="{{ $rotinas() }}"><b>{{ $totais['percentual'] }}%</b>{{ $totais['concluidas'] }} de {{ $totais['aplicaveis'] }} concluídas</a>
        <a class="total s-em_atraso" href="{{ $rotinas(['situacao' => 'em_atraso']) }}"><b>{{ $totais['em_atraso'] }}</b>Em atraso</a>
        <div class="total s-em_andamento"><b>{{ $totais['vencendo'] }}</b>Vencem até {{ $data($limiteVencimento) }}</div>
        <div class="total s-aguardando_documentacao" title="Inclui as que já estão em atraso"><b>{{ $totais['aguardando_documentacao'] }}</b>Aguardando documentação</div>
        <a class="total s-aguardando_validacao" href="{{ $rotinas(['situacao' => Indicadores::AGUARDANDO_VALIDACAO]) }}"><b>{{ $totais[Indicadores::AGUARDANDO_VALIDACAO] }}</b>Aguardando validação</a>
    </div>

    {{-- Andamento por obrigação --}}
    <section class="cartao tabela">
        <div class="cartao-topo">
            <h2>Andamento por obrigação — {{ $competencia->rotulo() }}</h2>
            <div class="legenda direita">
                @foreach (ResumoPainel::ORDEM as $s)<span><i class="s-{{ $s }}"></i>{{ Situacao::rotulo($s) }}</span>@endforeach
            </div>
        </div>
        <div class="rolagem">
            <table>
                <thead>
                    <tr>
                        <th>Obrigação</th><th style="width:32%">Andamento</th><th class="num">Aplicáveis</th>
                        @foreach (ResumoPainel::ORDEM as $s)<th class="num">{{ Situacao::rotulo($s) }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($servicos as $s)
                        @php $a = $andamento[$s->codigo]; @endphp
                        <tr wire:key="andamento-{{ $s->codigo }}">
                            <td><a href="{{ $rotinas(['servico' => $s->codigo]) }}">{{ $s->nome }}</a></td>
                            <td>
                                <div style="display:flex;align-items:center;gap:10px">
                                    <div class="barra" style="flex:1" role="img" aria-label="{{ $a['percentual'] }}% concluído">
                                        @foreach (ResumoPainel::ORDEM as $sit)
                                            @if ($a['aplicaveis'] > 0 && $a['situacoes'][$sit] > 0)
                                                <span class="s-{{ $sit }}" style="width: {{ round($a['situacoes'][$sit] * 100 / $a['aplicaveis'], 2) }}%"
                                                    title="{{ Situacao::rotulo($sit) }}: {{ $a['situacoes'][$sit] }}"></span>
                                            @endif
                                        @endforeach
                                    </div>
                                    <small class="suave" style="min-width:86px">{{ $a['percentual'] }}% concluído</small>
                                </div>
                            </td>
                            <td class="num">{{ $a['aplicaveis'] }}</td>
                            @foreach (ResumoPainel::ORDEM as $sit)
                                <td class="num {{ $sit === 'em_atraso' && $a['situacoes'][$sit] ? 'atraso' : '' }}">{{ $a['situacoes'][$sit] ?: '·' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- Listas de atenção (todas as competências abertas), em abas --}}
    <section class="cartao tabela" x-data="{ guia: 'atraso' }">
        <div class="guias" role="tablist">
            @foreach ($listas as $bloco)
                <button type="button" role="tab" :class="guia === '{{ $bloco['tipo'] }}' && 'ativa'" x-on:click="guia = '{{ $bloco['tipo'] }}'"
                    class="{{ $bloco['tipo'] === 'atraso' ? 'ativa' : '' }}">
                    {{ $bloco['titulo'] }}
                    <span class="contador {{ $bloco['tipo'] === 'atraso' && $bloco['lista']['total'] ? 'vermelho' : '' }}">{{ $bloco['lista']['total'] }}</span>
                </button>
            @endforeach
        </div>
        @foreach ($listas as $bloco)
            <div wire:key="lista-{{ $bloco['tipo'] }}" x-show="guia === '{{ $bloco['tipo'] }}'" @if ($bloco['tipo'] !== 'atraso') style="display:none" @endif>
                @if ($bloco['lista']['itens']->isEmpty())
                    <div class="vazio">{{ $bloco['vazio'] }}</div>
                @else
                    <div class="rolagem">
                        <table>
                            <thead>
                                <tr>
                                    <th>Prazo</th><th>Comp.</th><th>Empresa</th><th>Obrigação</th><th>Responsável</th>
                                    <th>{{ $bloco['tipo'] === 'documentacao' ? 'Pendências' : 'Situação' }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($bloco['lista']['itens'] as $i)
                                    <tr wire:key="{{ $bloco['tipo'] }}-{{ $i->id }}">
                                        <td class="{{ $i->situacao === 'em_atraso' ? 'atraso' : '' }}" style="white-space:nowrap">
                                            {{ $data($i->prazo) }}
                                            @if ($bloco['tipo'] === 'atraso')<small>{{ -$i->dias }} dia(s)</small>
                                            @elseif ($bloco['tipo'] === 'vencimento')<small class="suave">{{ $i->dias === 0 ? 'hoje' : "em {$i->dias} dia(s)" }}</small>@endif
                                        </td>
                                        <td>{{ Carbon::parse($i->referencia)->format('m/Y') }}</td>
                                        <td>
                                            @if (isset($abriveis[$i->id]))
                                                <a class="nome-empresa" href="{{ route('rotinas', ['competencia' => $i->competencia_id, 'atividade' => $i->id]) }}" title="{{ $i->razao_social }}">{{ $i->codigo }} — {{ $i->razao_social }}</a>
                                            @else
                                                <span class="nome-empresa" title="{{ $i->razao_social }} — fora da sua carteira">{{ $i->codigo }} — {{ $i->razao_social }}</span>
                                                <small class="suave">fora da sua carteira</small>
                                            @endif
                                        </td>
                                        <td>{{ $i->nome_curto }}</td>
                                        <td>{{ $i->responsavel ?? 'Sem responsável' }}</td>
                                        <td>
                                            @if ($bloco['tipo'] === 'documentacao')
                                                {{ \Illuminate\Support\Str::limit($i->pendencias, 120) }}
                                            @else
                                                <span class="selo s-{{ $i->situacao }}">{{ Situacao::rotulo($i->situacao) }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="rodape-lista">
                        Competências abertas.
                        @if ($bloco['lista']['total'] > ResumoPainel::LIMITE_LISTA)
                            Mostrando {{ ResumoPainel::LIMITE_LISTA }} de {{ $bloco['lista']['total'] }}. Veja todos na tela de Rotinas de cada competência.
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </section>

    <div class="colunas">
        {{-- Analista × obrigação --}}
        <section class="cartao tabela">
            <div class="cartao-topo">
                <h2>Analista × obrigação</h2>
            </div>
            @if ($analistas === [])
                <div class="vazio">Nenhuma atividade aplicável.</div>
            @else
                <div class="rolagem">
                    <table>
                        <thead>
                            <tr>
                                <th>Responsável</th>
                                @foreach ($servicos as $s)<th class="num" title="{{ $s->nome }}">{{ $s->nome_curto }}</th>@endforeach
                                <th class="num">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($analistas as $linha)
                                @php $filtroResp = ['responsavel' => $linha['responsavel_id'] ?? 'nenhum']; @endphp
                                <tr wire:key="analista-{{ $linha['responsavel_id'] ?? 0 }}">
                                    <td><a href="{{ route('rotinas', ['competencia' => $competencia->id] + $filtroResp) }}">{{ $linha['nome'] }}</a></td>
                                    @foreach ($servicos as $s)
                                        @php $cel = $linha['servicos'][$s->codigo] ?? null; @endphp
                                        <td class="num" style="white-space:nowrap">
                                            @if ($cel && $cel['aplicaveis'] > 0)
                                                <a href="{{ route('rotinas', ['competencia' => $competencia->id, 'servico' => $s->codigo] + $filtroResp) }}">{{ $cel['concluidas'] }}/{{ $cel['aplicaveis'] }}</a>
                                                @if ($cel['em_atraso'])<span class="atraso" title="em atraso"> · {{ $cel['em_atraso'] }}</span>@endif
                                            @else
                                                <span class="suave">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="num" style="white-space:nowrap"><strong>{{ $linha['total']['concluidas'] }}/{{ $linha['total']['aplicaveis'] }}</strong>
                                        @if ($linha['total']['em_atraso'])<span class="atraso"> · {{ $linha['total']['em_atraso'] }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        {{-- Solicitações por demanda (não dependem de competência) --}}
        <section class="cartao tabela">
            <div class="cartao-topo">
                <h2>Solicitações por demanda <span class="suave">· em aberto</span></h2>
                <a class="direita pequeno" href="{{ route('solicitacoes', $filtroRotinas) }}">Ver todas</a>
            </div>
            <div class="rolagem">
                <table>
                    <thead><tr><th>Tipo</th><th class="num">Em aberto</th><th class="num">Em atraso</th><th class="num">Aguard. documentação</th></tr></thead>
                    <tbody>
                        @foreach ($solicitacoes as $tipo => $n)
                            <tr wire:key="sol-{{ $tipo }}">
                                <td><a href="{{ route('solicitacoes', ['tipo' => $tipo] + $filtroRotinas) }}">{{ \App\Domain\Solicitacoes\Catalogo::tipo($tipo) }}</a></td>
                                <td class="num">{{ $n['abertas'] }}</td>
                                <td class="num {{ $n['em_atraso'] ? 'atraso' : '' }}">
                                    @if ($n['em_atraso'])<a class="atraso" href="{{ route('solicitacoes', ['tipo' => $tipo, 'situacao' => 'em_atraso'] + $filtroRotinas) }}">{{ $n['em_atraso'] }}</a>@else 0 @endif
                                </td>
                                <td class="num">{{ $n['aguardando_documentacao'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>
