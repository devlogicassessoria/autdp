@php
    use App\Domain\Prazos\Situacao;
    use App\Domain\Solicitacoes\Catalogo;
    use Illuminate\Support\Carbon;
    $data = fn ($d) => $d ? Carbon::parse($d)->format('d/m/Y') : '—';
@endphp
<div>
    <div class="cabecalho">
        <h1>Solicitações por demanda</h1>
        <x-ajuda titulo="Solicitações por demanda">
            <ul>
                <li>Prazo: 1º dia útil após o recebimento ou, se a documentação veio incompleta, após ela ficar completa. Enquanto incompleta, fica sem prazo.</li>
                <li>Depois de registrada, só a gerência troca o responsável, a empresa e a data de recebimento. Solicitação concluída: só a gerência altera.</li>
                <li>Revisão interna exige a etapa de entrega marcada e a documentação completa. Para concluir a partir da revisão, “Revisado” precisa estar marcado.</li>
                <li>Empresa com auditor: só conclui pela revisão interna, com “Revisado” e “Auditado”.</li>
                <li>Motivos (suspensão, desfazer conclusão, devolução) ficam no histórico: sem nome de funcionário nem dado de saúde.</li>
                <li>Não registre senhas, logins de portais nem dados de saúde (CID, atestado). Afastamento: só tipo e datas.</li>
            </ul>
        </x-ajuda>
        @if ($podeCriar)
            <div class="direita"><button type="button" wire:click="nova">+ Nova solicitação</button></div>
        @endif
    </div>

    <div class="totais">
        @foreach (['abertas' => 'Em aberto', 'em_atraso' => 'Em atraso', 'aguardando_documentacao' => 'Aguardando documentação', 'sem_prazo' => 'Sem prazo (documentação incompleta)', Situacao::REVISAO_INTERNA => 'Revisão interna'] as $s => $rotulo)
            @php $ativo = in_array($s, $situacoesEscolhidas, true); @endphp
            <button type="button" class="total s-{{ $s }} {{ $ativo ? 'ativo' : '' }}" aria-pressed="{{ $ativo ? 'true' : 'false' }}" wire:click="alternarTotal('{{ $s }}')">
                <b>{{ $totais[$s] }}</b>{{ $rotulo }}
            </button>
        @endforeach
    </div>

    <div class="filtros">
        <input type="search" placeholder="Empresa, código, funcionário ou título" aria-label="Buscar" wire:model.live.debounce.400ms="busca">
        <select aria-label="Tipo" wire:model.live="tipo">
            <option value="">Todos os tipos</option>
            @foreach (Catalogo::TIPOS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
        </select>
        @include('partes.filtro-situacoes', [
            'opcoes' => ['abertas' => 'Em aberto', 'em_atraso' => 'Em atraso', 'sem_prazo' => 'Sem prazo (documentação incompleta)']
                + collect(Catalogo::STATUS)->mapWithKeys(fn ($v) => [$v => Situacao::rotulo($v)])->all(),
            'escolhidas' => $situacoesEscolhidas,
            'nenhuma' => 'todas',
        ])
        <select aria-label="Responsável" wire:model.live="responsavel">
            <option value="">Todos os responsáveis</option>
            <option value="eu">Minhas solicitações</option>
            <option value="nenhum">Sem responsável</option>
            @foreach ($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
        </select>
        <button type="button" class="secundario" wire:click="limparFiltros">Limpar filtros</button>
    </div>
    @include('partes.filtros-avancados')

    <section class="cartao tabela">
        <div class="contagem"><span>{{ $total }} solicitação(ões){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</span></div>
        @if ($lista->isEmpty())
            <div class="vazio">Nenhuma solicitação com esses filtros.</div>
        @else
            <div class="rolagem alta">
                <table>
                    <thead>
                        <tr>
                            @include('partes.th-ordenavel', ['coluna' => 'tipo', 'rotulo' => 'Tipo'])
                            @include('partes.th-ordenavel', ['coluna' => 'empresa', 'rotulo' => 'Empresa'])
                            @include('partes.th-ordenavel', ['coluna' => 'funcionario', 'rotulo' => 'Funcionário'])
                            @include('partes.th-ordenavel', ['coluna' => 'recebida_em', 'rotulo' => 'Recebida'])
                            @include('partes.th-ordenavel', ['coluna' => 'documentacao', 'rotulo' => 'Documentação'])
                            @include('partes.th-ordenavel', ['coluna' => 'prazo', 'rotulo' => 'Prazo'])
                            @include('partes.th-ordenavel', ['coluna' => 'responsavel', 'rotulo' => 'Responsável'])
                            @include('partes.th-ordenavel', ['coluna' => 'etapas', 'rotulo' => 'Etapas', 'classe' => 'num'])
                            @include('partes.th-ordenavel', ['coluna' => 'situacao', 'rotulo' => 'Situação'])
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lista as $s)
                            <tr wire:key="sol-{{ $s->id }}" class="clicavel {{ $solicitacaoId === $s->id ? 'selecionada' : '' }}" wire:click="abrir({{ $s->id }})">
                                <td><strong>{{ Catalogo::tipo($s->tipo) }}</strong></td>
                                <td><span class="nome-empresa" title="{{ $s->razao_social }}">{{ $s->codigo }} — {{ $s->razao_social ?? 'Cliente a confirmar' }}</span></td>
                                <td>{{ $s->funcionario_nome }}@if ($s->titulo)<small class="suave">{{ \Illuminate\Support\Str::limit($s->titulo, 60) }}</small>@endif</td>
                                <td>{{ $data($s->recebida_em) }}<small class="suave">{{ Catalogo::CANAIS[$s->canal] ?? $s->canal }}</small></td>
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
                                <td><span class="selo s-{{ $s->situacao }}">{{ Situacao::rotulo($s->situacao) }}</span>@if ($s->revisado) @include('partes.marca-revisado', ['texto' => ($s->situacao === 'revisao_interna' ? '' : 'Revisão ').($s->auditado ? '✓✓' : '✓'), 'auditado' => $s->auditado])@endif</td>
                            </tr>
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

    @if ($painel && $modo === 'nova')
        <div class="sombra" wire:click="fecharPainel"></div>
        <aside class="painel" aria-label="Nova solicitação">
            <div class="painel-topo"><strong>Nova solicitação</strong>
                <button type="button" class="fechar" wire:click="fecharPainel" aria-label="Fechar painel">✕</button></div>
            <div class="painel-corpo">
            @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
            @if ($onvioOrigem)<div class="aviso ok">A partir do aviso do Onvio — confira empresa, funcionário e data de recebimento.</div>@endif
            <form wire:submit="criar">
                <div class="dupla">
                    <div>
                        <label for="n-tipo">Tipo</label>
                        <select id="n-tipo" wire:model.live="form.tipo">
                            @foreach (Catalogo::TIPOS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="n-canal">Canal</label>
                        <select id="n-canal" wire:model="form.canal">
                            @foreach (Catalogo::CANAIS as $v => $r)<option value="{{ $v }}">{{ $r }}</option>@endforeach
                        </select>
                    </div>
                </div>
                <label for="n-empresa">Empresa</label>
                <select id="n-empresa" wire:model.live="form.empresa_id">
                    <option value="">Selecione…</option>
                    @foreach ($painel['empresas'] as $e)<option value="{{ $e->id }}">{{ $e->razao_social }} ({{ $e->codigo }})</option>@endforeach
                </select>
                <label for="n-func">Funcionário</label>
                <input id="n-func" type="text" wire:model="form.funcionario_nome" maxlength="150">
                <label for="n-titulo">Título</label>
                <input id="n-titulo" type="text" wire:model="form.titulo" maxlength="250">
                <label for="n-rec">Recebida em</label>
                <input id="n-rec" type="date" wire:model.live="form.recebida_em" max="{{ now()->toDateString() }}">
                <label class="opcao"><input type="checkbox" wire:model.live="form.documentacao_completa"> Documentação completa no recebimento</label>
                @unless ($form['documentacao_completa'] ?? true)
                    <label for="n-pend">O que falta da documentação</label>
                    <textarea id="n-pend" rows="2" wire:model="form.documentacao_pendente" maxlength="2000"></textarea>
                @endunless
                <div class="aviso atencao">
                    @if ($painel['prazoPrevisto'])Prazo de entrega: <strong>{{ $data($painel['prazoPrevisto']) }}</strong>
                    @else Sem prazo (documentação incompleta).@endif
                </div>
                <label for="n-resp">Responsável</label>
                <select id="n-resp" wire:model="form.responsavel_id">
                    <option value="">Padrão do cadastro{{ $painel['padrao'] ? ' ('.$painel['padrao'].')' : '' }}</option>
                    @foreach ($painel['editores'] as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
                </select>
                <label for="n-obs">Observações</label>
                <textarea id="n-obs" rows="2" wire:model="form.observacoes" maxlength="2000"></textarea>
                <div class="rodape">
                    <button type="button" class="secundario" wire:click="fecharPainel">Cancelar</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="criar">
                        <span wire:loading.remove wire:target="criar">Registrar</span><span wire:loading wire:target="criar">Registrando…</span>
                    </button>
                </div>
            </form>
            </div>
        </aside>
    @endif

    @if ($painel && $modo === 'editar')
        @php $s = $painel['solicitacao']; $bloqueado = ! $painel['podeEditar']; @endphp
        <div class="sombra" wire:click="fecharPainel"></div>
        <aside class="painel" aria-label="Solicitação selecionada">
            <div class="painel-topo">
                <div><strong>{{ Catalogo::tipo($s->tipo) }} — {{ $s->funcionario_nome }}</strong><br>
                    <span class="suave">{{ $s->empresa?->codigo }} — {{ $s->empresa?->razao_social ?? 'Cliente a confirmar' }}</span></div>
                <button type="button" class="fechar" wire:click="fecharPainel" aria-label="Fechar painel">✕</button>
            </div>
            <div class="painel-corpo">
            <p class="resumo">
                <span class="selo s-{{ $painel['situacao'] }}">{{ Situacao::rotulo($painel['situacao']) }}</span>
                <span>Recebida {{ $s->recebida_em->format('d/m/Y') }}</span>
                <span>Prazo <strong>{{ $s->prazo?->format('d/m/Y') ?? 'aguardando documentação' }}</strong></span>
                @if ($s->concluida_em)<span class="suave">Concluída em {{ $s->concluida_em->format('d/m/Y') }}</span>@endif
            </p>
            @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
            @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
            @if ($bloqueado)<div class="aviso atencao">Somente leitura.</div>@endif

            <h2>Etapas <small class="gravando-aviso" wire:loading wire:target="marcarEtapa">gravando…</small></h2>
            {{-- wire:key com o estado e a rodada: a cada clique a caixa é trocada pela do servidor. --}}
            <ul class="etapas" wire:loading.class="gravando" wire:target="marcarEtapa">
                @foreach ($painel['etapas'] as $etapa)
                    <li wire:key="etapa-{{ $etapa->ordem }}-{{ $etapa->concluida ? 1 : 0 }}-{{ $rodadaEtapas }}">
                        <label>
                            <input type="checkbox" @checked($etapa->concluida) @disabled($painel['etapasTravadas'])
                                wire:change="marcarEtapa({{ $etapa->ordem }}, $event.target.checked)"
                                wire:loading.attr="disabled" wire:target="marcarEtapa">
                            {{ $etapa->descricao }}@if ($etapa->indica_entrega) <span class="suave">(entrega)</span>@endif
                        </label>
                        @if ($etapa->concluida)<small class="suave">{{ Carbon::parse($etapa->concluida_em)->format('d/m H:i') }} {{ $etapa->concluida_por }}</small>@endif
                    </li>
                @endforeach
            </ul>

            @if ($painel['mostraRevisado'])
                @include('partes.check-revisado', ['item' => $s, 'travado' => $bloqueado, 'rodada' => $rodadaRevisado])
            @elseif ($s->status === 'concluida' && $s->revisado_em)
                <p class="suave revisado-info">Revisão interna: revisado por {{ $s->revisadoPor?->nome ?? '—' }} em {{ $s->revisado_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</p>
            @endif
            @if ($painel['mostraAuditado'])
                @include('partes.check-auditado', ['item' => $s, 'podeAuditar' => $painel['podeAuditar'], 'rodada' => $rodadaAuditado])
            @elseif ($s->status === 'concluida' && $s->auditado_em)
                <p class="suave revisado-info">Auditoria: auditado por {{ $s->auditadoPor?->nome ?? '—' }} em {{ $s->auditado_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</p>
            @endif

            <form wire:submit="salvar">
                <fieldset @disabled($bloqueado)>
                    <h2>Situação</h2>
                    <label for="e-status" style="margin-top:0">Status</label>
                    <select id="e-status" wire:model.live="form.status" @disabled($painel['statusTravado'])>
                        @foreach (Catalogo::STATUS as $st)<option value="{{ $st }}">{{ $st === 'suspensa' ? 'Suspensa / cancelada' : Situacao::rotulo($st) }}</option>@endforeach
                    </select>
                    @if (($form['status'] ?? '') === 'revisao_interna' && $statusOriginal !== 'revisao_interna' && $painel['entregaPendente'])
                        <div class="aviso atencao">Marque a etapa “{{ $painel['entregaPendente'] }}” antes de pôr em revisão interna.</div>
                    @endif

                    @if ($painel['faltaRevisado'])
                        <div class="aviso atencao">Marque “Revisado” antes de concluir.</div>
                    @elseif ($painel['faltaAuditoria'])
                        <div class="aviso atencao">{{ \App\Domain\Revisao\Auditoria::MSG_CONCLUIR }}</div>
                    @endif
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
                        <label for="e-motivo">Motivo</label>
                        <input id="e-motivo" type="text" wire:model="form.motivo" maxlength="2000">
                    @endif

                    <h2>Documentação</h2>
                    @if ($painel['recebeuIncompleta'])
                        <label for="e-docem">Documentação completa em</label>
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
                            @unless ($s->empresa_id)<option value="">Cliente a confirmar</option>@endunless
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

                    @unless ($bloqueado)
                        <div class="rodape">
                            <button type="button" class="secundario" wire:click="fecharPainel">Fechar</button>
                            <button type="submit" wire:loading.attr="disabled" wire:target="salvar">
                                <span wire:loading.remove wire:target="salvar">Salvar</span><span wire:loading wire:target="salvar">Salvando…</span>
                            </button>
                        </div>
                    @endunless
                </fieldset>
            </form>

            @if ($painel['historico']->isNotEmpty())
                <h2>Histórico</h2>
                <ul class="historico">
                    @foreach ($painel['historico'] as $h)
                        <li><small class="suave">{{ $h->quando->timezone(config('app.timezone'))->format('d/m/Y H:i') }} · {{ $h->quem }}</small>{{ $h->texto }}</li>
                    @endforeach
                </ul>
            @endif
            </div>
        </aside>
    @endif
</div>
