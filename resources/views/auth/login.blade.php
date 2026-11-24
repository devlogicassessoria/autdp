@extends('layouts.app', ['title' => 'Entrar — Logic DP'])

@section('conteudo')
    <div class="cartao login">
        <img class="logo" src="{{ asset('img/logo-logic.png') }}" alt="Logic" width="198" height="44">
        <p class="sub">Departamento Pessoal</p>
        <h1>Entrar</h1>
        <form method="POST" action="{{ url('/login') }}">
            @csrf
            <div class="campo">
                <label for="email">E-mail</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                @error('email')<div class="erro-campo">{{ $message }}</div>@enderror
            </div>
            <div class="campo">
                <label for="password">Senha</label>
                <input id="password" type="password" name="password" required autocomplete="current-password">
                @error('password')<div class="erro-campo">{{ $message }}</div>@enderror
            </div>
            <div class="campo"><label><input type="checkbox" name="lembrar" value="1"> Manter conectado</label></div>
            <button type="submit">Entrar</button>
        </form>
    </div>
@endsection
