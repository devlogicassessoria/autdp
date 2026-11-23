<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Equipe\GerenciarUsuarios;
use App\Domain\Equipe\Senha;
use App\Http\Controllers\Controller;
use App\Models\Historico;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Minha senha": troca pelo próprio usuário (obrigatória depois de senha provisória).
 * Encerra as outras sessões dele.
 */
class SenhaController extends Controller
{
    public function edit(Request $request): View
    {
        return view('auth.senha', ['obrigatoria' => $request->user()->deve_trocar_senha]);
    }

    public function update(Request $request, GerenciarUsuarios $equipe): RedirectResponse
    {
        $u = $request->user();
        $dados = $request->validate([
            'senha_atual' => ['required', 'string'],
            'senha' => ['required', 'string', 'confirmed', Senha::regra()],
        ], [
            'senha_atual.required' => 'Informe a senha atual.',
            'senha.required' => 'Informe a nova senha.',
            'senha.confirmed' => 'A confirmação não confere.',
            'senha.min' => 'A nova senha precisa de pelo menos '.Senha::MINIMO.' caracteres.',
            'senha.letters' => 'A nova senha precisa ter letras.',
            'senha.numbers' => 'A nova senha precisa ter números.',
        ]);

        if (! Hash::check($dados['senha_atual'], $u->password)) {
            throw ValidationException::withMessages(['senha_atual' => 'Senha atual incorreta.']);
        }
        if (Hash::check($dados['senha'], $u->password)) {
            throw ValidationException::withMessages(['senha' => 'A nova senha precisa ser diferente da atual.']);
        }

        $u->forceFill(['password' => $dados['senha'], 'deve_trocar_senha' => false])->save();
        $request->session()->regenerate();
        $equipe->encerrarSessoes($u, $request->session()->getId());
        Historico::registrar('usuario', $u->id, 'senha_alterada', null, null, $u->id);

        return redirect()->route('rotinas.atual')->with('status', 'Senha alterada.');
    }
}
