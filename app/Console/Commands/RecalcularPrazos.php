<?php

namespace App\Console\Commands;

use App\Domain\Competencias\RecalcularPrazos as Recalculo;
use Illuminate\Console\Command;

class RecalcularPrazos extends Command
{
    protected $signature = 'dp:recalcular-prazos';

    protected $description = 'Recalcula os prazos das competências abertas (use depois de alterar feriados). Competência fechada nunca muda.';

    public function handle(Recalculo $recalculo): int
    {
        $resultado = $recalculo->executar();

        if ($resultado === []) {
            $this->info('Nenhuma competência aberta.');

            return self::SUCCESS;
        }
        foreach ($resultado as $competencia => $alterados) {
            $this->line("Competência {$competencia}: {$alterados} registro(s) com prazo alterado.");
        }

        return self::SUCCESS;
    }
}
