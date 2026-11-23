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
            @unless (auth()->user()->deve_trocar_senha)
            <nav><a href="{{ route('painel.atual') }}">Painel</a> · <a href="{{ route('rotinas.atual') }}">Rotinas</a> · <a href="{{ route('cronograma.atual') }}">Cronograma</a> · <a href="{{ route('solicitacoes') }}">Solicitações</a> · <a href="{{ route('onvio') }}">Onvio</a> · <a href="{{ route('competencias') }}">Competências</a></nav>
            <livewire:sino-onvio />
            @endunless
            <form method="POST" action="{{ route('logout') }}" class="sair">
                @csrf
                <a href="{{ route('senha') }}" title="Minha senha">{{ auth()->user()->nome }}</a><span>· {{ auth()->user()->papel }}</span>
                <button type="submit" class="link">Sair</button>
            </form>
        @endauth
    </header>
    <main>
        @if (session('status'))<div class="aviso ok" role="status">{{ session('status') }}</div>@endif
        {{ $slot ?? '' }}
        @yield('conteudo')
    </main>
</body>
</html>
