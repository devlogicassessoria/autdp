@php
    use App\Domain\Solicitacoes\Catalogo;
    use App\Domain\Prazos\Situacao;
    use Illuminate\Support\Carbon;
    $quando = fn ($d) => $d ? Carbon::parse($d)->timezone(config('app.timezone'))->format('d/m/Y H:i') : '—';
@endphp
<div>
    <div class="cabecalho">
        <h1>Pendências do Onvio</h1>
    </div>
    <p class="suave">Avisos lidos pelo n8n na caixa do agente. O aviso de trâmite não diz se foi o cliente ou o analista:
        "Nova movimentação" precisa ser conferida. Em destaque: passou do 1º dia útil após o último evento sem conclusão.</p>

    @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
    @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif

    <div class="totais">
        @foreach (['abertas' => 'Não concluídas no Onvio', 'nao_conferidas' => 'Não conferidas', 'a_confirmar' => 'Cliente a confirmar'] as $s => $rotulo)
            <button type="button" class="total {{ $situacao === $s ? 'ativo' : '' }}" wire:click="$set('situacao', '{{ $s }}')"><b>{{ $totais[$s] }}</b>{{ $rotulo }}</button>
        @endforeach
    </div>

    <section class="cartao filtros">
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
    </section>

    <section class="cartao">
        <p class="suave">{{ $total }} aviso(s){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</p>
        @if ($avisos->isEmpty())
            <p>Nenhum aviso com esses filtros.</p>
        @else
            <div class="rolagem">
                <table>
                    <thead><tr><th>Último evento</th><th>Tipo</th><th>Cliente</th><th>Responsável</th><th>Status no Onvio</th><th>No DP</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($avisos as $a)
                            <tr wire:key="aviso-{{ $a->onvio_id }}" class="{{ $a->atrasado ? 'linha-atraso' : '' }}">
                                <td>
                                    {{ $quando($a->ultimo_evento_em) }}
                                    <br><small class="{{ $a->atrasado ? 'atraso' : 'suave' }}">parado há {{ $a->parado_dias }} dia(s){{ $a->atrasado ? ' — passou do 1º dia útil' : '' }}</small>
                                    @if ($a->aberta_em)<br><small class="suave">aberta {{ $quando($a->aberta_em) }}</small>@endif
                                </td>
                                <td><strong>{{ $a->tipo }}</strong>@if ($a->subtipo)<br><small class="suave">{{ $a->subtipo }}</small>@endif
                                    @if ($a->titulo)<br><small>{{ \Illuminate\Support\Str::limit($a->titulo, 80) }}</small>@endif</td>
                                <td>
                                    @if ($a->cliente_ok && $a->empresa_id)
                                        {{ $a->empresa_codigo }} — {{ $a->razao_social }}
                                    @else
                                        <span class="selo s-aguardando_documentacao">Cliente a confirmar</span><br>
                                        <small>{{ $a->cliente_onvio ?? '—' }}</small>
                                        @if ($a->candidatos->isNotEmpty())<br><small class="suave">Candidatos: {{ $a->candidatos->pluck('codigo')->implode(', ') }}</small>@endif
                                    @endif
                                </td>
                                <td>{{ $a->responsavel_nome ?? '—' }}</td>
                                <td>
                                    <span class="selo {{ $a->status === 'Concluída' ? 's-concluida' : ($a->status === 'Nova movimentação' ? 's-em_atraso' : 's-pendente') }}">{{ $a->status }}</span>
                                    <br><small class="suave">{{ $a->lida ? 'conferido' : 'não conferido' }}</small>
                                </td>
                                <td>
                                    @if ($a->solicitacao_id)
                                        <a href="{{ route('solicitacoes', ['solicitacao' => $a->solicitacao_id]) }}">Solicitação #{{ $a->solicitacao_id }}</a>
                                        <br><small class="suave">{{ Situacao::rotulo($a->solicitacao_status) }}</small>
                                    @else
                                        <small class="suave">—</small>
                                    @endif
                                </td>
                                <td class="acoes-linha">
                                    <a href="{{ $a->link }}" target="_blank" rel="noopener noreferrer">Abrir no Onvio</a>
                                    @if ($podeEditar)
                                        @unless ($a->lida)
                                            <button type="button" class="secundario" wire:click="conferir('{{ $a->onvio_id }}')">Conferido</button>
                                        @endunless
                                        @unless ($a->cliente_ok)
                                            <button type="button" class="secundario" wire:click="prepararConfirmacao('{{ $a->onvio_id }}')">Confirmar cliente</button>
                                        @endunless
                                        @if (! $a->solicitacao_id)
                                            <a class="botao secundario" href="{{ route('solicitacoes', ['onvio' => $a->onvio_id]) }}">Criar solicitação no DP</a>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                            @if ($confirmando === $a->onvio_id)
                                <tr wire:key="confirmar-{{ $a->onvio_id }}">
                                    <td colspan="7">
                                        <div class="bloco">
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
                                                <button type="button" wire:click="confirmarCliente">Confirmar</button>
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
                <div class="acoes">
                    <button type="button" class="secundario" wire:click="irParaPagina({{ $paginaAtual - 1 }})" @disabled($paginaAtual <= 1)>Anterior</button>
                    <button type="button" class="secundario" wire:click="irParaPagina({{ $paginaAtual + 1 }})" @disabled($paginaAtual >= $paginas)>Próxima</button>
                </div>
            @endif
        @endif
    </section>
</div>
