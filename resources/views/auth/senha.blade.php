@extends('layouts.app', ['title' => 'Minha senha — Logic DP'])

@section('conteudo')
    <div class="cartao login">
        <h1>Minha senha</h1>
        @if ($obrigatoria)
            <div class="aviso atencao">Você entrou com uma senha provisória. Defina a sua para continuar.</div>
        @endif
        <form method="POST" action="{{ route('senha.salvar') }}">
            @csrf
            @method('PUT')
            <div class="campo">
                <label for="senha_atual">Senha atual</label>
                <input id="senha_atual" type="password" name="senha_atual" required autocomplete="current-password" autofocus>
                @error('senha_atual')<div class="erro-campo">{{ $message }}</div>@enderror
            </div>
            <div class="campo">
                <label for="senha">Nova senha</label>
                <input id="senha" type="password" name="senha" required autocomplete="new-password" minlength="{{ \App\Domain\Equipe\Senha::MINIMO }}">
                <small class="suave">Pelo menos {{ \App\Domain\Equipe\Senha::MINIMO }} caracteres, com letras e números.</small>
                @error('senha')<div class="erro-campo">{{ $message }}</div>@enderror
            </div>
            <div class="campo">
                <label for="senha_confirmation">Repita a nova senha</label>
                <input id="senha_confirmation" type="password" name="senha_confirmation" required autocomplete="new-password">
            </div>
            <button type="submit">Salvar</button>
        </form>
    </div>
@endsection
