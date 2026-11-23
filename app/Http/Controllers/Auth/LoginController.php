<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate(
            ['email' => ['required', 'email'], 'password' => ['required', 'string']],
            ['email.required' => 'Informe o e-mail.', 'email.email' => 'E-mail inválido.', 'password.required' => 'Informe a senha.'],
        );

        $chave = Str::lower($dados['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($chave, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Muitas tentativas. Tente de novo em '.RateLimiter::availableIn($chave).' segundos.',
            ]);
        }

        // Usuário inativo (ex. analista importado ainda sem acesso) não entra.
        if (! Auth::attempt(['email' => $dados['email'], 'password' => $dados['password'], 'ativo' => true], $request->boolean('lembrar'))) {
            RateLimiter::hit($chave, 60);
            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos, ou usuário sem acesso.']);
        }

        RateLimiter::clear($chave);
        $request->session()->regenerate();

        return redirect()->intended(route('rotinas.atual'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
