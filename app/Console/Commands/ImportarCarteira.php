<?php

namespace App\Console\Commands;

use App\Services\Carteira\ImportadorCarteira;
use App\Services\Carteira\PlanoImportacao;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;

class ImportarCarteira extends Command
{
    protected $signature = 'dp:importar-carteira
        {arquivo : CSV com separador ";" (ex. database/seeds/private/clientes.csv)}
        {--simular : Mostra o que mudaria, sem gravar}';

    protected $description = 'Importa ou atualiza a carteira de empresas do DP (upsert por código; nunca apaga empresa)';

    public function handle(ImportadorCarteira $importador): int
    {
        try {
            $plano = $importador->planejar($this->argument('arquivo'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');
        $this->relatorio($plano, detalharAlteracoes: $simular);

        if ($plano->erros !== []) {
            $this->newLine();
            $this->error('Erros encontrados — nada foi gravado:');
            foreach ($plano->erros as $erro) {
                $this->line("  • {$erro}");
            }

            return self::FAILURE;
        }

        if ($simular) {
            $this->newLine();
            $this->info('Simulação: nada foi gravado.');

            return self::SUCCESS;
        }

        try {
            $importador->aplicar($plano);
        } catch (QueryException $e) {
            // Sem o SQL/valores na mensagem: podem conter CPF/CNPJ (LGPD).
            $this->error('O banco recusou a importação (SQLSTATE '.$e->getCode().'); nada foi gravado. Rode com --simular e confira o arquivo.');

            return self::FAILURE;
        }
        $this->newLine();
        $this->info('Carteira importada.');

        return self::SUCCESS;
    }

    private function relatorio(PlanoImportacao $plano, bool $detalharAlteracoes): void
    {
        $porTipo = $plano->contagemPorTipoFolha();
        ksort($porTipo);

        $this->table(['Resultado', 'Quantidade'], [
            ['Empresas novas', count($plano->novas)],
            ['Empresas alteradas', count($plano->alteradas)],
            ['Sem alteração', $plano->semAlteracao],
            ['Ausentes do arquivo (não apagadas)', count($plano->ausentes)],
            ['Com marcação de revisão', count($plano->comRevisao())],
            ['Analistas a criar (inativos)', count($plano->analistasNovos)],
        ]);

        if ($porTipo !== []) {
            $this->line('Novas por tipo de folha: '.collect($porTipo)->map(fn ($n, $t) => "{$t} {$n}")->implode(' · '));
        }
        if ($plano->analistasNovos !== []) {
            $this->line('Analistas novos: '.implode(', ', array_values($plano->analistasNovos)).' (inativos até o gerente ativar e definir acesso)');
        }

        $this->lista('Ausentes do arquivo — a gerência decide a saída', $plano->ausentes);
        $this->lista('Marcadas para revisão', $plano->comRevisao());

        if ($detalharAlteracoes && $plano->alteradas !== []) {
            $this->newLine();
            $this->line('<comment>Alterações:</comment>');
            foreach ($plano->alteradas as $a) {
                $this->line("  {$a['codigo']} — {$a['razao_social']}");
                foreach ($a['campos'] as $campo => [$de, $para]) {
                    [$de, $para] = $campo === 'documento' ? [$this->mascarar($de), $this->mascarar($para)] : [$de, $para];
                    $this->line("      {$campo}: ".$this->valor($de).' → '.$this->valor($para));
                }
            }
        }

        $this->lista('Avisos', $plano->avisos);
    }

    /** @param list<string> $itens */
    private function lista(string $titulo, array $itens): void
    {
        if ($itens === []) {
            return;
        }
        $this->newLine();
        $this->line("<comment>{$titulo}:</comment>");
        foreach ($itens as $item) {
            $this->line("  • {$item}");
        }
    }

    /** Mostra só os 4 últimos dígitos do CPF/CNPJ. */
    private function mascarar(?string $doc): ?string
    {
        return $doc === null ? null : str_repeat('*', max(strlen($doc) - 4, 0)).substr($doc, -4);
    }

    private function valor(mixed $v): string
    {
        return match (true) {
            $v === null => '(vazio)',
            is_bool($v) => $v ? 'S' : 'N',
            default => (string) $v,
        };
    }
}
