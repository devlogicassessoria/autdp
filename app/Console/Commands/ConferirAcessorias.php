<?php

namespace App\Console\Commands;

use App\Domain\Acessorias\AlertaConferencia;
use App\Domain\Acessorias\CompetenciaEmEntrega;
use App\Domain\Acessorias\Conferencia;
use App\Domain\Acessorias\MontarConferencia;
use App\Domain\Acessorias\MotivoVerificar;
use App\Domain\Acessorias\SincronizacaoException;
use App\Domain\Acessorias\SincronizarConferencia;
use App\Domain\Acessorias\SituacaoConferencia;
use App\Domain\Prazos\CalendarioUtil;
use App\Models\Competencia;
use App\Models\Feriado;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Conferência DP × Acessórias (§6c): lê o Acessórias (só GET), grava a fotografia nas tabelas acessorias_*
 * e mostra o resumo por serviço × situação. Nunca altera registros do DP. Não lista CNPJ/CPF nem nomes.
 */
class ConferirAcessorias extends Command
{
    protected $signature = 'dp:conferir-acessorias
        {competencia? : Competência YYYY-MM (sem argumento: a competência em entrega — mês anterior — e as abertas)}
        {--resumo : Só mostra a conferência, sem consultar o Acessórias}
        {--agendado : Execução do agendador: não roda em fim de semana nem feriado}';

    protected $description = 'Atualiza a conferência de folha, FGTS e INSS com o Acessórias (somente leitura) e mostra o resumo';

    private const ROTULOS_SERVICO = ['folha' => 'Folha', 'fgts' => 'FGTS', 'inss' => 'INSS'];

    public function handle(MontarConferencia $montar): int
    {
        $referencias = $this->referencias();
        if ($referencias === null) {
            return self::FAILURE;
        }
        if ($referencias === []) {
            $this->info('Nenhuma competência aberta.');

            return self::SUCCESS;
        }

        $resumo = (bool) $this->option('resumo');
        if (! $resumo && $this->option('agendado')) {
            $hoje = Carbon::now('America/Sao_Paulo')->toDateString();
            if (! (new CalendarioUtil(Feriado::datas()))->isDiaUtil($hoje)) {
                $this->info('Hoje não é dia útil: conferência com o Acessórias não executada.');

                return self::SUCCESS;
            }
        }

        $ok = true;
        foreach ($referencias as $ref) {
            $rotulo = Carbon::parse($ref)->format('m/Y');
            if (! $resumo) {
                $ok = $this->sincronizar($ref, $rotulo) && $ok;
            }
            $this->resumo($montar->executar($ref), $rotulo);
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string>|null competências (Y-m-d); null = argumento inválido */
    private function referencias(): ?array
    {
        $arg = $this->argument('competencia');
        if ($arg !== null) {
            if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', trim((string) $arg)) !== 1) {
                $this->error('Competência inválida: use YYYY-MM (ex.: 2026-11).');

                return null;
            }

            return [trim((string) $arg).'-01'];
        }

        // Sem argumento: a competência em entrega (mês anterior, mesmo fora do sistema) + as abertas (§6c).
        return Competencia::query()->where('status', Competencia::ABERTA)->orderBy('referencia')
            ->get()->map(fn (Competencia $c) => $c->referencia->format('Y-m-d'))
            ->prepend(CompetenciaEmEntrega::referencia())
            ->unique()->sort()->values()->all();
    }

    private function sincronizar(string $ref, string $rotulo): bool
    {
        $this->line("Consultando o Acessórias para {$rotulo} (somente leitura)...");
        try {
            $r = app(SincronizarConferencia::class)->executar($ref, SincronizarConferencia::ORIGEM_AGENDADA);
        } catch (SincronizacaoException $e) {
            $this->warn($e->getMessage());

            return false;
        }

        if (! $r->concluida()) {
            $this->error("Competência {$rotulo}: sincronização falhou. {$r->mensagemErro}");

            return false;
        }
        $this->info("Competência {$rotulo}: {$r->empresasConsultadas} empresa(s) consultada(s), {$r->entregasLidas} entrega(s) gravada(s), {$r->erros} erro(s) de consulta.");

        return true;
    }

    private function resumo(Conferencia $conferencia, string $rotulo): void
    {
        $estado = ! $conferencia->competenciaExiste ? 'não aberta no sistema' : ($conferencia->competenciaFechada ? 'fechada' : 'aberta');
        $this->newLine();
        $this->line("<options=bold>Conferência {$rotulo}</> ({$estado})");

        $s = $conferencia->ultimaSincronizacao;
        $this->line($s === null
            ? 'Última sincronização: nenhuma.'
            : 'Última sincronização: '.Carbon::parse($s->iniciada_em)->timezone('America/Sao_Paulo')->format('d/m/Y H:i')." ({$s->situacao}, {$s->origem}).");

        $cabecalho = ['Situação', ...array_values(self::ROTULOS_SERVICO), 'Total'];
        $this->table($cabecalho, $this->linhasTabela($conferencia->contagemPorSituacao(), fn ($k) => SituacaoConferencia::rotulo($k), true));
        $this->table(['Alerta', ...array_values(self::ROTULOS_SERVICO), 'Total'], $this->linhasTabela($conferencia->contagemPorAlerta(), fn ($k) => AlertaConferencia::rotulo($k), false));

        $motivos = $conferencia->contagemPorMotivo();
        if ($motivos !== []) {
            $this->table(['Motivo de "Verificar"', 'Linhas'], collect($motivos)->map(fn ($n, $m) => [MotivoVerificar::rotulo($m), $n])->values()->all());
        }
    }

    /**
     * @param  array<string, array<string, int>>  $contagem
     * @return list<list<string|int>>
     */
    private function linhasTabela(array $contagem, callable $rotulo, bool $comTotal): array
    {
        $linhas = [];
        $totais = array_fill_keys(array_keys(self::ROTULOS_SERVICO), 0);
        foreach ($contagem as $chave => $porServico) {
            $valores = [];
            foreach (array_keys(self::ROTULOS_SERVICO) as $servico) {
                $valores[] = $porServico[$servico] ?? 0;
                $totais[$servico] += $porServico[$servico] ?? 0;
            }
            $linhas[] = [$rotulo($chave), ...$valores, array_sum($valores)];
        }
        if ($comTotal) {
            $linhas[] = ['Total', ...array_values($totais), array_sum($totais)];
        }

        return $linhas;
    }
}
