@php
    use App\Domain\Acessorias\AlertaConferencia;
    use App\Domain\Acessorias\ConsultaAcessorias;
    use App\Domain\Acessorias\MotivoVerificar;
    use App\Domain\Acessorias\SituacaoConferencia;
    use App\Domain\Prazos\Situacao;
    use App\Support\Documento;
    $data = fn ($d) => $d ? $d->format('d/m/Y') : '—';
    // Cores reaproveitadas das classes de status existentes (estilos.blade.php).
    $corSituacao = [
        SituacaoConferencia::EM_DIA => 's-concluida',
        SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP => 's-em_andamento',
        SituacaoConferencia::CONCLUIDO_SEM_ENVIO => 's-aguardando_documentacao',
        SituacaoConferencia::ABERTO_NOS_DOIS => 's-pendente',
        SituacaoConferencia::APLICABILIDADE_DIFERENTE => 's-suspensa',
        SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS => 's-pendente',
        SituacaoConferencia::FORA_DA_CARTEIRA => 's-abertas',
        SituacaoConferencia::VERIFICAR => 's-aguardando_documentacao',
    ];
    $corAlerta = [
        AlertaConferencia::ACS_ATRASADA => 's-aguardando_documentacao',
        AlertaConferencia::GUIA_NAO_LIDA => 's-aguardando_documentacao',
        AlertaConferencia::DATA_CONCLUSAO_DIFERENTE => 's-pendente',
    ];
    $consultaRotulo = [
        ConsultaAcessorias::OK => 'Nenhuma entrega',
        ConsultaAcessorias::SEM_DADOS => 'Sem dados no Acessórias',
        ConsultaAcessorias::ERRO => 'Erro na consulta',
        ConsultaAcessorias::NAO_CONSULTADA => 'Não consultada',
    ];
    $refAtual = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $competencia);
    $naLista = $competencias->contains(fn ($c) => $c->referencia->format('Y-m') === $competencia);
