@php
    use App\Domain\Prazos\Situacao;
    use App\Domain\Solicitacoes\Catalogo;
    use Illuminate\Support\Carbon;
    $data = fn ($d) => $d ? Carbon::parse($d)->format('d/m/Y') : '—';
@endphp
<div>
    <div class="cabecalho">
        <h1>Solicitações por demanda</h1>
        @if ($podeCriar)
            <button type="button" wire:click="nova">+ Nova solicitação</button>
        @endif
    </div>

    <div class="totais">
        @foreach (['abertas' => 'Em aberto', 'em_atraso' => 'Em atraso', 'aguardando_documentacao' => 'Aguardando documentação', 'sem_prazo' => 'Sem prazo (documentação incompleta)'] as $s => $rotulo)
            <button type="button" class="total s-{{ $s }} {{ $situacao === $s ? 'ativo' : '' }}" wire:click="$set('situacao', '{{ $s }}')">
                <b>{{ $totais[$s] }}</b>{{ $rotulo }}
            </button>
        @endforeach
    </div>

    <section class="cartao filtros">
        <input type="search" placeholder="Empresa, código, funcionário ou título" aria-label="Buscar" wire:model.live.debounce.400ms="busca">
        <select aria-label="Tipo" wire:model.live="tipo">
            <option value="">Todos os tipos</option>
            @foreach (Catalogo::TIPOS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
        </select>
        <select aria-label="Situação" wire:model.live="situacao">
            <option value="abertas">Em aberto</option>
            <option value="todas">Todas</option>
            <option value="em_atraso">Em atraso</option>
            <option value="sem_prazo">Sem prazo (documentação incompleta)</option>
            @foreach (Catalogo::STATUS as $s)<option value="{{ $s }}">{{ Situacao::rotulo($s) }}</option>@endforeach
        </select>
        <select aria-label="Responsável" wire:model.live="responsavel">
            <option value="">Todos os responsáveis</option>
            <option value="eu">Minhas solicitações</option>
            <option value="nenhum">Sem responsável</option>
            @foreach ($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
        </select>
        <button type="button" class="secundario" wire:click="limparFiltros">Limpar</button>
    </section>

    <section class="cartao">
        <p class="suave">{{ $total }} solicitação(ões){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}.
            Prazo: 1º dia útil após o recebimento ou, se a documentação veio incompleta, após ela ficar completa.</p>
        @if ($lista->isEmpty())
            <p>Nenhuma solicitação com esses filtros.</p>
        @else
            <div class="rolagem">
                <table>
                    <thead>
                        <tr><th>Tipo</th><th>Empresa</th><th>Funcionário</th><th>Recebida</th><th>Documentação</th><th>Prazo</th><th>Responsável</th><th class="num">Etapas</th><th>Situação</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($lista as $s)
                            <tr wire:key="sol-{{ $s->id }}" class="clicavel {{ $solicitacaoId === $s->id ? 'selecionada' : '' }}" wire:click="abrir({{ $s->id }})">
                                <td><strong>{{ Catalogo::tipo($s->tipo) }}</strong></td>
                                <td>{{ $s->codigo }} — {{ $s->razao_social ?? 'Cliente a confirmar' }}</td>
                                <td>{{ $s->funcionario_nome }}@if ($s->titulo)<br><small class="suave">{{ \Illuminate\Support\Str::limit($s->titulo, 60) }}</small>@endif</td>
                                <td>{{ $data($s->recebida_em) }}<br><small class="suave">{{ Catalogo::CANAIS[$s->canal] ?? $s->canal }}</small></td>
                                <td>
                                    @if (! $s->documentacao_completa && ! $s->documentacao_completa_em)
                                        <span class="s-aguardando_documentacao selo">Incompleta</span>
                                    @elseif ($s->documentacao_completa_em)
                                        Completa em {{ Carbon::parse($s->documentacao_completa_em)->format('d/m') }}
                                    @else
                                        Completa
                                    @endif
                                </td>
                                <td class="{{ $s->situacao === 'em_atraso' ? 'atraso' : '' }}">{{ $data($s->prazo) }}</td>
                                <td>{{ $s->responsavel ?? 'Sem responsável' }}</td>
                                <td class="num">{{ $s->etapas_ok }}/{{ $s->etapas_total }}</td>
                                <td><span class="selo s-{{ $s->situacao }}">{{ Situacao::rotulo($s->situacao) }}</span></td>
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

    @if ($painel && $modo === 'nova')
        <aside class="painel" aria-label="Nova solicitação">
            <div class="painel-topo"><strong>Nova solicitação</strong>
                <button type="button" class="link" wire:click="fecharPainel" aria-label="Fechar painel">✕</button></div>
            @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
            @if ($onvioOrigem)<div class="aviso ok">A partir do aviso do Onvio — confira empresa, funcionário e data de recebimento.</div>@endif
            <form wire:submit="criar">
                <label for="n-tipo">Tipo</label>
                <select id="n-tipo" wire:model.live="form.tipo">
                    @foreach (Catalogo::TIPOS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
                </select>
                <label for="n-empresa">Empresa</label>
                <select id="n-empresa" wire:model.live="form.empresa_id">
                    <option value="">Selecione…</option>
                    @foreach ($painel['empresas'] as $e)<option value="{{ $e->id }}">{{ $e->razao_social }} ({{ $e->codigo }})</option>@endforeach
                </select>
                <label for="n-func">Funcionário</label>
                <input id="n-func" type="text" wire:model="form.funcionario_nome" maxlength="150">
                <label for="n-titulo">Título (opcional)</label>
                <input id="n-titulo" type="text" wire:model="form.titulo" maxlength="250">
                <label for="n-canal">Canal</label>
                <select id="n-canal" wire:model="form.canal">
                    @foreach (Catalogo::CANAIS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
                </select>
                <label for="n-rec">Recebida em</label>
                <input id="n-rec" type="date" wire:model.live="form.recebida_em" max="{{ now()->toDateString() }}">
                <label class="opcao"><input type="checkbox" wire:model.live="form.documentacao_completa"> Documentação completa no recebimento</label>
                @unless ($form['documentacao_completa'] ?? true)
                    <label for="n-pend">O que falta da documentação</label>
                    <textarea id="n-pend" rows="2" wire:model="form.documentacao_pendente" maxlength="2000"></textarea>
                @endunless
                <div class="aviso atencao">
                    @if ($painel['prazoPrevisto'])Prazo de entrega: <strong>{{ $data($painel['prazoPrevisto']) }}</strong>
                    @else O prazo começa a contar quando a documentação ficar completa.@endif
                </div>
                <label for="n-resp">Responsável</label>
                <select id="n-resp" wire:model="form.responsavel_id">
                    <option value="">Padrão do cadastro{{ $painel['padrao'] ? ' ('.$painel['padrao'].')' : '' }}</option>
                    @foreach ($painel['editores'] as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
                </select>
                <small class="suave">Depois de registrada, só a gerência troca o responsável.</small>
                <label for="n-obs">Observações</label>
                <textarea id="n-obs" rows="2" wire:model="form.observacoes" maxlength="2000"></textarea>
                <small class="suave">Não registre senhas, logins de portais nem dados de saúde (CID, atestado). Afastamento: só tipo e datas.</small>
                <div class="acoes">
                    <button type="submit" wire:loading.attr="disabled">Registrar</button>
                    <button type="button" class="secundario" wire:click="fecharPainel">Cancelar</button>
                </div>
            </form>
        </aside>
    @endif

    @if ($painel && $modo === 'editar')
        @php $s = $painel['solicitacao']; $bloqueado = ! $painel['podeEditar']; @endphp
        <aside class="painel" aria-label="Solicitação selecionada">
            <div class="painel-topo">
                <div><strong>{{ Catalogo::tipo($s->tipo) }} — {{ $s->funcionario_nome }}</strong><br>
                    <span class="suave">{{ $s->empresa?->codigo }} — {{ $s->empresa?->razao_social ?? 'Cliente a confirmar' }}</span></div>
                <button type="button" class="link" wire:click="fecharPainel" aria-label="Fechar painel">✕</button>
            </div>
            <p>
                <span class="selo s-{{ $painel['situacao'] }}">{{ Situacao::rotulo($painel['situacao']) }}</span>
                Recebida {{ $s->recebida_em->format('d/m/Y') }} · Prazo <strong>{{ $s->prazo?->format('d/m/Y') ?? 'aguardando documentação' }}</strong>
                @if ($s->concluida_em)<br><span class="suave">Concluída em {{ $s->concluida_em->format('d/m/Y') }}</span>@endif
            </p>
            @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
            @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
            @if ($bloqueado)<div class="aviso atencao">Somente leitura.</div>@endif

            <h2>Etapas</h2>
            <ul class="etapas">
                @foreach ($painel['etapas'] as $etapa)
                    <li wire:key="etapa-{{ $etapa->ordem }}">
                        <label>
                            <input type="checkbox" @checked($etapa->concluida) @disabled($painel['etapasTravadas'])
                                wire:click.prevent="marcarEtapa({{ $etapa->ordem }}, {{ $etapa->concluida ? 'false' : 'true' }})">
                            {{ $etapa->descricao }}@if ($etapa->indica_entrega) <span class="suave">(entrega)</span>@endif
                        </label>
                        @if ($etapa->concluida)<small class="suave">{{ Carbon::parse($etapa->concluida_em)->format('d/m H:i') }} {{ $etapa->concluida_por }}</small>@endif
                    </li>
                @endforeach
            </ul>

            <form wire:submit="salvar">
                <fieldset @disabled($bloqueado)>
                    <label for="e-status">Status</label>
                    <select id="e-status" wire:model.live="form.status" @disabled($painel['statusTravado'])>
                        @foreach (Catalogo::STATUS as $st)<option value="{{ $st }}">{{ $st === 'suspensa' ? 'Suspensa / cancelada' : Situacao::rotulo($st) }}</option>@endforeach
                    </select>
                    @if ($painel['statusTravado'])<small class="suave">Só a gerência altera solicitação concluída.</small>@endif

                    @if ($painel['pedeConclusao'])
                        <div class="bloco">
                            <label for="e-conc">Data de conclusão</label>
                            <input id="e-conc" type="date" wire:model="form.data_conclusao" max="{{ now()->toDateString() }}">
                            <label class="opcao"><input type="checkbox" wire:model="form.entrega_confirmada"> Confirmo que os documentos foram entregues ao cliente</label>
                            @if ($painel['entregaPendente'])
                                @if ($painel['gerente'])
                                    <div class="aviso atencao">A etapa “{{ $painel['entregaPendente'] }}” não está marcada.</div>
                                    <label class="opcao"><input type="checkbox" wire:model="form.sem_etapa_entrega"> Concluir mesmo sem essa etapa</label>
                                @else
                                    <div class="aviso atencao">Marque a etapa “{{ $painel['entregaPendente'] }}” antes de concluir. Só a gerência conclui sem ela.</div>
                                @endif
                            @endif
                        </div>
                    @endif
                    @if ($painel['pedeMotivo'])
                        <label for="e-motivo">Motivo (fica no histórico — sem nome de funcionário nem dado de saúde)</label>
                        <input id="e-motivo" type="text" wire:model="form.motivo" maxlength="2000">
                    @endif

                    <h2>Documentação</h2>
                    @if ($painel['recebeuIncompleta'])
                        <label for="e-docem">Documentação completa em (vazio enquanto falta algo)</label>
                        <input id="e-docem" type="date" wire:model.live="form.documentacao_completa_em" max="{{ now()->toDateString() }}">
                    @else
                        <p class="suave">Veio completa no recebimento.</p>
                    @endif
                    <label for="e-pend">O que falta do cliente {{ ($form['status'] ?? '') === 'aguardando_documentacao' ? '(obrigatório)' : '' }}</label>
                    <textarea id="e-pend" rows="2" wire:model="form.documentacao_pendente" maxlength="2000"></textarea>

                    <h2>Dados</h2>
                    <label for="e-func">Funcionário</label>
                    <input id="e-func" type="text" wire:model="form.funcionario_nome" maxlength="150">
                    <label for="e-titulo">Título</label>
                    <input id="e-titulo" type="text" wire:model="form.titulo" maxlength="250">
                    <label for="e-canal">Canal</label>
                    <select id="e-canal" wire:model="form.canal">
                        @foreach (Catalogo::CANAIS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
                    </select>
                    @if ($painel['gerente'])
                        <label for="e-empresa">Empresa</label>
                        <select id="e-empresa" wire:model="form.empresa_id">
                            @foreach ($painel['empresas'] as $e)<option value="{{ $e->id }}">{{ $e->razao_social }} ({{ $e->codigo }})</option>@endforeach
                        </select>
                        <label for="e-rec">Recebida em</label>
                        <input id="e-rec" type="date" wire:model="form.recebida_em" max="{{ now()->toDateString() }}">
                        <label for="e-resp">Responsável</label>
                        <select id="e-resp" wire:model="form.responsavel_id">
                            <option value="">Sem responsável</option>
                            @foreach ($painel['editores'] as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
                        </select>
                    @else
                        <p>Responsável: {{ $s->responsavel?->nome ?? 'Sem responsável' }}</p>
                    @endif
                    <label for="e-obs">Observações</label>
                    <textarea id="e-obs" rows="2" wire:model="form.observacoes" maxlength="2000"></textarea>
                    <small class="suave">Não registre senhas, logins de portais nem dados de saúde.</small>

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
