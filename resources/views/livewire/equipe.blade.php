@php
    use App\Domain\Equipe\ConfigurarVisibilidade;
    use App\Domain\Rotinas\Visibilidade;
    $papeis = \App\Models\User::ROTULOS_PAPEL;
    $curtos = [Visibilidade::TODAS => 'Todas', Visibilidade::CARTEIRA => 'Carteira', Visibilidade::NENHUMA => 'Não vê'];
@endphp
<div>
    <div class="cabecalho">
        <h1>Equipe</h1>
        <x-ajuda titulo="Equipe — visibilidade nas Rotinas">
            <p>O que cada pessoa vê de cada serviço nas Rotinas, independente do cargo:</p>
            <ul>
                <li><strong>Todas</strong>: todas as empresas.</li>
                <li><strong>Carteira</strong>: só as atividades de que é responsável ou de empresas em que é a analista ou a auditora.</li>
                <li><strong>Não vê</strong>: o serviço some do quadro.</li>
            </ul>
            <p>Sem configuração vale o padrão do cargo (colaborador e auditor: carteira; visualizador: todas). O gerente vê sempre tudo.
                Ver não dá permissão de alterar: isso continua com o cargo.</p>
        </x-ajuda>
    </div>
    @if ($erro && ! $usuario)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif

    <section class="cartao tabela">
        <div class="rolagem">
            <table>
                <thead>
                    <tr>
                        <th>Nome</th><th>Cargo</th>
                        @foreach ($grupos as $g => $lista)<th>{{ $g }}</th>@endforeach
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($usuarios as $u)
                        <tr wire:key="usuario-{{ $u->id }}" class="{{ $u->ativo ? '' : 'inativo' }}">
                            <td>{{ $u->nome }}@unless ($u->ativo) <small class="suave">inativo</small>@endunless</td>
                            <td>{{ $papeis[$u->papel] ?? $u->papel }}</td>
                            @foreach ($grupos as $g => $lista)
                                @php [$escopo, $personalizado] = $resumos[$u->id][$g]; @endphp
                                <td>{{ $curtos[$escopo] ?? 'Misto' }}@if ($personalizado) <small class="suave" title="Configurado pela gerência">· personalizado</small>@endif</td>
                            @endforeach
                            <td class="acoes-linha">
                                @unless ($u->isGerente())
                                    <button type="button" class="secundario pequeno-btn" wire:click="abrir({{ $u->id }})">Configurar</button>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($usuario)
        @php $padrao = $curtos[Visibilidade::padraoDoPapel($usuario)]; @endphp
        <div class="sombra" wire:click="fecharPainel"></div>
        <aside class="painel" aria-label="Visibilidade de {{ $usuario->nome }}">
            <div class="painel-topo">
                <div>
                    <strong>{{ $usuario->nome }}</strong><br>
                    <span class="suave">{{ $papeis[$usuario->papel] ?? $usuario->papel }} · padrão do cargo: {{ $padrao }}</span>
                </div>
                <button type="button" class="fechar" wire:click="fecharPainel" aria-label="Fechar painel">✕</button>
            </div>
            <div class="painel-corpo">
                @if ($mensagem)<div class="aviso ok" role="status">{{ $mensagem }}</div>@endif
                @if ($erro)<div class="aviso erro" role="alert">{{ $erro }}</div>@endif

                <form wire:submit="salvar">
                    @foreach ($grupos as $g => $lista)
                        <fieldset class="grupo-visibilidade" wire:key="grupo-{{ $g }}">
                            <h2>{{ $g }}</h2>
                            <div class="aplicar-grupo">
                                <span class="suave">Aplicar ao grupo:</span>
                                <button type="button" class="secundario pequeno-btn" wire:click="aplicarAoGrupo(@js($g), 'todas')">Todas</button>
                                <button type="button" class="secundario pequeno-btn" wire:click="aplicarAoGrupo(@js($g), 'carteira')">Carteira</button>
                                <button type="button" class="secundario pequeno-btn" wire:click="aplicarAoGrupo(@js($g), 'nenhuma')">Não vê</button>
                                <button type="button" class="secundario pequeno-btn" wire:click="aplicarAoGrupo(@js($g), 'padrao')">Padrão</button>
                            </div>
                            @foreach ($lista as $s)
                                <div class="linha-visibilidade" wire:key="servico-{{ $s->codigo }}">
                                    <label for="v-{{ $s->codigo }}">{{ $s->nome }}</label>
                                    <select id="v-{{ $s->codigo }}" wire:model="escolhas.{{ $s->codigo }}">
                                        <option value="{{ ConfigurarVisibilidade::PADRAO }}">Padrão do cargo ({{ $padrao }})</option>
                                        @foreach (Visibilidade::ROTULOS as $valor => $rotulo)
                                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endforeach
                        </fieldset>
                    @endforeach

                    <div class="rodape">
                        <button type="button" class="secundario" wire:click="fecharPainel">Fechar</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="salvar">
                            <span wire:loading.remove wire:target="salvar">Salvar</span><span wire:loading wire:target="salvar">Salvando…</span>
                        </button>
                    </div>
                </form>

                @if ($historico->isNotEmpty())
                    <h2>Histórico</h2>
                    <ul class="historico">
                        @foreach ($historico as $h)
                            <li><small class="suave">{{ $h->ocorrido_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }} · {{ $h->quem ?? 'sistema' }}</small>
                                {{ collect($h->valor_novo)->map(fn ($e, $s) => ($nomes[$s] ?? $s).': '.($e === 'padrao' ? 'padrão do cargo' : ($curtos[$e] ?? $e)))->implode(' · ') }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </aside>
    @endif
</div>
