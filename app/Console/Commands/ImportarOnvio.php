<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Importa o que o fluxo n8n já gravou nas Data tables (dp_onvio_eventos e dp_onvio_solicitacoes) para o schema
 * integracao, reprocessando cada evento pela mesma função que o n8n usará (integracao.registrar_evento_onvio).
 * Idempotente: rodar de novo não duplica (message_id). Use na troca do fluxo (docs/integracao-onvio-n8n.md).
 */
class ImportarOnvio extends Command
{
    protected $signature = 'dp:importar-onvio
        {--eventos= : JSON exportado da Data table dp_onvio_eventos}
        {--solicitacoes= : JSON exportado da Data table dp_onvio_solicitacoes (dá o link e a data de abertura)}
        {--conferir-concluidas : Marca como conferidos os avisos já concluídos no Onvio (evita lotar o sino na troca)}';

    protected $description = 'Importa os avisos do Onvio já capturados pelo n8n (Data tables) para o schema integracao';

    public function handle(): int
    {
        $eventos = $this->ler($this->option('eventos'), 'eventos');
        $solicitacoes = $this->ler($this->option('solicitacoes'), 'solicitacoes');
        if ($eventos === null || $solicitacoes === null) {
            return self::FAILURE;
        }

        $porId = collect($solicitacoes)->keyBy(fn ($s) => strtoupper((string) ($s['onvio_id'] ?? '')));
        usort($eventos, fn ($a, $b) => strcmp((string) ($a['recebido_em'] ?? ''), (string) ($b['recebido_em'] ?? '')));

        $contagem = ['registrado' => 0, 'duplicado' => 0, 'sem_link' => 0, 'invalido' => 0];
        DB::transaction(function () use ($eventos, $porId, &$contagem) {
            foreach ($eventos as $e) {
                $id = strtoupper((string) ($e['onvio_id'] ?? ''));
                $link = $porId[$id]['link'] ?? null;
                if (! $link) {
                    $contagem['sem_link']++;

                    continue;
                }
                $payload = array_intersect_key($e, array_flip(['onvio_id', 'evento', 'tipo', 'subtipo', 'titulo', 'cliente_onvio', 'recebido_em', 'assunto', 'message_id']))
                    + ['link' => $link];
                try {
                    // Savepoint por evento: um inválido não derruba a importação inteira.
                    $r = DB::transaction(fn () => DB::selectOne('SELECT integracao.registrar_evento_onvio(?::jsonb) AS r', [json_encode($payload)])->r);
                    $contagem[$r]++;
                } catch (QueryException) {
                    $contagem['invalido']++;   // sem detalhes: o payload tem nomes de clientes
                }
            }

            foreach ($porId as $id => $s) {
                // aberta_em de solicitações cujo evento "cadastrada" não está no export.
                if (! empty($s['aberta_em'])) {
                    DB::table('integracao.onvio_solicitacoes')->where('onvio_id', $id)->whereNull('aberta_em')
                        ->update(['aberta_em' => $s['aberta_em']]);
                }
                // Conferência já feita no fluxo antigo: a função grava lida = false em todo evento.
                if (filter_var($s['lida'] ?? false, FILTER_VALIDATE_BOOL)) {
                    DB::table('integracao.onvio_solicitacoes')->where('onvio_id', $id)->update(['lida' => true, 'lida_em' => now()]);
                }
            }
            if ($this->option('conferir-concluidas')) {
                DB::table('integracao.onvio_solicitacoes')->where('status', 'Concluída')->where('lida', false)
                    ->update(['lida' => true, 'lida_em' => now()]);
            }
        });

        $this->table(['Resultado', 'Eventos'], collect($contagem)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->info('Solicitações no schema integracao: '.DB::table('integracao.onvio_solicitacoes')->count());
        if ($contagem['sem_link'] > 0) {
            $this->warn("{$contagem['sem_link']} evento(s) sem a solicitação correspondente no export (sem link): não importados. Exporte as duas Data tables no mesmo momento.");
        }
        $this->warn('Os arquivos JSON têm nomes de clientes e funcionários: apague-os depois da importação.');

        return $contagem['invalido'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<array<string, mixed>>|null */
    private function ler(?string $arquivo, string $nome): ?array
    {
        if (! $arquivo || ! is_readable($arquivo)) {
            $this->error("Informe --{$nome}=arquivo.json (export da Data table).");

            return null;
        }
        $dados = json_decode((string) file_get_contents($arquivo), true);
        $linhas = is_array($dados) && array_is_list($dados) ? $dados : ($dados['data'] ?? null);
        if (! is_array($linhas)) {
            $this->error("{$arquivo}: esperado um array de linhas (ou {\"data\": [...]}).");

            return null;
        }

        return $linhas;
    }
}
