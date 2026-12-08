@php
    use App\Domain\Solicitacoes\Catalogo;
    use App\Domain\Prazos\Situacao;
    use Illuminate\Support\Carbon;
    $quando = fn ($d) => $d ? Carbon::parse($d)->timezone(config('app.timezone'))->format('d/m/Y H:i') : '—';
@endphp
{{-- Atualiza sozinha (avisos novos do n8n chegam a cada minuto); pausa enquanto se escolhe o cliente de um aviso. --}}
<div @if (! $confirmando) wire:poll.{{ \App\Livewire\PendenciasOnvio::INTERVALO_POLL }}s @endif>
    <div class="cabecalho">
        <h1>Pendências do Onvio</h1>
        <x-ajuda titulo="Pendências do Onvio">
            <ul>
                <li>Avisos lidos pelo n8n na caixa do agente.</li>
                <li>O aviso de trâmite não diz se foi o cliente ou o analista: “Nova movimentação” precisa ser conferida.</li>
                <li>Em destaque: passou do 1º dia útil após o último evento sem conclusão.</li>
                <li>A lista se atualiza sozinha a cada {{ \App\Livewire\PendenciasOnvio::INTERVALO_POLL }} segundos.</li>
            </ul>
        </x-ajuda>
    </div>

    @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
    @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif

    <div class="totais">
        @foreach (['abertas' => 'Não concluídas no Onvio', 'nao_conferidas' => 'Não conferidas', 'a_confirmar' => 'Cliente a confirmar'] as $s => $rotulo)
            <button type="button" class="total {{ ['abertas' => 's-abertas', 'nao_conferidas' => 's-em_atraso', 'a_confirmar' => 's-aguardando_documentacao'][$s] }} {{ $situacao === $s ? 'ativo' : '' }}" wire:click="$set('situacao', '{{ $s }}')"><b>{{ $totais[$s] }}</b>{{ $rotulo }}</button>
        @endforeach
    </div>

    <div class="filtros">
        <input type="search" placeholder="Cliente, título ou ID do Onvio" aria-label="Buscar" wire:model.live.debounce.400ms="busca">
        <select aria-label="Situação" wire:model.live="situacao">
            <option value="abertas">Não concluídas no Onvio</option>
            <option value="nao_conferidas">Não conferidas</option>
            <option value="a_confirmar">Cliente a confirmar</option>
            <option value="todas">Todas</option>
        </select>
        <select aria-label="Responsável" wire:model.live="responsavel">
            <option value="">Todos os responsáveis</option>
            <option value="eu">Meus clientes</option>
            <option value="nenhum">Sem responsável / cliente a confirmar</option>
            @foreach ($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
        </select>
    </div>
    @include('partes.filtros-avancados')

    <section class="cartao tabela">
        <div class="contagem"><span>{{ $total }} aviso(s){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</span></div>
        @if ($avisos->isEmpty())
            <div class="vazio">Nenhum aviso com esses filtros.</div>
        @else
            <div class="rolagem">
                <table>
                    <thead><tr>
                        @include('partes.th-ordenavel', ['coluna' => 'ultimo_evento_em', 'rotulo' => 'Último evento'])
                        @include('partes.th-ordenavel', ['coluna' => 'tipo', 'rotulo' => 'Tipo'])
                        @include('partes.th-ordenavel', ['coluna' => 'cliente', 'rotulo' => 'Cliente'])
                        @include('partes.th-ordenavel', ['coluna' => 'responsavel', 'rotulo' => 'Responsável'])
                        @include('partes.th-ordenavel', ['coluna' => 'status', 'rotulo' => 'Status no Onvio'])
                        @include('partes.th-ordenavel', ['coluna' => 'no_dp', 'rotulo' => 'No DP'])
                        <th></th></tr></thead>
                    <tbody>
                        @foreach ($avisos as $a)
                            <tr wire:key="aviso-{{ $a->onvio_id }}" class="{{ $a->atrasado ? 'linha-atraso' : '' }}">
                                <td>
                                    {{ $quando($a->ultimo_evento_em) }}
                                    <small class="{{ $a->atrasado ? 'atraso' : 'suave' }}">parado há {{ $a->parado_dias }} dia(s){{ $a->atrasado ? ' — passou do 1º dia útil' : '' }}</small>
                                    @if ($a->aberta_em)<small class="suave">aberta {{ $quando($a->aberta_em) }}</small>@endif
                                </td>
                                <td><strong>{{ $a->tipo }}</strong>@if ($a->subtipo)<small class="suave">{{ $a->subtipo }}</small>@endif
                                    @if ($a->titulo)<small>{{ \Illuminate\Support\Str::limit($a->titulo, 80) }}</small>@endif</td>
                                <td>
                                    @if ($a->cliente_ok && $a->empresa_id)
                                        {{ $a->empresa_codigo }} — {{ $a->razao_social }}
                                    @else
                                        <span class="selo s-aguardando_documentacao">Cliente a confirmar</span>
                                        <small>{{ $a->cliente_onvio ?? '—' }}</small>
                                        @if ($a->candidatos->isNotEmpty())<small class="suave">Candidatos: {{ $a->candidatos->pluck('codigo')->implode(', ') }}</small>@endif
                                    @endif
                                </td>
                                <td>{{ $a->responsavel_nome ?? '—' }}</td>
                                <td>
                                    <span class="selo {{ $a->status === 'Concluída' ? 's-concluida' : ($a->status === 'Nova movimentação' ? 's-em_atraso' : 's-pendente') }}">{{ $a->status }}</span>
                                    <small class="suave">{{ $a->lida ? 'conferido' : 'não conferido' }}</small>
                                </td>
                                <td>
                                    @if ($a->solicitacao_id)
                                        <a href="{{ route('solicitacoes', ['solicitacao' => $a->solicitacao_id]) }}">Solicitação #{{ $a->solicitacao_id }}</a>
                                        <small class="suave">{{ Situacao::rotulo($a->solicitacao_status) }}</small>
                                    @else
                                        <small class="suave">—</small>
                                    @endif
                                </td>
                                <td class="acoes-linha"><div class="grupo">
                                    <a class="botao secundario pequeno-btn" href="{{ $a->link }}" target="_blank" rel="noopener noreferrer">Abrir no Onvio ↗</a>
                                    @if ($podeEditar)
                                        @unless ($a->lida)
                                            <button type="button" class="secundario pequeno-btn" wire:click="conferir('{{ $a->onvio_id }}')" wire:loading.attr="disabled" wire:target="conferir('{{ $a->onvio_id }}')">Conferido</button>
                                        @endunless
                                        @unless ($a->cliente_ok)
                                            <button type="button" class="secundario pequeno-btn" wire:click="prepararConfirmacao('{{ $a->onvio_id }}')">Confirmar cliente</button>
                                        @endunless
                                        @if (! $a->solicitacao_id)
                                            <a class="botao pequeno-btn" href="{{ route('solicitacoes', ['onvio' => $a->onvio_id]) }}">Criar solicitação no DP</a>
                                        @endif
                                    @endif
                                </div></td>
                            </tr>
                            @if ($confirmando === $a->onvio_id)
                                <tr wire:key="confirmar-{{ $a->onvio_id }}">
                                    <td colspan="7">
                                        <div class="bloco" style="background:var(--fundo);border-radius:8px;padding:12px">
                                            <label for="empresa-{{ $a->onvio_id }}">Empresa da carteira para "{{ $a->cliente_onvio }}"</label>
                                            <select id="empresa-{{ $a->onvio_id }}" wire:model="empresaEscolhida">
                                                <option value="">Selecione…</option>
                                                @if ($a->candidatos->isNotEmpty())
                                                    <optgroup label="Candidatos pelo nome">
                                                        @foreach ($a->candidatos as $c)<option value="{{ $c->id }}">{{ $c->razao_social }} ({{ $c->codigo }})</option>@endforeach
                                                    </optgroup>
                                                @endif
                                                <optgroup label="Toda a carteira">
                                                    @foreach ($empresas as $e)<option value="{{ $e->id }}">{{ $e->razao_social }} ({{ $e->codigo }})</option>@endforeach
                                                </optgroup>
                                            </select>
                                            <div class="acoes">
                                                <button type="button" wire:click="confirmarCliente" wire:loading.attr="disabled" wire:target="confirmarCliente">Confirmar</button>
                                                <button type="button" class="secundario" wire:click="cancelar">Cancelar</button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($paginas > 1)
                <div class="contagem" style="border-top:1px solid var(--linha);border-bottom:0">
                    <span>Página {{ $paginaAtual }} de {{ $paginas }}</span>
                    <span class="direita">
                        <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual - 1 }})" @disabled($paginaAtual <= 1)>‹ Anterior</button>
                        <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual + 1 }})" @disabled($paginaAtual >= $paginas)>Próxima ›</button>
                    </span>
                </div>
            @endif
        @endif
    </section>
</div>
