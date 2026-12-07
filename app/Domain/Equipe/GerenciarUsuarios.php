<?php

namespace App\Domain\Equipe;

use App\Domain\Rotinas\Visibilidade;
use App\Models\Historico;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Cadastro da equipe (comando dp:usuario no servidor). Toda alteração gera histórico (entidade "usuario"),
 * com o gerente responsável como autor ($autor) e nunca com senha. Sem autor só na criação do 1º gerente.
 */
class GerenciarUsuarios
{
    /**
     * @return array{0: User, 1: string} usuário e senha provisória (mostrar uma única vez)
     */
    public function criar(string $nome, string $email, string $papel, bool $analista, ?User $autor = null): array
    {
        $nome = trim($nome);
        $email = mb_strtolower(trim($email));
        $this->validar($nome, $email, $papel);
        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw new DomainException("Já existe usuário com o e-mail {$email}.");
        }

        $senha = Senha::provisoria();
        $u = DB::transaction(function () use ($nome, $email, $papel, $analista, $senha, $autor) {
            $u = User::query()->create(['nome' => $nome, 'email' => $email, 'papel' => $papel, 'analista' => $analista,
                'ativo' => true, 'password' => $senha, 'deve_trocar_senha' => true]);
            Historico::registrar('usuario', $u->id, 'criacao', null, ['nome' => $nome, 'email' => $email, 'papel' => $papel, 'analista' => $analista], $autor?->id);

            return $u;
        });

        return [$u, $senha];
    }

    /**
     * @param  array{nome?: string, email?: string, papel?: string, analista?: bool, ativo?: bool}  $dados
     * @return array<string, array{0: mixed, 1: mixed}> campos alterados
     */
    public function alterar(User $u, array $dados, ?User $autor = null): array
    {
        $novo = [
            'nome' => trim($dados['nome'] ?? $u->nome),
            'email' => mb_strtolower(trim($dados['email'] ?? $u->email)),
            'papel' => $dados['papel'] ?? $u->papel,
            'analista' => $dados['analista'] ?? $u->analista,
            'ativo' => $dados['ativo'] ?? $u->ativo,
        ];
        $this->validar($novo['nome'], $novo['email'], $novo['papel']);
        if ($novo['email'] !== $u->email && User::query()->whereRaw('lower(email) = ?', [$novo['email']])->whereKeyNot($u->id)->exists()) {
            throw new DomainException("Já existe usuário com o e-mail {$novo['email']}.");
        }
        // Nunca deixar o sistema sem gerente ativo.
        if ($u->isGerente() && $u->ativo && ($novo['papel'] !== User::PAPEL_GERENTE || ! $novo['ativo'])
            && User::query()->where('papel', User::PAPEL_GERENTE)->where('ativo', true)->whereKeyNot($u->id)->doesntExist()) {
            throw new DomainException('Este é o único gerente ativo: crie ou ative outro gerente antes.');
        }

        $mudou = [];
        foreach ($novo as $campo => $valor) {
            if ($valor !== $u->{$campo}) {
                $mudou[$campo] = [$u->{$campo}, $valor];
            }
        }
        if ($mudou === []) {
            return [];
        }

        DB::transaction(function () use ($u, $novo, $mudou, $autor) {
            $u->fill($novo)->save();
            if (isset($mudou['ativo']) && ! $novo['ativo']) {
                $this->encerrarSessoes($u);
            }
            Historico::registrar('usuario', $u->id, 'cadastro',
                array_map(fn ($m) => $m[0], $mudou), array_map(fn ($m) => $m[1], $mudou), $autor?->id);
        });
        Visibilidade::esquecer($u);   // o padrão de visibilidade depende do papel

        return $mudou;
    }

    /** Senha provisória (troca obrigatória no próximo acesso) e encerra as sessões abertas. */
    public function senhaProvisoria(User $u, ?User $autor = null): string
    {
        $senha = Senha::provisoria();
        DB::transaction(function () use ($u, $senha, $autor) {
            $u->forceFill(['password' => $senha, 'deve_trocar_senha' => true, 'remember_token' => null])->save();
            $this->encerrarSessoes($u);
            Historico::registrar('usuario', $u->id, 'senha_provisoria', null, ['deve_trocar_senha' => true], $autor?->id);
        });

        return $senha;
    }

    public function encerrarSessoes(User $u, ?string $manterSessao = null): void
    {
        DB::table('sessions')->where('user_id', $u->id)
            ->when($manterSessao, fn ($q) => $q->where('id', '<>', $manterSessao))->delete();
    }

    private function validar(string $nome, string $email, string $papel): void
    {
        if ($nome === '' || mb_strlen($nome) > 120) {
            throw new DomainException('Nome obrigatório (até 120 caracteres).');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180 || str_ends_with($email, '.invalid')) {
            throw new DomainException('E-mail inválido.');
        }
        if (! in_array($papel, [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR, User::PAPEL_VISUALIZADOR], true)) {
            throw new DomainException('Papel inválido: gerente, colaborador ou visualizador.');
        }
    }
}
