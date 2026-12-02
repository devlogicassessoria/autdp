<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Carteira\ImportadorEmpresasSemFolha;
use App\Services\Carteira\PlanoEmpresasSemFolha;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Cadastra empresas que faltam na carteira, SEM obrigações (tipo de folha "sem folha", sem analista).
 * Só cria: código já cadastrado é pulado e listado; nunca altera cadastro existente. CNPJ/CPF repetido é aceito.
 * Ver skill importar-carteira.
 */
class ImportarEmpresasSemFolha extends Command
{
    protected $signature = 'dp:importar-empresas-sem-folha
        {arquivo : CSV com separador ";" e cabeçalho codigo;razao_social;documento}
        {--por= : e-mail do gerente ativo responsável (vai para o histórico)}
        {--inicio= : 1ª competência atendida, AAAA-MM (padrão: competência aberta mais antiga)}
        {--simular : Mostra o que seria cadastrado, sem gravar}';

    protected $description = 'Cadastra empresas novas como "sem folha" e sem analista (só cria; pula código já cadastrado)';

    public function handle(ImportadorEmpresasSemFolha $importador): int
    {
        $autor = $this->autor();
        if ($autor === null) {
            return self::FAILURE;
        }

        try {
            $plano = $importador->planejar($this->argument('arquivo'), $this->option('inicio'));
        } catch (RuntimeException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');
        $this->relatorio($plano);

        if ($plano->erros !== []) {
            $this->lista('Erros encontrados — nada foi gravado', $plano->erros, 'error');

            return self::FAILURE;
        }

        if ($simular) {
            $this->newLine();
            $this->info('Simulação: nada foi gravado.');

            return self::SUCCESS;
        }

        if ($plano->novas === []) {
            $this->newLine();
            $this->info('Nenhuma empresa nova para cadastrar.');

            return self::SUCCESS;
        }

        try {
            $totais = $importador->aplicar($plano, $autor);
        } catch (QueryException $e) {
            // Sem o SQL/valores na mensagem: podem conter CPF/CNPJ (LGPD).
            $this->error('O banco recusou a importação (SQLSTATE '.$e->getCode().'); nada foi gravado. Rode com --simular e confira o arquivo.');

            return self::FAILURE;
        } catch (RuntimeException|AuthorizationException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()).' Nada foi gravado.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("{$totais['empresas']} empresa(s) cadastrada(s) como sem folha; {$totais['registros']} registro(s) \"não aplicável\" gerado(s) nas competências abertas.");

        return self::SUCCESS;
    }

    private function autor(): ?User
    {
        $email = trim((string) $this->option('por'));
        if ($email === '') {
            $this->error('Informe --por=<e-mail do gerente responsável> (vai para o histórico).');

            return null;
        }
        $autor = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
        if ($autor === null || ! $autor->ativo || ! $autor->isGerente()) {
            $this->error('--por deve ser o e-mail de um gerente ativo.');

            return null;
        }

        return $autor;
    }

    private function relatorio(PlanoEmpresasSemFolha $plano): void
    {
        $this->table(['Resultado', 'Quantidade'], [
            ['Empresas novas (sem folha, sem analista)', count($plano->novas)],
            ['Puladas: código já cadastrado', count($plano->puladasCodigo)],
            ['Com CNPJ/CPF igual ao de outra empresa (cadastradas mesmo assim)', count($plano->compartilhamDocumento)],
            ['Linhas com erro', count($plano->erros)],
        ]);

        $this->line('Início das empresas novas: '.substr($plano->inicio, 5, 2).'/'.substr($plano->inicio, 0, 4).'.');
        $this->line($plano->competenciasAbertas === []
            ? 'Nenhuma competência aberta a partir do início: nenhum registro será gerado agora.'
            : 'Competências abertas que ganham registros "não aplicável": '.implode(', ', $plano->competenciasAbertas).'.');
        if ($plano->semDocumento > 0) {
            $this->line("Empresas novas sem CNPJ/CPF: {$plano->semDocumento}.");
        }

        $this->lista('Puladas — código já cadastrado (cadastro mantido)', $plano->puladasCodigo);
        if ($plano->compartilhamDocumento !== []) {
            $this->newLine();
            $this->line(count($plano->compartilhamDocumento).' empresa(s) compartilham CNPJ/CPF com outra (cadastradas mesmo assim — ex.: produtor rural ou pessoa física com vários códigos).');
        }
        $this->lista('Compartilham CNPJ/CPF com outra empresa (informação)', $plano->compartilhamDocumento);
        $this->lista('Avisos', $plano->avisos);
    }

    /** @param list<string> $itens */
    private function lista(string $titulo, array $itens, string $estilo = 'comment'): void
    {
        if ($itens === []) {
            return;
        }
        $this->newLine();
        $this->line("<{$estilo}>{$titulo}:</{$estilo}>");
        foreach ($itens as $item) {
            // Razão social e mensagens vêm do arquivo/banco: escapar as tags do console.
            $this->line('  • '.OutputFormatter::escape($item));
        }
    }
}
