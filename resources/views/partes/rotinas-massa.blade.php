@php
    use App\Domain\Prazos\Situacao;
    use App\Domain\Rotinas\AlteracaoEmMassa;
    use App\Models\Servico;
    $modos = [AlteracaoEmMassa::NAO_ALTERAR => 'Não alterar', AlteracaoEmMassa::ACRESCENTAR => 'Acrescentar ao texto atual', AlteracaoEmMassa::SUBSTITUIR => 'Substituir o texto atual (vazio apaga)'];
    $acoesEtapa = collect($massaEtapas)->filter(fn ($a) => in_array($a, ['marcar', 'desmarcar'], true));
    $descricaoEtapa = $massa['grupos']->flatten(1)->keyBy('id');
@endphp
{{-- Alteração em massa (docs/regras-negocio.md §3). Tudo é conferido de novo no servidor, atividade por atividade. --}}
<section class="cartao massa" aria-label="Alteração em massa">
    <div class="cartao-topo">
        <h2>Alterar em massa</h2>
        <x-ajuda titulo="Alteração em massa">
            <ul>
                <li>Passos: escolher o serviço, as empresas e o que alterar → conferir → aplicar. Máximo de {{ AlteracaoEmMassa::LIMITE }} atividades por lote.</li>
                <li>Cada atividade segue as mesmas regras da edição individual; a recusa de uma não desfaz as outras. As etapas são aplicadas primeiro, depois o status.</li>
                <li>“Não aplicável”, desfazer conclusão e troca de responsável: só na edição individual.</li>
                <li>Concluir: em revisão interna sem “Revisado”, ou de empresa com auditor sem “Auditado”, a atividade é recusada.</li>
                <li>Revisão interna: na folha, atividade com a etapa de entrega marcada é recusada; nos demais serviços, a sem a etapa de entrega.</li>
                <li>Aguardando documentação: atividade que ficar sem pendências é recusada.</li>
                <li>Serviço com etapas por tipo de folha: cada atividade recebe só as do seu tipo.</li>
                <li>O motivo da suspensão vale para o lote e fica no histórico (sem nome de funcionário nem dado de saúde). Das pendências e observações, o histórico guarda só que o campo mudou.</li>
                <li>Não registre senhas, logins de portais nem dados de saúde.</li>
            </ul>
        </x-ajuda>
        <span class="suave">
            @if ($massaPasso === 'selecao') 1. Seleção
            @elseif ($massaPasso === 'confirmacao') 2. Confirmação
            @else 3. Resultado
            @endif
        </span>
        <span class="direita"><button type="button" class="secundario pequeno-btn" wire:click="sairMassa">Sair do modo em massa</button></span>
    </div>

    @if ($massaErro)<div class="aviso erro" role="alert">{{ $massaErro }}</div>@endif

    @if ($massaPasso === 'selecao')
        <label for="massaServico" style="margin-top:0">Serviço</label>
        <select id="massaServico" wire:model.live="massaServico">
            <option value="">Escolha o serviço…</option>
            @foreach ($massa['servicos'] as $s)<option value="{{ $s->codigo }}">{{ $s->nome }}</option>@endforeach
        </select>

        @if ($massaServico !== '')
            <div class="colunas">
                <div>
                    <h3>Empresas <small class="suave">({{ count($massaAtividades) }} com os filtros da tela · <span x-text="$wire.massaSelecionadas.length">{{ count($massaSelecionadas) }}</span> marcada(s))</small></h3>
                    <div class="acoes">
                        <button type="button" class="secundario pequeno-btn" wire:click="marcarTodasMassa">Marcar todas do filtro</button>
                        <button type="button" class="secundario pequeno-btn" wire:click="desmarcarTodasMassa">Desmarcar todas</button>
                    </div>
                    @if ($massaAviso)<div class="aviso info" role="status">{{ $massaAviso }}</div>@endif
                    @if ($massaAtividades === [])
                        <div class="vazio">Nenhuma atividade deste serviço com os filtros atuais.</div>
                    @else
                        <div class="escolha">
                            @foreach ($massaAtividades as $a)
                                <label class="opcao" wire:key="massa-ativ-{{ $a['id'] }}">
                                    <input type="checkbox" value="{{ $a['id'] }}" wire:model="massaSelecionadas">
                                    <span><span class="cod">{{ $a['codigo'] }}</span> {{ $a['razao_social'] }}
                                        <small class="suave">{{ $a['tipo_folha'] }} · {{ Situacao::rotulo($a['status']) }}</small></span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div>
                    <h3>O que alterar</h3>
                    <label for="massaStatus" style="margin-top:0">Status</label>
                    <select id="massaStatus" wire:model.live="massaStatus">
                        <option value="">Não alterar</option>
                        @foreach (AlteracaoEmMassa::STATUS as $st)<option value="{{ $st }}">{{ Situacao::rotulo($st) }}</option>@endforeach
                    </select>

                    @if ($massaStatus === 'concluida')
                        <div class="bloco">
                            <label for="massaDataConclusao">Data de conclusão</label>
                            <input id="massaDataConclusao" type="date" wire:model="massaDataConclusao" max="{{ now()->toDateString() }}">
                            <label class="opcao"><input type="checkbox" wire:model="massaEntregaConfirmada"> Confirmo que a entrega/transmissão foi feita em todas as empresas marcadas</label>
                        </div>
                    @endif
                    @if ($massaStatus === 'suspensa')
                        <label for="massaMotivo">Motivo da suspensão</label>
                        <input id="massaMotivo" type="text" wire:model="massaMotivo" maxlength="2000">
                    @endif

                    @if ($massa['grupos']->isNotEmpty())
                        <h3>Etapas</h3>
                        @foreach ($massa['grupos'] as $grupo => $etapas)
                            <div class="bloco" wire:key="massa-grupo-{{ $massaServico }}-{{ $loop->index }}">
                                @if ($massa['porTipo'])<strong>{{ $grupo }}</strong>@endif
                                @foreach ($etapas as $etapa)
                                    <div class="etapa-massa" wire:key="massa-etapa-{{ $etapa->id }}">
                                        <span>{{ $etapa->descricao }}@if ($etapa->indica_entrega) <span class="suave">(entrega)</span>@endif</span>
                                        <select aria-label="{{ $etapa->descricao }}" wire:model="massaEtapas.{{ $etapa->id }}">
                                            <option value="">Não alterar</option>
                                            <option value="marcar">Marcar</option>
                                            <option value="desmarcar">Desmarcar</option>
                                        </select>
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    @endif

                    <h3>Anotações</h3>
                    @foreach (['Pendencias' => 'Pendências', 'Observacoes' => 'Observações'] as $campo => $rotulo)
                        <label for="massa{{ $campo }}Modo">{{ $rotulo }}</label>
                        <select id="massa{{ $campo }}Modo" wire:model.live="massa{{ $campo }}Modo">
                            @foreach ($modos as $valor => $texto)<option value="{{ $valor }}">{{ $texto }}</option>@endforeach
                        </select>
                        @if (($campo === 'Pendencias' ? $massaPendenciasModo : $massaObservacoesModo) !== AlteracaoEmMassa::NAO_ALTERAR)
                            <textarea id="massa{{ $campo }}" rows="2" wire:model="massa{{ $campo }}" maxlength="2000"
                                aria-label="{{ $rotulo }}"></textarea>
                        @endif
                    @endforeach

                    <div class="acoes" style="margin-top:12px">
                        <button type="button" wire:click="revisarMassa" wire:loading.attr="disabled" wire:target="revisarMassa">Revisar alteração</button>
                    </div>
                </div>
            </div>
        @endif

    @elseif ($massaPasso === 'confirmacao')
        @php $empresasLote = $massaConfirmacao['empresas']; $semEntrega = $massaConfirmacao['semEntrega']; $semRevisado = $massaConfirmacao['semRevisado'] ?? []; $semAuditoria = $massaConfirmacao['semAuditoria'] ?? []; @endphp
        <p><strong>{{ count($empresasLote) }} atividade(s)</strong> de <strong>{{ $massa['nomeServico'] }}</strong> — competência {{ $competencia->rotulo() }}.</p>
        <ul class="resumo-massa">
            @if ($massaStatus !== '')
                <li>Status → <strong>{{ Situacao::rotulo($massaStatus) }}</strong>
                    @if ($massaStatus === 'concluida') (conclusão {{ \Illuminate\Support\Carbon::parse($massaDataConclusao)->format('d/m/Y') }}, entrega confirmada)@endif
                    @if ($massaStatus === 'suspensa') (motivo: {{ $massaMotivo }})@endif
                </li>
            @endif
            @foreach ($acoesEtapa as $etapaId => $acao)
                <li>Etapa “{{ $descricaoEtapa[$etapaId]->descricao ?? '?' }}”{{ ($descricaoEtapa[$etapaId]->tipo_folha ?? null) ? ' ('.$descricaoEtapa[$etapaId]->tipo_folha.')' : '' }} → {{ $acao === 'marcar' ? 'marcar' : 'desmarcar' }}</li>
            @endforeach
            @foreach (['pendências' => [$massaPendenciasModo, $massaPendencias], 'observações' => [$massaObservacoesModo, $massaObservacoes]] as $rotulo => [$modo, $texto])
                @if ($modo === AlteracaoEmMassa::SUBSTITUIR && trim((string) $texto) === '')
                    <li><strong>Apagar as {{ $rotulo }} atuais</strong> de todas as atividades marcadas</li>
                @elseif ($modo !== AlteracaoEmMassa::NAO_ALTERAR)
                    <li>{{ ucfirst($rotulo) }}: {{ mb_strtolower($modos[$modo]) }}</li>
                @endif
            @endforeach
        </ul>

        @if ($semEntrega !== [])
            @if ($massa['gerente'])
                <div class="aviso atencao">
                    {{ count($semEntrega) }} atividade(s) ficariam concluídas sem a etapa de entrega marcada:
                    @foreach ($semEntrega as $l){{ $l['codigo'] }} ({{ $l['etapa'] }}){{ $loop->last ? '.' : ', ' }}@endforeach
                </div>
                <label class="opcao"><input type="checkbox" wire:model="massaSemEtapaEntrega"> Concluir mesmo sem a etapa de entrega (fica no histórico de cada uma). Sem esta confirmação, essas atividades são recusadas.</label>
            @else
                <div class="aviso atencao">
                    {{ count($semEntrega) }} atividade(s) serão recusadas por não terem a etapa de entrega marcada (só a gerência conclui sem ela):
                    @foreach ($semEntrega as $l){{ $l['codigo'] }} ({{ $l['etapa'] }}){{ $loop->last ? '.' : ', ' }}@endforeach
                </div>
            @endif
        @endif

        @if ($semRevisado !== [])
            <div class="aviso atencao">
                {{ count($semRevisado) }} atividade(s) em revisão interna sem “Revisado” marcado serão recusadas (marque “Revisado” antes de concluir):
                @foreach ($semRevisado as $l){{ $l['codigo'] }}{{ $loop->last ? '.' : ', ' }}@endforeach
            </div>
        @endif

        @if ($semAuditoria !== [])
            <div class="aviso atencao">
                {{ count($semAuditoria) }} atividade(s) de empresa com auditoria ainda sem “Auditado” serão recusadas (só concluem pela revisão interna, com “Revisado” e “Auditado”):
                @foreach ($semAuditoria as $l){{ $l['codigo'] }}{{ $loop->last ? '.' : ', ' }}@endforeach
            </div>
        @endif

        <h3>Empresas</h3>
        <ul class="lista">
            @foreach ($empresasLote as $e)<li>{{ $e['codigo'] }} — {{ $e['razao_social'] }}</li>@endforeach
        </ul>

        <div class="acoes">
            <button type="button" class="secundario" wire:click="voltarMassa" wire:loading.attr="disabled" wire:target="aplicarMassa">Voltar e ajustar</button>
            <button type="button" wire:click="aplicarMassa" wire:loading.attr="disabled" wire:target="aplicarMassa">
                <span wire:loading.remove wire:target="aplicarMassa">Aplicar em {{ count($empresasLote) }} atividade(s)</span>
                <span wire:loading wire:target="aplicarMassa">Aplicando…</span>
            </button>
        </div>

    @elseif ($massaPasso === 'resultado' && $massaResultado)
        <div class="aviso {{ $massaResultado['recusadas'] === [] ? 'ok' : 'atencao' }}" role="status">
            {{ count($massaResultado['aplicadas']) }} aplicada(s) · {{ count($massaResultado['semAlteracao']) }} sem alteração · {{ count($massaResultado['recusadas']) }} recusada(s).
        </div>
        @if ($massaResultado['recusadas'] !== [])
            <h3>Recusadas</h3>
            <ul class="lista">
                @foreach ($massaResultado['recusadas'] as $l)<li><strong>{{ $l['codigo'] }} — {{ $l['razao_social'] }}</strong>: {{ $l['motivo'] }}</li>@endforeach
            </ul>
        @endif
        @if ($massaResultado['aplicadas'] !== [])
            <h3>Aplicadas</h3>
            <ul class="lista">
                @foreach ($massaResultado['aplicadas'] as $l)<li>{{ $l['codigo'] }} — {{ $l['razao_social'] }}</li>@endforeach
            </ul>
        @endif
        @if ($massaResultado['semAlteracao'] !== [])
            <h3>Sem alteração</h3>
            <ul class="lista">
                @foreach ($massaResultado['semAlteracao'] as $l)<li>{{ $l['codigo'] }} — {{ $l['razao_social'] }}</li>@endforeach
            </ul>
        @endif
        <div class="acoes">
            <button type="button" class="secundario" wire:click="sairMassa">Sair do modo em massa</button>
            <button type="button" wire:click="novaMassa">Novo lote</button>
        </div>
    @endif
</section>
