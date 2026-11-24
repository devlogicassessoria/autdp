<?php

namespace App\Jobs;

use App\Domain\Acessorias\ResultadoSincronizacao;
use App\Domain\Acessorias\SincronizacaoException;
use App\Domain\Acessorias\SincronizarConferencia;
use App\Domain\Prazos\Data;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Atualização manual da conferência com o Acessórias (§6c), disparada pela gerência na tela.
 * Quem despacha precisa passar pelo Gate 'atualizar-conferencia-acessorias'; a sincronização confere de novo.
 * Uma por competência na fila (ShouldBeUnique) e uma em andamento no banco (índice único parcial).
 */
class AtualizarConferenciaAcessorias implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Gravada em mensagem_erro quando o job falha (timeout/worker parado). Sem dados de cliente. */
    public const MENSAGEM_INTERROMPIDA = 'Interrompida: tempo limite do job ou parada do worker.';

    /** ~175 empresas × ~2 s (pausa + retries em 429) cabem com folga; abaixo das 2 h que marcam "interrompida". */
    public int $timeout = 3000;

    /** Sem nova tentativa automática: a gerência dispara de novo se precisar. */
    public int $tries = 1;

    public bool $failOnTimeout = true;

    /** Trava de unicidade na fila (segundos): maior que timeout + espera na fila, para não haver 2 jobs da mesma competência. */
    public int $uniqueFor = 7200;

    public string $competencia;

    public function __construct(string $competencia, public User $usuario)
    {
        $this->competencia = Data::competencia($competencia)->format('Y-m-d');
    }

    public function uniqueId(): string
    {
        return $this->competencia;
    }

    public function handle(SincronizarConferencia $sincronizacao): void
    {
        try {
            $sincronizacao->executar($this->competencia, SincronizarConferencia::ORIGEM_MANUAL, $this->usuario);
        } catch (SincronizacaoException $e) {
            // Já existe outra em andamento: nada a fazer (a tela mostra a que está rodando).
            Log::info($e->getMessage());
        }
    }

    /**
     * Job falhou fora do controle da sincronização (timeout, worker parado): o finally de SincronizarConferencia
     * pode não ter rodado. Fecha a manual em_andamento desta competência pedida por este usuário para a tela não ficar presa até as 2 h.
     * Mensagem só técnica: nunca a da exceção (pode trazer CNPJ/CPF).
     */
    public function failed(?Throwable $e): void
    {
        $fechadas = DB::table('acessorias_sincronizacoes')
            ->where('competencia', $this->competencia)
            ->where('origem', SincronizarConferencia::ORIGEM_MANUAL)
            ->where('disparada_por', $this->usuario->id)
            ->where('situacao', 'em_andamento')
            ->update([
                'situacao' => ResultadoSincronizacao::FALHOU,
                'concluida_em' => Carbon::now(),
                'mensagem_erro' => self::MENSAGEM_INTERROMPIDA,
            ]);

        Log::warning('Job de atualização do Acessórias falhou', [
            'competencia' => $this->competencia,
            'excecao' => $e === null ? null : $e::class,
            'sincronizacoes_fechadas' => $fechadas,
        ]);
    }
}
