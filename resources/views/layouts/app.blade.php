@php
    $usuario = auth()->user();
    $navegacao = $usuario && ! $usuario->deve_trocar_senha;
    $abas = [
        ['Painel', 'painel.atual', 'painel*'],
        ['Rotinas', 'rotinas.atual', 'rotinas*'],
        ['Cronograma', 'cronograma.atual', 'cronograma*'],
        ['Solicitações', 'solicitacoes', 'solicitacoes'],
        ['Onvio', 'onvio', 'onvio'],
        ['Acessórias', 'acessorias', 'acessorias'],
        ['Clientes', 'clientes', 'clientes'],
        ['Competências', 'competencias', 'competencias'],
    ];
    if ($usuario?->ativo && $usuario->isGerente()) {
        $abas[] = ['Equipe', 'equipe', 'equipe'];
    }
    $papeis = ['gerente' => 'Gerente', 'colaborador' => 'Colaborador', 'visualizador' => 'Visualizador'];
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Logic DP' }}</title>
    @include('layouts.estilos')
</head>
<body class="{{ $usuario ? '' : 'entrada' }}">
    @auth
        <header class="topo">
            <div class="topo-in">
                <a class="marca" href="{{ $navegacao ? route('painel.atual') : route('senha') }}">
                    <img src="{{ asset('img/logo-logic-branca.png') }}" alt="Logic" width="126" height="28">
                    <span>Departamento Pessoal</span>
                </a>
                <div class="topo-dir">
                    @if ($navegacao)
                        <livewire:sino-onvio />
                    @endif
                    <details class="menu">
                        <summary aria-label="Menu do usuário">
                            <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($usuario->nome, 0, 1)) }}</span>
                            <span class="usuario-nome">{{ $usuario->nome }}<small>{{ $papeis[$usuario->papel] ?? $usuario->papel }}</small></span>
                        </summary>
                        <div class="menu-lista">
                            <div class="titulo">{{ $usuario->nome }}<small class="suave">{{ $usuario->email }}</small></div>
                            <a href="{{ route('senha') }}">Minha senha</a>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="item">Sair</button>
                            </form>
                        </div>
                    </details>
                </div>
            </div>
        </header>
        @if ($navegacao)
            <nav class="abas" aria-label="Telas">
                <div class="abas-in">
                    @foreach ($abas as [$rotulo, $rota, $padrao])
                        <a href="{{ route($rota) }}" class="{{ request()->routeIs($padrao) ? 'ativa' : '' }}"
                            @if (request()->routeIs($padrao)) aria-current="page" @endif>{{ $rotulo }}</a>
                    @endforeach
                </div>
            </nav>
        @endif
    @endauth
    <main>
        @if (session('status'))<div class="aviso ok" role="status">{{ session('status') }}</div>@endif
        {{ $slot ?? '' }}
        @yield('conteudo')
    </main>
    <script>
        // Fecha os menus do topo ao clicar fora deles.
        document.addEventListener('click', function (e) {
            document.querySelectorAll('details.menu[open]').forEach(function (d) { if (! d.contains(e.target)) d.removeAttribute('open'); });
        });
    </script>
</body>
</html>
