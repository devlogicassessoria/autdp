@php
    use App\Domain\Prazos\Situacao;
    use App\Domain\Revisao\Auditoria;
    use App\Domain\Rotinas\Indicadores;
    $curto = ['pendente' => 'Pendente', 'em_andamento' => 'Andamento', 'aguardando_documentacao' => 'Aguard. doc.',
        'revisao_interna' => 'Revisão', 'concluida' => 'Concluída', 'suspensa' => 'Suspensa', 'nao_aplicavel' => 'Não aplicável', 'em_atraso' => 'Em atraso'];
@endphp
<div>
    <div class="cabecalho">
        <h1>Rotinas da competência</h1>
        <x-ajuda titulo="Rotinas da competência">
            <ul>
                <li>Cada célula é uma atividade (empresa × serviço). “Em atraso” é calculado: prazo vencido e status não final.</li>
                <li>Filtro de situação: mostra o que estiver em qualquer uma das marcadas. Os totais do topo também filtram.</li>
                <li>Filtros avançados: todas as condições precisam ser atendidas e se somam aos filtros rápidos. “Exceto” aceita lista e mostra os vazios; “entre” inclui as pontas.</li>
                <li>Revisão interna: entrar exige a etapa de entrega marcada; na folha é ao contrário, a revisão vem antes do envio ao cliente. Concluir a partir da revisão exige “Revisado”.</li>
                <li>Empresa com auditor: só conclui pela revisão interna, com “Revisado” e “Auditado”. Na folha, a etapa de entrega só depois dos dois. “Aguardando auditoria” é a fila do auditor.</li>
                <li>Colaborador não altera atividade concluída nem não aplicável; sem a etapa de entrega, só a gerência conclui.</li>
                <li>A 2ª parcela do 13º (e o INSS e o FGTS dela) fica na competência 12.</li>
                <li>Motivos ficam no histórico: sem nome de funcionário nem dado de saúde. Não registre senhas, logins de portais nem dados de saúde.</li>
            </ul>
        </x-ajuda>
        <select aria-label="Competência" autocomplete="off" onchange="window.location = this.value">
            @foreach ($competencias as $c)
                <option value="{{ route('rotinas', $c->id) }}" @selected($c->id === $competencia->id)>
                    Competência {{ $c->referencia->format('m/Y') }}{{ $c->status === 'fechada' ? ' (fechada)' : '' }}
                </option>
            @endforeach
        </select>
        <div class="direita">
            @if ($podeMassa && ! $massa)
                <button type="button" class="secundario" wire:click="iniciarMassa">Alterar em massa</button>
            @endif
            <form method="POST" action="{{ route('competencias.excel', $competencia->id) }}" class="inline">@csrf<button type="submit" class="secundario">Exportar Excel</button></form>
        </div>
    </div>

    @if (! $competencia->isAberta())
        <div class="aviso atencao">Competência {{ $competencia->rotulo() }} fechada: somente leitura. Só a gerência reabre.</div>
    @endif

    {{-- Totais da competência inteira (colaborador: só a carteira dele); clicar acrescenta/retira a situação do filtro. --}}
    <div class="totais">
        @php $rotulosIndicadores = [Indicadores::AGUARDANDO_VALIDACAO => 'Aguardando validação', Indicadores::AGUARDANDO_AUDITORIA => 'Aguardando auditoria']; @endphp
        @foreach (['em_atraso', 'pendente', 'em_andamento', 'aguardando_documentacao', Indicadores::AGUARDANDO_VALIDACAO, 'suspensa', Situacao::REVISAO_INTERNA, Indicadores::AGUARDANDO_AUDITORIA, 'concluida'] as $s)
            @php $ativo = in_array($s, $situacoesEscolhidas, true); @endphp
            <button type="button" class="total s-{{ $s }} {{ $ativo ? 'ativo' : '' }}" aria-pressed="{{ $ativo ? 'true' : 'false' }}"
                wire:click="alternarSituacao('{{ $s }}')">
                <b>{{ $totais[$s] ?? 0 }}</b>
                {{ $rotulosIndicadores[$s] ?? Situacao::rotulo($s) }}
            </button>
        @endforeach
    </div>

    <div class="filtros">
        <input type="search" placeholder="Código ou razão social" aria-label="Buscar empresa" wire:model.live.debounce.400ms="busca">
        <select aria-label="Serviço" wire:model.live="servico">
            <option value="">Todos os serviços</option>
            @foreach ($servicos as $s)<option value="{{ $s->codigo }}">{{ $s->nome_curto }}</option>@endforeach
        </select>
        @include('partes.filtro-situacoes', [
            'opcoes' => collect(\App\Livewire\Rotinas::SITUACOES)->mapWithKeys(fn ($v) => [
                $v => match ($v) {
                    Indicadores::AGUARDANDO_VALIDACAO => 'Aguardando validação do cliente',
                    Indicadores::AGUARDANDO_AUDITORIA => 'Aguardando auditoria',
                    default => Situacao::rotulo($v),
                }])->all(),
            'escolhidas' => $situacoesEscolhidas,
            'nenhuma' => 'todas',
        ])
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
        <button type="button" class="secundario" wire:click="limparFiltros">Limpar filtros</button>
    </div>
    @include('partes.filtros-avancados')

    @if ($massa)
        @include('partes.rotinas-massa')
    @endif

    <section class="cartao tabela">
        <div class="contagem">
            <span>{{ $totalEmpresas }} empresa(s){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</span>
            <span>Clique na atividade para abrir etapas, status e histórico.</span>
            @if ($paginas > 1)
                <span class="direita">
                    <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual - 1 }})" @disabled($paginaAtual <= 1)>‹ Anterior</button>
                    <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual + 1 }})" @disabled($paginaAtual >= $paginas)>Próxima ›</button>
                </span>
            @endif
        </div>
        @if ($empresas->isEmpty())
            <div class="vazio">Nenhuma empresa com esses filtros.</div>
        @else
            <div class="rolagem alta">
                <table class="quadro">
                    <thead>
                        @php $colunasEmpresa = ['codigo' => 'Cód.', 'razao_social' => 'Empresa', 'tipo_folha' => 'Tipo', 'analista' => 'Analista']; @endphp
                        <tr>
                            {{-- Vários botões num cabeçalho: aria-sort fica "none" e o estado vai no aria-label de cada botão. --}}
                            <th aria-sort="none"><span class="ordenar-grupo">
                                @foreach ($colunasEmpresa as $coluna => $rotulo)
                                    @include('partes.botao-ordenar', ['coluna' => $coluna, 'rotulo' => $rotulo, 'descricao' => $rotulo === 'Empresa' ? 'Razão social' : $rotulo])
                                @endforeach
                            </span></th>
                            @foreach ($servicos as $s)
                                <th title="{{ $s->nome }} — clique para ordenar as empresas pelo prazo" aria-sort="{{ $ordenacao->ariaSort($ordem, 'prazo_'.$s->codigo) }}">
                                    @include('partes.botao-ordenar', ['coluna' => 'prazo_'.$s->codigo, 'rotulo' => $s->nome_curto, 'descricao' => 'Prazo de '.$s->nome])
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($empresas as $e)
                            <tr wire:key="empresa-{{ $e->id }}">
                                <td class="empresa" title="{{ $e->razao_social }}">
                                    <span class="nome-empresa"><span class="cod">{{ $e->codigo }}</span>{{ $e->razao_social }}</span>
                                    <span class="suave">{{ $celulas->first(fn ($c) => $c->empresa_id === $e->id)?->tipo_folha }}{{ $e->analista_nome ? ' · '.$e->analista_nome : '' }}</span>
                                </td>
                                @foreach ($servicos as $s)
                                    @php
                                        $chave = "{$e->id}|{$s->codigo}";
                                        $c = $celulas[$chave] ?? null;
                                        $atrasada = $c?->atrasada;
                                        $exibida = $c?->exibida;
                                    @endphp
                                    <td>
                                        @if ($c)
                                            <button type="button" wire:click="abrir({{ $c->id }})"
                                                class="celula s-{{ $exibida }} {{ $atrasada ? 'atrasada' : '' }} {{ $c->destaque ? '' : 'apagada' }} {{ $registroId === $c->id ? 'selecionada' : '' }}"
                                                title="{{ $s->nome }} — {{ Situacao::rotulo($exibida) }}{{ $atrasada ? ' — em atraso' : '' }}{{ $c->revisado ? ($c->auditado ? ' (revisado e auditado)' : ' (revisado)') : '' }}{{ $c->responsavel ? ' — '.$c->responsavel : '' }}">
                                                @if ($atrasada)<span class="alerta-atraso" aria-label="Em atraso">Atrasada</span>@endif
                                                <span>{{ $curto[$exibida] ?? $exibida }}@if ($c->revisado && $exibida === 'revisao_interna') @include('partes.marca-revisado', ['texto' => $c->auditado ? '✓✓' : '✓', 'auditado' => $c->auditado])@endif</span>
                                                @if ($c->status !== 'nao_aplicavel')
                                                    <small>
                                                        {{ $c->prazo ? \Illuminate\Support\Carbon::parse($c->prazo)->format('d/m') : '' }}
                                                        @if ($c->etapas_total > 0) · {{ $c->etapas_ok }}/{{ $c->etapas_total }}@endif
                                                        @if ($c->aguardando_validacao) · <abbr title="Aguardando validação do cliente">val.</abbr>@endif
                                                        @if ($c->revisado && $exibida !== 'revisao_interna') · @include('partes.marca-revisado', ['texto' => $c->auditado ? 'Revisão ✓✓' : 'Revisão ✓', 'auditado' => $c->auditado])@endif
                                                    </small>
                                                @endif
                                            </button>
                                        @elseif (isset($ocultas[$chave]))
                                            <span class="celula s-nao_aplicavel sem-registro" title="Atividade fora da sua carteira">Fora da carteira</span>
                                        @else
                                            <span class="celula s-nao_aplicavel sem-registro" title="Sem atividade nesta competência">Não aplicável</span>
                                        @endif
                                    </td>
                                @endforeach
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

    {{-- Painel da atividade --}}
    @if ($painel)
        @php $r = $painel['registro']; $bloqueado = ! $painel['podeEditar']; @endphp
        <div class="sombra" wire:click="fecharPainel"></div>
        <aside class="painel" aria-label="Atividade selecionada">
            <div class="painel-topo">
                <div>
                    <strong>{{ $r->servico->nome }}</strong><br>
                    <span class="suave">{{ $r->empresa->codigo }} — {{ $r->empresa->razao_social }} · {{ $r->tipo_folha }} · {{ $competencia->rotulo() }}</span>
                </div>
                <button type="button" class="fechar" wire:click="fecharPainel" aria-label="Fechar painel">✕</button>
            </div>
            <div class="painel-corpo">

            <p class="resumo">
                <span class="selo s-{{ $painel['exibida'] }}">{{ Situacao::rotulo($painel['exibida']) }}</span>
                @if ($r->prazo)<span>Prazo <strong>{{ $r->prazo->format('d/m/Y') }}</strong>
                    @if ($r->prazo_base && ! $r->prazo_base->equalTo($r->prazo))<span class="suave">(base {{ $r->prazo_base->format('d/m') }})</span>@endif</span>
                @endif
                @if ($r->data_inicio)<span class="suave">Início {{ $r->data_inicio->format('d/m/Y') }}</span>@endif
                @if ($r->data_conclusao)<span class="suave">Concluída em {{ $r->data_conclusao->format('d/m/Y') }}{{ $r->entrega_confirmada ? ' · entrega confirmada' : '' }}</span>@endif
                @if ($painel['atrasada'])<span class="alerta-atraso" aria-label="Em atraso">Atrasada</span>@endif
            </p>

            @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
            @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
            @if ($bloqueado)
                <div class="aviso atencao">Somente leitura{{ $competencia->isAberta() ? '' : ' (competência fechada)' }}.</div>
            @endif

            @if ($painel['etapas']->isNotEmpty())
                <h2>Etapas <small class="gravando-aviso" wire:loading wire:target="marcarEtapa">gravando…</small></h2>
                {{-- wire:key com o estado e a rodada: a cada clique o Livewire troca a caixa pela do servidor
                     (o morph não acerta o "marcado" de uma caixa já clicada). --}}
                <ul class="etapas" wire:loading.class="gravando" wire:target="marcarEtapa">
                    @foreach ($painel['etapas'] as $etapa)
                        <li wire:key="etapa-{{ $etapa->etapa_id }}-{{ $etapa->concluida ? 1 : 0 }}-{{ $rodadaEtapas }}">
                            <label>
                                <input type="checkbox" @checked($etapa->concluida) @disabled($painel['etapasTravadas'])
                                    wire:change="marcarEtapa({{ $etapa->etapa_id }}, $event.target.checked)"
                                    wire:loading.attr="disabled" wire:target="marcarEtapa">
                                {{ $etapa->descricao }}@if ($etapa->indica_entrega) <span class="suave">(entrega)</span>@endif
                            </label>
                            @if ($etapa->concluida)
                                <small class="suave">{{ \Illuminate\Support\Carbon::parse($etapa->concluida_em)->format('d/m H:i') }} {{ $etapa->concluida_por }}</small>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($painel['mostraRevisado'])
                @include('partes.check-revisado', ['item' => $r, 'travado' => $bloqueado, 'rodada' => $rodadaRevisado])
            @elseif ($r->status === 'concluida' && $r->revisado_em)
                <p class="suave revisado-info">Revisão interna: revisado por {{ $r->revisadoPor?->nome ?? '—' }} em {{ $r->revisado_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</p>
            @endif
            @if ($painel['mostraAuditado'])
                @include('partes.check-auditado', ['item' => $r, 'podeAuditar' => $painel['podeAuditar'], 'rodada' => $rodadaAuditado])
            @elseif ($r->status === 'concluida' && $r->auditado_em)
                <p class="suave revisado-info">Auditoria: auditado por {{ $r->auditadoPor?->nome ?? '—' }} em {{ $r->auditado_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</p>
            @endif

            <form wire:submit="salvar">
                <fieldset @disabled($bloqueado)>
                    <h2>Situação</h2>
                    <label for="status" style="margin-top:0">Status</label>
                    <select id="status" wire:model.live="status" @disabled($painel['statusTravado'])>
                        @foreach (Situacao::STATUS as $s)
                            <option value="{{ $s }}" @disabled($s === 'nao_aplicavel' && ! $painel['gerente'] && $statusOriginal !== 'nao_aplicavel')>{{ Situacao::rotulo($s) }}</option>
                        @endforeach
                    </select>
                    @if ($status === 'revisao_interna' && $statusOriginal !== 'revisao_interna')
                        @if ($painel['folha'] && $painel['entregaMarcada'])
                            <div class="aviso atencao">Na folha, a revisão interna é feita antes do envio ao cliente. {{ $painel['auditada'] ? 'Empresa com auditoria: desmarque “'.$painel['entregaMarcada'].'” para pôr em revisão.' : 'Desmarque “'.$painel['entregaMarcada'].'” ou conclua direto.' }}</div>
                        @elseif (! $painel['folha'] && $painel['entregaPendente'])
                            <div class="aviso atencao">Marque a etapa “{{ $painel['entregaPendente'] }}” antes de pôr em revisão interna.</div>
                        @endif
                    @endif

                    @if ($painel['faltaRevisado'])
                        <div class="aviso atencao">Marque “Revisado” antes de concluir.</div>
                    @elseif ($painel['faltaAuditoria'])
                        <div class="aviso atencao">{{ Auditoria::MSG_CONCLUIR }}</div>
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
                        <label for="motivo">Motivo</label>
                        <input id="motivo" type="text" wire:model="motivo" maxlength="2000">
                    @endif

                    <h2>Anotações</h2>
                    <label for="pendencias" style="margin-top:0">Pendências {{ $status === 'aguardando_documentacao' ? '(obrigatório)' : '' }}</label>
                    <textarea id="pendencias" rows="2" wire:model="pendencias" maxlength="2000"></textarea>

                    <label for="observacoes">Observações</label>
                    <textarea id="observacoes" rows="2" wire:model="observacoes" maxlength="2000"></textarea>

                    <h2>Responsável</h2>
                    @if ($painel['gerente'])
                        <label for="responsavelId" style="margin-top:0">Responsável</label>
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
