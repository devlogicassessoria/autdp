@php
    use App\Domain\Clientes\SalvarCliente;
    use App\Support\Documento;
    $tipos = SalvarCliente::ROTULOS_TIPO;
@endphp
<div>
    <div class="cabecalho">
        <h1>Clientes</h1>
        <x-ajuda titulo="Clientes">
            <p>Carteira do DP. O <strong>analista</strong> de cada cliente recebe as atividades das competências e todas as solicitações, inclusive rescisões. Só a gerência cadastra e altera.</p>
            <ul>
                <li><strong>Grupo</strong> (grupo de empresas, ex.: Fast) e <strong>segmento</strong> (ex.: Produtor rural) são independentes.</li>
                <li><strong>Auditor</strong>: com ele, toda atividade e solicitação do cliente só conclui pela revisão interna, com “Revisado” e “Auditado”.</li>
                <li>Domésticas não têm código na Domínio: use D01, D02…</li>
                <li><strong>Revisar</strong>: motivos separados por “;”; vazio = cadastro conferido.</li>
                <li>Ao trocar o analista, o repasse leva o que está em aberto nas competências abertas; o que a gerência já passou a outra pessoa fica como está.</li>
                <li>Carteira por analista: clientes ativos; clique numa linha para filtrar a lista.</li>
                <li>Não registre senhas, logins de portais nem dados de saúde.</li>
            </ul>
        </x-ajuda>
        @if ($podeEditar)
            <div class="direita"><button type="button" wire:click="novo">+ Novo cliente</button></div>
        @endif
    </div>

    <div class="totais">
        <button type="button" class="total s-abertas {{ $situacao === 'ativas' && $analista === '' ? 'ativo' : '' }}" wire:click="limparFiltros"><b>{{ $totais['ativas'] }}</b>Clientes ativos</button>
        <button type="button" class="total s-em_atraso {{ $analista === 'nenhum' ? 'ativo' : '' }}" wire:click="filtrarAnalista('nenhum')"><b>{{ $totais['sem_analista'] }}</b>Com folha e sem analista</button>
        <div class="total s-aguardando_documentacao" title="Clientes ativos cujo analista foi desativado: troque o analista"><b>{{ $totais['analista_inativo'] }}</b>Com analista inativo</div>
        <button type="button" class="total s-aguardando_validacao {{ $situacao === 'revisar' ? 'ativo' : '' }}" wire:click="$set('situacao', 'revisar')"><b>{{ $totais['revisar'] }}</b>Marcados para revisar</button>
        <button type="button" class="total s-pendente {{ $situacao === 'inativas' ? 'ativo' : '' }}" wire:click="$set('situacao', 'inativas')"><b>{{ $totais['inativas'] }}</b>Inativos</button>
    </div>

    {{-- Carteira por analista --}}
    <section class="cartao tabela">
        <div class="cartao-topo">
            <h2>Carteira por analista</h2>
        </div>
        <div class="rolagem">
            <table>
                <thead>
                    <tr>
                        <th>Analista</th><th class="num">Total</th>
                        @foreach ($tipos as $t => $r)@if ($t !== 'sem_folha')<th class="num">{{ $r }}</th>@endif @endforeach
                        <th class="num">Sem folha</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($carteiras as $c)
                        <tr wire:key="carteira-{{ $c['id'] }}" class="clicavel {{ $analista === (string) $c['id'] ? 'selecionada' : '' }}" wire:click="filtrarAnalista('{{ $c['id'] }}')">
                            <td><strong>{{ $c['nome'] }}</strong>@if (! $c['ativo']) <span class="selo s-em_atraso">inativo</span>@endif</td>
                            <td class="num"><strong>{{ $c['total'] }}</strong></td>
                            @foreach ($tipos as $t => $r)@if ($t !== 'sem_folha')<td class="num">{{ $c['por_tipo'][$t] ?? '·' }}</td>@endif @endforeach
                            <td class="num">{{ $c['por_tipo']['sem_folha'] ?? '·' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="vazio">Nenhum analista com clientes.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="filtros">
        <input type="search" placeholder="Código, razão social, grupo{{ $verDocumento ? ' ou CNPJ/CPF' : '' }}" aria-label="Buscar cliente" wire:model.live.debounce.400ms="busca">
        <select aria-label="Analista" wire:model.live="analista">
            <option value="">Todos os analistas</option>
            <option value="nenhum">Sem analista</option>
            @foreach ($equipe as $u)<option value="{{ $u->id }}">{{ $u->nome }}{{ $u->ativo ? '' : ' (inativo)' }}</option>@endforeach
        </select>
        <select aria-label="Tipo de folha" wire:model.live="tipoFolha">
            <option value="">Todos os tipos</option>
            @foreach ($tipos as $t => $r)<option value="{{ $t }}">{{ $r }}</option>@endforeach
        </select>
        <select aria-label="Situação" wire:model.live="situacao">
            <option value="ativas">Ativos</option>
            <option value="inativas">Inativos</option>
            <option value="revisar">Marcados para revisar</option>
            <option value="todas">Todos</option>
        </select>
        <button type="button" class="secundario" wire:click="limparFiltros">Limpar filtros</button>
    </div>
    @include('partes.filtros-avancados')

    <section class="cartao tabela">
        <div class="contagem">
            <span>{{ $total }} cliente(s){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</span>
            @if ($paginas > 1)
                <span class="direita">
                    <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual - 1 }})" @disabled($paginaAtual <= 1)>‹ Anterior</button>
                    <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual + 1 }})" @disabled($paginaAtual >= $paginas)>Próxima ›</button>
                </span>
            @endif
        </div>
        @if ($lista->isEmpty())
            <div class="vazio">Nenhum cliente com esses filtros.</div>
        @else
            <div class="rolagem alta">
                <table>
                    <thead>
                        <tr>
                            @include('partes.th-ordenavel', ['coluna' => 'codigo', 'rotulo' => 'Cód.'])
                            @include('partes.th-ordenavel', ['coluna' => 'razao_social', 'rotulo' => 'Cliente'])
                            @if ($verDocumento)@include('partes.th-ordenavel', ['coluna' => 'documento', 'rotulo' => 'CNPJ/CPF'])@endif
                            @include('partes.th-ordenavel', ['coluna' => 'tipo_folha', 'rotulo' => 'Tipo de folha'])
                            @include('partes.th-ordenavel', ['coluna' => 'funcionarios', 'rotulo' => 'Func.', 'classe' => 'num'])
                            @include('partes.th-ordenavel', ['coluna' => 'analista', 'rotulo' => 'Analista'])
                            @include('partes.th-ordenavel', ['coluna' => 'canais', 'rotulo' => 'Recebe / envia'])
                            @include('partes.th-ordenavel', ['coluna' => 'situacao', 'rotulo' => 'Situação'])
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lista as $e)
                            <tr wire:key="cliente-{{ $e->id }}" class="clicavel {{ $empresaId === $e->id ? 'selecionada' : '' }}" wire:click="abrir({{ $e->id }})">
                                <td class="suave">{{ $e->codigo }}</td>
                                <td>
                                    <span class="nome-empresa" title="{{ $e->razao_social }}">{{ $e->razao_social }}</span>
                                    @if ($e->grupo || $e->segmento)<small class="suave">{{ $e->grupo ? 'Grupo '.$e->grupo : '' }}{{ $e->grupo && $e->segmento ? ' · ' : '' }}{{ $e->segmento }}</small>@endif
                                    @if ($e->auditor_nome)<small class="suave" title="Auditoria obrigatória antes de concluir">Auditoria: {{ $e->auditor_nome }}</small>@endif
                                    @if ($e->revisar)<small style="color:var(--amarelo)" title="{{ $e->revisar }}">⚑ {{ \Illuminate\Support\Str::limit($e->revisar, 60) }}</small>@endif
                                </td>
                                @if ($verDocumento)<td style="white-space:nowrap">{{ Documento::formatar($e->documento) ?: '—' }}</td>@endif
                                <td>{{ $tipos[$e->tipo_folha] ?? $e->tipo_folha }}</td>
                                <td class="num">{{ $e->qtd_funcionarios ?? '—' }}</td>
                                <td>
                                    @if ($e->analista_nome){{ $e->analista_nome }}@if (! $e->analista_ativo) <span class="selo s-em_atraso">inativo</span>@endif
                                    @elseif ($e->tipo_folha !== 'sem_folha')<span class="selo s-em_atraso">sem analista</span>
                                    @else<span class="suave">—</span>@endif
                                </td>
                                <td><small>{{ $e->canal_recebimento ?? '—' }}</small><small class="suave">{{ $e->canal_envio ?? '' }}</small></td>
                                <td>
                                    @if ($e->ativo)
                                        <span class="selo aberta">Ativo</span>
                                        <small class="suave">desde {{ \Illuminate\Support\Carbon::parse($e->inicio_competencia)->format('m/Y') }}@if ($e->saida_competencia) até {{ \Illuminate\Support\Carbon::parse($e->saida_competencia)->format('m/Y') }}@endif</small>
                                    @else
                                        <span class="selo fechada">Inativo</span>
                                    @endif
                                </td>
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

    {{-- Cadastro / edição --}}
    @if ($modo)
        @php $bloqueado = ! $podeEditar; @endphp
        <div class="sombra" wire:click="fecharPainel"></div>
        <aside class="painel" aria-label="{{ $modo === 'nova' ? 'Novo cliente' : 'Cliente selecionado' }}">
            <div class="painel-topo">
                <div>
                    <strong>{{ $modo === 'nova' ? 'Novo cliente' : $form['razao_social'] }}</strong>
                    @if ($modo === 'editar')<br><span class="suave">Código {{ $form['codigo'] }} · {{ $tipos[$form['tipo_folha']] ?? '' }}</span>@endif
                </div>
                <button type="button" class="fechar" wire:click="fecharPainel" aria-label="Fechar painel">✕</button>
            </div>
            <div class="painel-corpo">
                @foreach ($mensagens as $m)
                    <div class="aviso {{ str_starts_with($m, 'Atenção') ? 'atencao' : 'ok' }}" role="status">{{ $m }}</div>
                @endforeach
                @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif
                @if ($bloqueado)<div class="aviso info">Somente leitura: só a gerência altera o cadastro.</div>@endif

                <form wire:submit="salvar">
                    <fieldset @disabled($bloqueado)>
                        <h2>Identificação</h2>
                        <div class="dupla">
                            <div>
                                <label for="c-codigo" style="margin-top:0">Código</label>
                                <input id="c-codigo" type="text" wire:model="form.codigo" maxlength="20">
                            </div>
                            <div>
                                <label class="opcao" style="margin-top:24px"><input type="checkbox" wire:model="form.codigo_dominio"> Código da Domínio</label>
                            </div>
                        </div>
                        <label for="c-razao">Razão social / nome</label>
                        <input id="c-razao" type="text" wire:model="form.razao_social" maxlength="200">
                        <div class="dupla">
                            <div>
                                <label for="c-doc">CNPJ/CPF</label>
                                <input id="c-doc" type="text" wire:model="form.documento" maxlength="18" inputmode="numeric" @if (! $verDocumento) placeholder="oculto" @endif>
                            </div>
                            <div>
                                <label for="c-grupo">Grupo de empresas</label>
                                <input id="c-grupo" type="text" wire:model="form.grupo" maxlength="80">
                            </div>
                        </div>
                        <label for="c-segmento">Segmento</label>
                        <input id="c-segmento" type="text" wire:model="form.segmento" maxlength="60" list="c-segmentos" placeholder="ex.: Produtor rural">
                        <datalist id="c-segmentos">@foreach ($segmentos as $sg)<option value="{{ $sg }}">@endforeach</datalist>

                        <h2>Folha e carteira</h2>
                        <div class="dupla">
                            <div>
                                <label for="c-tipo" style="margin-top:0">Tipo de folha</label>
                                <select id="c-tipo" wire:model="form.tipo_folha">
                                    <option value="">Selecione…</option>
                                    @foreach ($tipos as $t => $r)<option value="{{ $t }}">{{ $r }}</option>@endforeach
                                </select>
                            </div>
                            <div>
                                <label for="c-qtd" style="margin-top:0">Funcionários</label>
                                <input id="c-qtd" type="text" inputmode="numeric" wire:model="form.qtd_funcionarios" maxlength="6">
                            </div>
                        </div>
                        <div class="dupla">
                            <div>
                                <label for="c-analista">Analista</label>
                                <select id="c-analista" wire:model.live="form.analista_id">
                                    <option value="">Sem analista</option>
                                    @foreach ($equipe as $u)
                                        @if ($u->ativo || (string) $u->id === (string) ($form['analista_id'] ?? ''))
                                            <option value="{{ $u->id }}">{{ $u->nome }}{{ $u->ativo ? '' : ' (inativo)' }}</option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="c-auditor">Auditor</label>
                                <select id="c-auditor" wire:model="form.auditor_id">
                                    <option value="">Sem auditoria</option>
                                    @foreach ($auditores as $u)
                                        @if ($u->ativo || (string) $u->id === (string) ($form['auditor_id'] ?? ''))
                                            <option value="{{ $u->id }}">{{ $u->nome }}{{ $u->ativo ? '' : ' (inativo)' }}</option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        @if ($modo === 'editar' && $podeEditar)
                            <label class="opcao"><input type="checkbox" wire:model="repassar">
                                <span>Repassar ao novo analista o que está em aberto</span></label>
                        @endif

                        <h2>Atendimento</h2>
                        <div class="dupla">
                            <div>
                                <label for="c-inicio" style="margin-top:0">1ª competência atendida</label>
                                <input id="c-inicio" type="month" wire:model="form.inicio_competencia">
                            </div>
                            <div>
                                <label for="c-saida" style="margin-top:0">Última competência (saída)</label>
                                <input id="c-saida" type="month" wire:model="form.saida_competencia">
                            </div>
                        </div>
                        <label class="opcao"><input type="checkbox" wire:model="form.ativo"> Cliente ativo (entra nas próximas competências)</label>
                        <div class="dupla">
                            <div>
                                <label for="c-receb">Recebe informações por</label>
                                <input id="c-receb" type="text" wire:model="form.canal_recebimento" maxlength="60" placeholder="Onvio, Digisac, e-mail…">
                            </div>
                            <div>
                                <label for="c-envio">Envia documentos por</label>
                                <input id="c-envio" type="text" wire:model="form.canal_envio" maxlength="60" placeholder="Onvio/Acessórias, Digisac…">
                            </div>
                        </div>
                        <label for="c-terc">Terceirizado</label>
                        <input id="c-terc" type="text" wire:model="form.terceirizado" maxlength="80">

                        <h2>Anotações</h2>
                        <label for="c-obs" style="margin-top:0">Observação fixa</label>
                        <textarea id="c-obs" rows="2" wire:model="form.observacao_fixa" maxlength="2000"></textarea>
                        <label for="c-rev">Revisar</label>
                        <textarea id="c-rev" rows="2" wire:model="form.revisar" maxlength="2000"></textarea>

                        @unless ($bloqueado)
                            <div class="rodape">
                                <button type="button" class="secundario" wire:click="fecharPainel">Fechar</button>
                                <button type="submit" wire:loading.attr="disabled" wire:target="salvar">
                                    <span wire:loading.remove wire:target="salvar">{{ $modo === 'nova' ? 'Cadastrar' : 'Salvar' }}</span><span wire:loading wire:target="salvar">Salvando…</span>
                                </button>
                            </div>
                        @endunless
                    </fieldset>
                </form>

                @if ($perguntaTipo !== null)
                    {{-- Troca de tipo de folha com competência aberta (08/12/2026): a gerência escolhe quando vale. --}}
                    <div class="confirmacao-fundo" x-data x-init="$nextTick(() => $el.querySelector('button')?.focus())"
                         @keydown.escape.window="$wire.cancelarTipo()">
                        <div class="confirmacao-janela" role="dialog" aria-modal="true" aria-labelledby="tipo-titulo">
                            <strong id="tipo-titulo">Alterar o tipo de folha</strong>
                            <p>De <b>{{ $tipos[$tipoGravado] ?? $tipoGravado }}</b> para <b>{{ $tipos[$form['tipo_folha']] ?? $form['tipo_folha'] }}</b>.
                                Já há atividades deste cliente em {{ count($perguntaTipo) > 1 ? 'competências abertas' : 'competência aberta' }}
                                ({{ implode(', ', $perguntaTipo) }}). Quando a troca deve valer?</p>
                            <div class="confirmacao-opcoes">
                                <button type="button" wire:click="confirmarTipo('agora')" wire:loading.attr="disabled" wire:target="confirmarTipo">
                                    Agora — alterar as rotinas de {{ implode(', ', $perguntaTipo) }}</button>
                                <small class="suave">Prazos, aplicabilidade e etapas das atividades não concluídas passam a seguir o novo tipo. As concluídas não mudam.</small>
                                <button type="button" class="secundario" wire:click="confirmarTipo('proxima')" wire:loading.attr="disabled" wire:target="confirmarTipo">
                                    A partir da próxima competência</button>
                                <small class="suave">As atividades já abertas mantêm o tipo e os prazos da abertura.</small>
                            </div>
                            <div class="confirmacao-rodape">
                                <button type="button" class="secundario" wire:click="cancelarTipo">Cancelar</button>
                            </div>
                        </div>
                    </div>
                @endif

                @if ($historico->isNotEmpty())
                    <h2>Histórico do cadastro</h2>
                    <ul class="historico">
                        @foreach ($historico as $h)
                            <li><small class="suave">{{ $h->ocorrido_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }} · {{ $h->quem ?? 'sistema' }}</small>{{ $h->texto }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </aside>
    @endif
</div>
