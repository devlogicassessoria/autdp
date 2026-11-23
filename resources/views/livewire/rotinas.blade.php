@php
    use App\Domain\Prazos\Situacao;
    use App\Domain\Rotinas\Indicadores;
    $curto = ['pendente' => 'Pendente', 'em_andamento' => 'Andamento', 'aguardando_documentacao' => 'Aguard. doc.',
        'concluida' => 'Concluída', 'suspensa' => 'Suspensa', 'nao_aplicavel' => '—', 'em_atraso' => 'Em atraso'];
@endphp
<div>
    <div class="cabecalho">
        <h1>Rotinas da competência</h1>
        <select aria-label="Competência" onchange="window.location = this.value">
            @foreach ($competencias as $c)
                <option value="{{ route('rotinas', $c->id) }}" @selected($c->id === $competencia->id)>
                    {{ $c->referencia->format('m/Y') }}{{ $c->status === 'fechada' ? ' (fechada)' : '' }}
                </option>
            @endforeach
        </select>
        <form method="POST" action="{{ route('competencias.excel', $competencia->id) }}" class="inline">@csrf<button type="submit" class="secundario">Exportar Excel</button></form>
    </div>

    @if (! $competencia->isAberta())
        <div class="aviso atencao">Competência {{ $competencia->rotulo() }} fechada: somente leitura. Só a gerência reabre.</div>
    @endif

    {{-- Totais da competência inteira; clicar filtra. --}}
    <div class="totais">
        @foreach (['em_atraso', 'pendente', 'em_andamento', 'aguardando_documentacao', Indicadores::AGUARDANDO_VALIDACAO, 'suspensa', 'concluida'] as $s)
            <button type="button" class="total s-{{ $s }} {{ $situacao === $s ? 'ativo' : '' }}"
                wire:click="$set('situacao', '{{ $situacao === $s ? '' : $s }}')">
                <b>{{ $totais[$s] ?? 0 }}</b>
                {{ $s === Indicadores::AGUARDANDO_VALIDACAO ? 'Aguardando validação' : Situacao::rotulo($s) }}
            </button>
        @endforeach
    </div>

    <section class="cartao filtros">
        <input type="search" placeholder="Código ou razão social" aria-label="Buscar empresa" wire:model.live.debounce.400ms="busca">
        <select aria-label="Serviço" wire:model.live="servico">
            <option value="">Todos os serviços</option>
            @foreach ($servicos as $s)<option value="{{ $s->codigo }}">{{ $s->nome_curto }}</option>@endforeach
        </select>
        <select aria-label="Situação" wire:model.live="situacao">
            <option value="">Todas as situações</option>
            @foreach (Situacao::ROTULOS as $valor => $rotulo)<option value="{{ $valor }}">{{ $rotulo }}</option>@endforeach
            <option value="{{ Indicadores::AGUARDANDO_VALIDACAO }}">Aguardando validação do cliente</option>
        </select>
        <select aria-label="Responsável" wire:model.live="responsavel">
            <option value="">Todos os responsáveis</option>
            <option value="eu">Minhas atividades</option>
            <option value="nenhum">Sem responsável</option>
            @foreach ($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
        </select>
        <select aria-label="Tipo de folha" wire:model.live="tipoFolha">
            <option value="">Todos os tipos</option>
            @foreach (\App\Models\Empresa::TIPOS_FOLHA as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach
        </select>
        <button type="button" class="secundario" wire:click="limparFiltros">Limpar</button>
    </section>

    <section class="cartao">
        <p class="suave">{{ $totalEmpresas }} empresa(s){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</p>
        @if ($empresas->isEmpty())
            <p>Nenhuma empresa com esses filtros.</p>
        @else
            <div class="rolagem">
                <table class="quadro">
                    <thead>
                        <tr>
                            <th>Empresa</th>
                            @foreach ($servicos as $s)<th title="{{ $s->nome }}">{{ $s->nome_curto }}</th>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($empresas as $e)
                            <tr wire:key="empresa-{{ $e->id }}">
                                <td class="empresa">
                                    <strong>{{ $e->codigo }}</strong> {{ $e->razao_social }}
                                    <span class="suave">{{ $celulas->first(fn ($c) => $c->empresa_id === $e->id)?->tipo_folha }}</span>
                                </td>
                                @foreach ($servicos as $s)
                                    @php $c = $celulas["{$e->id}|{$s->codigo}"] ?? null; @endphp
                                    <td>
                                        @if ($c)
                                            <button type="button" wire:click="abrir({{ $c->id }})"
                                                class="celula s-{{ $c->situacao }} {{ $c->destaque ? '' : 'apagada' }} {{ $registroId === $c->id ? 'selecionada' : '' }}"
                                                title="{{ $s->nome }} — {{ Situacao::rotulo($c->situacao) }}{{ $c->responsavel ? ' — '.$c->responsavel : '' }}">
                                                <span>{{ $curto[$c->situacao] ?? $c->situacao }}</span>
                                                @if ($c->status !== 'nao_aplicavel')
                                                    <small>
                                                        {{ $c->prazo ? \Illuminate\Support\Carbon::parse($c->prazo)->format('d/m') : '' }}
                                                        @if ($c->etapas_total > 0) · {{ $c->etapas_ok }}/{{ $c->etapas_total }}@endif
                                                        @if ($c->aguardando_validacao) · <abbr title="Aguardando validação do cliente">val.</abbr>@endif
                                                    </small>
                                                @endif
                                            </button>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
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

    {{-- Painel da atividade --}}
    @if ($painel)
        @php $r = $painel['registro']; $bloqueado = ! $painel['podeEditar']; @endphp
        <aside class="painel" aria-label="Atividade selecionada">
            <div class="painel-topo">
                <div>
                    <strong>{{ $r->servico->nome }}</strong><br>
                    <span class="suave">{{ $r->empresa->codigo }} — {{ $r->empresa->razao_social }} · {{ $r->tipo_folha }}</span>
                </div>
                <button type="button" class="link" wire:click="fecharPainel" aria-label="Fechar painel">✕</button>
            </div>

            <p>
                <span class="selo s-{{ $painel['situacao'] }}">{{ Situacao::rotulo($painel['situacao']) }}</span>
                @if ($r->prazo) Prazo <strong>{{ $r->prazo->format('d/m/Y') }}</strong>
                    @if ($r->prazo_base && ! $r->prazo_base->equalTo($r->prazo))<span class="suave">(base {{ $r->prazo_base->format('d/m') }})</span>@endif
                @endif
                @if ($r->data_inicio)<br><span class="suave">Início {{ $r->data_inicio->format('d/m/Y') }}</span>@endif
                @if ($r->data_conclusao)<br><span class="suave">Concluída em {{ $r->data_conclusao->format('d/m/Y') }}{{ $r->entrega_confirmada ? ' · entrega confirmada' : '' }}</span>@endif
            </p>

            @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
            @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
            @if ($bloqueado)
                <div class="aviso atencao">Somente leitura{{ $competencia->isAberta() ? '' : ' (competência fechada)' }}.</div>
            @endif

            @if ($painel['etapas']->isNotEmpty())
                <h2>Etapas</h2>
                <ul class="etapas">
                    @foreach ($painel['etapas'] as $etapa)
                        <li wire:key="etapa-{{ $etapa->etapa_id }}">
                            <label>
                                <input type="checkbox" @checked($etapa->concluida) @disabled($painel['etapasTravadas'])
                                    wire:click.prevent="marcarEtapa({{ $etapa->etapa_id }}, {{ $etapa->concluida ? 'false' : 'true' }})">
                                {{ $etapa->descricao }}@if ($etapa->indica_entrega) <span class="suave">(entrega)</span>@endif
                            </label>
                            @if ($etapa->concluida)
                                <small class="suave">{{ \Illuminate\Support\Carbon::parse($etapa->concluida_em)->format('d/m H:i') }} {{ $etapa->concluida_por }}</small>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            <form wire:submit="salvar">
                <fieldset @disabled($bloqueado)>
                    <label for="status">Status</label>
                    <select id="status" wire:model.live="status" @disabled($painel['statusTravado'])>
                        @foreach (Situacao::STATUS as $s)
                            <option value="{{ $s }}" @disabled($s === 'nao_aplicavel' && ! $painel['gerente'] && $statusOriginal !== 'nao_aplicavel')>{{ Situacao::rotulo($s) }}</option>
                        @endforeach
                    </select>
                    @if ($painel['statusTravado'])
                        <small class="suave">Só a gerência altera atividade {{ $statusOriginal === 'concluida' ? 'concluída' : 'não aplicável' }}.</small>
                    @endif

                    @if ($painel['pedeConclusao'])
                        <div class="bloco">
                            <label for="dataConclusao">Data de conclusão</label>
                            <input id="dataConclusao" type="date" wire:model="dataConclusao" max="{{ now()->toDateString() }}">
                            <label class="opcao"><input type="checkbox" wire:model="entregaConfirmada"> Confirmo que a entrega/transmissão foi feita</label>
                            @if ($painel['entregaPendente'])
                                @if ($painel['gerente'])
                                    <div class="aviso atencao">A etapa “{{ $painel['entregaPendente'] }}” não está marcada.</div>
                                    <label class="opcao"><input type="checkbox" wire:model="semEtapaEntrega"> Concluir mesmo sem essa etapa</label>
                                @else
                                    <div class="aviso atencao">Marque a etapa “{{ $painel['entregaPendente'] }}” antes de concluir. Só a gerência conclui sem ela.</div>
                                @endif
                            @endif
                        </div>
                    @endif

                    @if ($painel['pedeMotivo'])
                        <label for="motivo">Motivo (fica no histórico — sem nome de funcionário nem dado de saúde)</label>
                        <input id="motivo" type="text" wire:model="motivo" maxlength="2000">
                    @endif

                    <label for="pendencias">Pendências {{ $status === 'aguardando_documentacao' ? '(obrigatório: o que falta do cliente)' : '' }}</label>
                    <textarea id="pendencias" rows="2" wire:model="pendencias" maxlength="2000"></textarea>

                    <label for="observacoes">Observações</label>
                    <textarea id="observacoes" rows="2" wire:model="observacoes" maxlength="2000"></textarea>
                    <small class="suave">Não registre senhas, logins de portais nem dados de saúde.</small>

                    <label for="responsavelId">Responsável</label>
                    @if ($painel['gerente'])
                        <select id="responsavelId" wire:model="responsavelId">
                            <option value="">Sem responsável</option>
                            @foreach ($painel['opcoesResponsavel'] as $u)
                                <option value="{{ $u->id }}">{{ $u->nome }}{{ $u->ativo ? '' : ' (inativo)' }}</option>
                            @endforeach
                        </select>
                    @else
                        <p>{{ $r->responsavel?->nome ?? 'Sem responsável' }}</p>
                    @endif

                    @unless ($bloqueado)
                        <div class="acoes">
                            <button type="submit" wire:loading.attr="disabled">Salvar</button>
                            <button type="button" class="secundario" wire:click="fecharPainel">Fechar</button>
                        </div>
                    @endunless
                </fieldset>
            </form>

            @if ($painel['historico']->isNotEmpty())
                <h2>Histórico</h2>
                <ul class="historico">
                    @foreach ($painel['historico'] as $h)
                        <li><small class="suave">{{ $h->quando->timezone(config('app.timezone'))->format('d/m/Y H:i') }} · {{ $h->quem }}</small><br>{{ $h->texto }}</li>
                    @endforeach
                </ul>
            @endif
        </aside>
    @endif
</div>