@endphp
<div @if ($acompanhar) wire:poll.{{ \App\Livewire\ConferenciaAcessorias::INTERVALO_POLL }}s @endif>
    <div class="cabecalho">
        <h1>Conferência com o Acessórias</h1>
        <x-ajuda titulo="Conferência com o Acessórias">
            <ul>
                <li>Compara o que está no Acessórias com as rotinas do DP (folha, FGTS e INSS).</li>
                <li>Somente leitura nos dois lados: a conferência não conclui nem altera nada. Quem corrige é a pessoa, em Rotinas.</li>
                <li>O prazo de referência é sempre o interno; o do Acessórias aparece só como informação.</li>
                <li>Durante a atualização, a tela se atualiza sozinha.</li>
                <li>“Fora da sua carteira”: só o responsável, o analista da empresa ou a gerência abrem a atividade.</li>
            </ul>
        </x-ajuda>
        <select aria-label="Competência" wire:model.live="competencia">
            @if (! $emEntregaNaLista && $competencia !== $emEntrega)
                <option value="{{ $emEntrega }}">Competência {{ \Illuminate\Support\Carbon::parse($emEntrega.'-01')->format('m/Y') }} (em entrega)</option>
            @endif
            @unless ($naLista)
                <option value="{{ $competencia }}">Competência {{ $refAtual->format('m/Y') }}{{ $competencia === $emEntrega ? ' (em entrega)' : '' }} (sem registros no DP)</option>
            @endunless
            @foreach ($competencias as $c)
                <option value="{{ $c->referencia->format('Y-m') }}">Competência {{ $c->referencia->format('m/Y') }}{{ $c->referencia->format('Y-m') === $emEntrega ? ' (em entrega)' : '' }}{{ $c->status === 'fechada' ? ' (fechada)' : '' }}</option>
            @endforeach
        </select>
        {{-- Ligado à mesma propriedade do select: trocar a competência num atualiza o outro (só envia ao sair do campo). --}}
        <input type="month" aria-label="Outra competência" title="Digite outra competência (mês/ano)"
            wire:model.change.live="competencia" style="max-width:170px">
        <div class="direita">
            @if ($podeAtualizar)
                <button type="button" wire:click="atualizar" wire:loading.attr="disabled" @disabled($emAndamento)>Atualizar agora</button>
            @endif
        </div>
    </div>

    @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
    @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif

    @if ($conferencia->competenciaFechada)
        <div class="aviso atencao">Competência {{ $refAtual->format('m/Y') }} fechada: a conferência continua disponível, somente leitura.</div>
    @elseif (! $conferencia->competenciaExiste)
        <div class="aviso info">Competência {{ $refAtual->format('m/Y') }} ainda não foi aberta no DP: a tela mostra só o que houver no Acessórias.</div>
    @endif

    {{-- Última sincronização --}}
    @if ($sinc === null)
        <div class="aviso atencao" role="status">Ainda não consultado no Acessórias.</div>
    @else
        <div class="aviso {{ ['concluida' => 'info', 'falhou' => 'erro', 'em_andamento' => 'atencao'][$sinc['situacao']] ?? 'info' }}" role="status">
            <strong>Última atualização:</strong> {{ $sinc['iniciada'] }}
            · {{ $sinc['origem'] }}
            · <span class="selo {{ ['concluida' => 's-concluida', 'falhou' => 's-em_atraso', 'em_andamento' => 's-em_andamento'][$sinc['situacao']] ?? '' }}">{{ $sinc['rotulo'] }}</span>
            @if ($sinc['concluida'])· terminou {{ $sinc['concluida'] }}@endif
            @if ($sinc['situacao'] !== 'em_andamento')
                · {{ $sinc['empresas'] }} empresa(s) consultada(s), {{ $sinc['entregas'] }} entrega(s) lida(s){{ $sinc['erros'] > 0 ? ", {$sinc['erros']} erro(s)" : '' }}
            @endif
            @if ($sinc['interrompida'])
                <small>Está em andamento há mais de {{ \App\Domain\Acessorias\SincronizarConferencia::LIMITE_EM_ANDAMENTO_MINUTOS / 60 }} horas: parece interrompida; a próxima atualização a encerra.</small>
            @endif
            @if ($sinc['mensagem_erro'])
                <small>Mensagem técnica: {{ $sinc['mensagem_erro'] }}</small>
            @endif
        </div>
    @endif
    @if ($naFila && ! $emAndamento)
        @if ($filaParada)
            <div class="aviso atencao pequeno" role="status">A atualização ainda não começou (fila parada?) — avise o suporte. Pedida em {{ $naFila->format('d/m/Y H:i') }}.</div>
        @else
            <div class="aviso info pequeno" role="status">Atualização na fila desde {{ $naFila->format('H:i') }}; deve começar em instantes.</div>
        @endif
    @endif

    {{-- Contadores (respeitam serviço e analista); clicar filtra a tabela. --}}
    <div class="totais">
        @foreach (SituacaoConferencia::ROTULOS as $s => $rotulo)
            <button type="button" class="total {{ $corSituacao[$s] ?? '' }} {{ $situacao === $s ? 'ativo' : '' }}" wire:click="filtrarSituacao('{{ $s }}')">
                <b>{{ $porSituacao[$s] ?? 0 }}</b>{{ $rotulo }}
            </button>
        @endforeach
    </div>
    <div class="totais">
        @foreach (AlertaConferencia::ROTULOS as $a => $rotulo)
            <button type="button" class="total {{ $corAlerta[$a] ?? '' }} {{ $alerta === $a ? 'ativo' : '' }}" wire:click="filtrarAlerta('{{ $a }}')">
                <b>{{ $porAlerta[$a] ?? 0 }}</b>{{ $rotulo }}
            </button>
        @endforeach
    </div>

    <div class="filtros">
        <select aria-label="Serviço" wire:model.live="servico">
            <option value="">Todos os serviços</option>
            @foreach ($servicos as $codigo => $nome)<option value="{{ $codigo }}">{{ $nome }}</option>@endforeach
        </select>
        <select aria-label="Situação" wire:model.live="situacao">
            <option value="">Todas as situações</option>
            @foreach (SituacaoConferencia::ROTULOS as $valor => $rotulo)<option value="{{ $valor }}">{{ $rotulo }}</option>@endforeach
        </select>
        <select aria-label="Alerta" wire:model.live="alerta">
            <option value="">Todos os alertas</option>
            @foreach (AlertaConferencia::ROTULOS as $valor => $rotulo)<option value="{{ $valor }}">{{ $rotulo }}</option>@endforeach
        </select>
        <select aria-label="Analista" wire:model.live="analista">
            <option value="">Todos os analistas</option>
            @foreach ($analistas as $u)<option value="{{ $u->id }}">{{ $u->nome }}</option>@endforeach
        </select>
        <button type="button" class="secundario" wire:click="limparFiltros">Limpar filtros</button>
    </div>

    <section class="cartao tabela">
        <div class="contagem">
            <span>{{ $total }} linha(s){{ $paginas > 1 ? " · página {$paginaAtual} de {$paginas}" : '' }}</span>
            @if ($paginas > 1)
                <span class="direita">
                    <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual - 1 }})" @disabled($paginaAtual <= 1)>‹ Anterior</button>
                    <button type="button" class="secundario pequeno-btn" wire:click="irParaPagina({{ $paginaAtual + 1 }})" @disabled($paginaAtual >= $paginas)>Próxima ›</button>
                </span>
            @endif
        </div>
        @if ($linhas === [])
            <div class="vazio">Nenhuma linha com esses filtros.</div>
        @else
            <div class="rolagem alta">
                <table class="conferencia">
                    <thead>
                        <tr class="grupos">
                            <th colspan="8" class="grupo-dp">[DP] Logic DP</th>
                            <th colspan="6" class="grupo-acs">[Acessórias] informativo</th>
                            <th colspan="2" class="grupo-conf">Conferência</th>
                        </tr>
                        <tr>
                            <th class="grupo-dp">Código</th><th>Empresa</th><th>Analista</th><th>Serviço</th><th>Status</th>
                            <th>Prazo interno</th><th>Em atraso</th><th>Concluída em</th>
                            <th class="grupo-acs">Status</th><th>Prazo técnico</th><th>Atraso a partir de</th><th>Enviado em</th><th>Guia lida</th><th>Visualização</th>
                            <th class="grupo-conf">Situação</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($linhas as $l)
                            <tr wire:key="linha-{{ $l->empresaId }}-{{ $l->servico }}">
                                <td class="grupo-dp">{{ $l->codigo }}</td>
                                <td>
                                    <span class="nome-empresa" title="{{ $l->razaoSocial }}">{{ $l->razaoSocial }}</span>
                                    @if ($verDocumento)<small class="suave">{{ $l->documento ? Documento::formatar($l->documento) : 'sem CNPJ/CPF' }}</small>@endif
                                </td>
                                <td>{{ $l->analistaNome ?? '—' }}</td>
                                <td>{{ $servicos[$l->servico] ?? $l->servico }}</td>
                                @if ($l->registroId === null)
                                    <td colspan="4"><small class="suave">Sem registro no DP nesta competência</small></td>
                                @else
                                    <td><span class="selo s-{{ $l->status }}">{{ Situacao::rotulo($l->status) }}</span></td>
                                    <td>{{ $data($l->prazo) }}</td>
                                    <td>@if ($l->emAtraso)<span class="selo s-em_atraso">{{ Situacao::rotulo(Situacao::EM_ATRASO) }}</span>@else<span class="suave">—</span>@endif</td>
                                    <td>{{ $data($l->dataConclusao) }}</td>
                                @endif

                                @if ($l->entregas === [])
                                    <td class="grupo-acs" colspan="6"><small class="suave">{{ $consultaRotulo[$l->consulta] ?? $l->consulta }}</small></td>
                                @else
                                    <td class="grupo-acs">@foreach ($l->entregas as $e)<small>{{ $e->statusAcs }}</small>@endforeach</td>
                                    <td>@foreach ($l->entregas as $e)<small>{{ $data($e->prazoTecnico) }}</small>@endforeach</td>
                                    <td>@foreach ($l->entregas as $e)<small>{{ $data($e->atrasoAPartir) }}</small>@endforeach</td>
                                    <td>@foreach ($l->entregas as $e)<small>{{ $data($e->enviadoEm) }}</small>@endforeach</td>
                                    <td>@foreach ($l->entregas as $e)<small>{{ $e->guiaLida ? 'Sim' : 'Não' }}</small>@endforeach</td>
                                    <td class="visualizacao">
                                        @foreach ($l->entregas as $i => $e)
                                            @php $tempo = $e->linhaDoTempo(); @endphp
                                            <div class="entrega-acs" x-data="{ aberta: false }" wire:key="vis-{{ $l->empresaId }}-{{ $l->servico }}-{{ $i }}">
                                                <small>{{ $e->visualizacao() }}</small>
                                                @if ($e->envio())<small class="suave">{{ $e->envio() }}</small>@endif
                                                @if ($e->entreguePor())<small class="suave">{{ $e->entreguePor() }}</small>@endif
                                                @if ($tempo !== [])
                                                    <button type="button" class="secundario pequeno-btn" x-on:click="aberta = ! aberta" x-bind:aria-expanded="aberta">
                                                        <span x-text="aberta ? 'Ocultar linha do tempo' : 'Linha do tempo ({{ count($tempo) }})'">Linha do tempo ({{ count($tempo) }})</span>
                                                    </button>
                                                    <ol class="linha-do-tempo" x-show="aberta" x-cloak>
                                                        @foreach ($tempo as $ev)
                                                            <li>
                                                                <time>{{ $ev['quando'] }}</time> · {{ $ev['tipo'] }}{{ $ev['dePara'] ? ': '.$ev['dePara'] : '' }}{{ $ev['canal'] ? ' · canal: '.$ev['canal'] : '' }}{{ $ev['anexo'] !== null ? ' · anexo: '.$ev['anexo'] : '' }}
                                                            </li>
                                                        @endforeach
                                                    </ol>
                                                @endif
                                            </div>
                                        @endforeach
                                    </td>
                                @endif

                                <td class="grupo-conf">
                                    <span class="selo {{ $corSituacao[$l->situacao()] ?? '' }}">{{ $l->resultado->rotulo() }}</span>
                                    @foreach ($l->resultado->alertas as $a)
                                        <span class="selo {{ $corAlerta[$a] ?? '' }}">{{ AlertaConferencia::rotulo($a) }}</span>
                                    @endforeach
                                    @foreach ($l->resultado->motivos as $m)
                                        <small class="suave">{{ MotivoVerificar::rotulo($m) }}</small>
                                    @endforeach
                                </td>
                                <td class="acoes-linha">
                                    @if ($competenciaId && $l->registroId)
                                        @if (isset($abriveis[$l->registroId]))
                                            <a class="botao secundario pequeno-btn" href="{{ route('rotinas', ['competencia' => $competenciaId, 'atividade' => $l->registroId]) }}">Abrir em Rotinas</a>
                                        @else
                                            <small class="suave" title="Atividade fora da sua carteira: só o responsável, o analista da empresa ou a gerência abrem.">fora da sua carteira</small>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
