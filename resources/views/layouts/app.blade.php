<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Logic DP' }}</title>
    @include('layouts.estilos')
</head>
<body>
    <header class="topo">
        <strong>Logic DP</strong>
        @auth
            <nav><a href="{{ route('painel.atual') }}">Painel</a> · <a href="{{ route('rotinas.atual') }}">Rotinas</a> · <a href="{{ route('cronograma.atual') }}">Cronograma</a> · <a href="{{ route('solicitacoes') }}">Solicitações</a> · <a href="{{ route('onvio') }}">Onvio</a> · <a href="{{ route('competencias') }}">Competências</a></nav>
            <livewire:sino-onvio />
            <form method="POST" action="{{ route('logout') }}" class="sair">
                @csrf
                <span>{{ auth()->user()->nome }} · {{ auth()->user()->papel }}</span>
                <button type="submit" class="link">Sair</button>
            </form>
        @endauth
    </header>
    <main>
        {{ $slot ?? '' }}
        @yield('conteudo')
    </main>
</body>
</html>
