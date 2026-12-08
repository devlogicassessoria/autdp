<?php

namespace App\Console\Commands;

use App\Domain\Equipe\GerenciarUsuarios;
use App\Models\User;
use DomainException;
use Illuminate\Console\Command;

/**
 * Equipe (usuários reais) pelo servidor. Senha provisória é mostrada UMA vez e exige troca no 1º acesso.
 *   dp:usuario listar
 *   dp:usuario criar --nome="Ana" --email=ana@... --papel=colaborador [--nao-analista]
 *   dp:usuario alterar <id|email> [--nome=] [--email=] [--papel=] [--analista|--nao-analista] [--ativar|--desativar]
 *   dp:usuario senha <id|email>
 * Toda ação (menos listar) exige --por=<e-mail do gerente ativo responsável>, que vai como autor no histórico.
 * Exceção: criar o primeiro gerente, quando ainda não existe nenhum gerente ativo.
 */
class Usuario extends Command
{
    protected $signature = 'dp:usuario
        {acao : listar | criar | alterar | senha}
        {usuario? : id ou e-mail (alterar, senha)}
        {--nome=} {--email=} {--papel= : gerente | colaborador | auditor | visualizador}
        {--analista} {--nao-analista} {--ativar} {--desativar}
        {--por= : e-mail ou id do gerente ativo responsável pela alteração (auditoria)}';

    protected $description = 'Gerencia a equipe do Logic DP (criar, alterar, ativar/desativar, senha provisória)';

    public function handle(GerenciarUsuarios $equipe): int
    {
        try {
            $acao = $this->argument('acao');
            $autor = $acao === 'listar' ? null : $this->autor($acao);

            return match ($acao) {
                'listar' => $this->listar(),
                'criar' => $this->criar($equipe, $autor),
                'alterar' => $this->alterar($equipe, $autor),
                'senha' => $this->senha($equipe, $autor),
                default => $this->falhar('Ação inválida: use listar, criar, alterar ou senha.'),
            };
        } catch (DomainException $e) {
            return $this->falhar($e->getMessage());
        }
    }

    private function listar(): int
    {
        $this->table(['id', 'Nome', 'E-mail', 'Papel', 'Analista', 'Ativo', 'Trocar senha'],
            User::query()->orderBy('nome')->get()->map(fn (User $u) => [
                $u->id, $u->nome, $u->email, $u->papel, $u->analista ? 'sim' : 'não', $u->ativo ? 'sim' : 'não', $u->deve_trocar_senha ? 'sim' : '',
            ])->all());

        return self::SUCCESS;
    }

    /** Gerente ativo responsável (--por). Dispensado só para criar o 1º gerente. */
    private function autor(string $acao): ?User
    {
        $semGerente = User::query()->where('papel', User::PAPEL_GERENTE)->where('ativo', true)->doesntExist();
        $chave = (string) $this->option('por');
        if ($chave === '') {
            if ($acao === 'criar' && $semGerente && $this->option('papel') === User::PAPEL_GERENTE) {
                return null;
            }
            throw new DomainException('Informe --por=<e-mail do gerente responsável> (vai para o histórico).');
        }
        $autor = $this->buscar($chave);
        if (! $autor->ativo || ! $autor->isGerente()) {
            throw new DomainException('--por deve ser um gerente ativo.');
        }

        return $autor;
    }

    private function criar(GerenciarUsuarios $equipe, ?User $autor): int
    {
        [$u, $senha] = $equipe->criar((string) $this->option('nome'), (string) $this->option('email'),
            (string) ($this->option('papel') ?: User::PAPEL_COLABORADOR), ! $this->option('nao-analista'), $autor);
        $this->info("Usuário {$u->id} criado: {$u->nome} <{$u->email}> ({$u->papel}).");
        $this->mostrarSenha($senha);

        return self::SUCCESS;
    }

    private function alterar(GerenciarUsuarios $equipe, ?User $autor): int
    {
        $u = $this->buscar((string) $this->argument('usuario'));
        $dados = array_filter([
            'nome' => $this->option('nome'),
            'email' => $this->option('email'),
            'papel' => $this->option('papel'),
        ], fn ($v) => $v !== null && $v !== '');
        if ($this->option('analista') || $this->option('nao-analista')) {
            $dados['analista'] = (bool) $this->option('analista');
        }
        if ($this->option('ativar') || $this->option('desativar')) {
            $dados['ativo'] = (bool) $this->option('ativar');
        }
        $mudou = $equipe->alterar($u, $dados, $autor);
        if ($mudou === []) {
            $this->line('Nada para alterar.');

            return self::SUCCESS;
        }
        foreach ($mudou as $campo => [$de, $para]) {
            $this->line("  {$campo}: ".var_export($de, true).' → '.var_export($para, true));
        }
        $this->info("Usuário {$u->id} alterado.");
        if (($mudou['ativo'][1] ?? null) === true && str_ends_with($u->email, '.invalid')) {
            $this->warn('Defina o e-mail real (--email=) e uma senha provisória (dp:usuario senha) antes do acesso.');
        }

        return self::SUCCESS;
    }

    private function senha(GerenciarUsuarios $equipe, ?User $autor): int
    {
        $u = $this->buscar((string) $this->argument('usuario'));
        if (! $this->confirm("Gerar senha provisória para {$u->nome} <{$u->email}>? As sessões abertas dele serão encerradas.", true)) {
            return self::FAILURE;
        }
        $this->mostrarSenha($equipe->senhaProvisoria($u, $autor));

        return self::SUCCESS;
    }

    private function buscar(string $chave): User
    {
        $u = ctype_digit($chave) ? User::query()->find((int) $chave) : User::query()->whereRaw('lower(email) = ?', [mb_strtolower($chave)])->first();
        if ($u === null) {
            throw new DomainException('Usuário não encontrado (informe o id ou o e-mail).');
        }

        return $u;
    }

    private function mostrarSenha(string $senha): void
    {
        $this->newLine();
        $this->warn("Senha provisória (mostrada só agora): {$senha}");
        $this->line('Entregue pessoalmente ou por canal seguro. No 1º acesso o sistema exige a troca.');
    }

    private function falhar(string $mensagem): int
    {
        $this->error($mensagem);

        return self::FAILURE;
    }
}
