<?php

namespace App\Http\Controllers\Integracao;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use JsonException;
use Throwable;

/**
 * POST /api/integracao/onvio/eventos — um aviso do Onvio por requisição (docs/integracao-onvio-n8n.md).
 * Só valida a FORMA e repassa à função registrar_evento_onvio, que continua dona das regras
 * (idempotência, casamento de cliente, responsável, ordem dos eventos e validações).
 * Nada do conteúdo do aviso (cliente, título, assunto, link) vai para o log nem volta nas respostas.
 */
class RegistrarEventoOnvioController extends Controller
{
    private const EVENTOS = ['cadastrada', 'tramite', 'concluida', 'outro'];

    private const PREFIXO_LINK = 'https://onvio.com.br/br-portal-do-cliente/service-requesting/';

    /** Mensagens fixas da própria função (RAISE): não contêm dados do aviso. */
    private const RECUSAS_DA_FUNCAO = ['onvio_id inválido', 'link do Onvio inválido', 'recebido_em inválido', 'recebido_em no futuro'];

    public function __invoke(Request $request): JsonResponse
    {
        $maximo = (int) config('dp.integracao.onvio_max_bytes', 32768);
        // Content-Length declarado primeiro (sem ler o corpo); depois o tamanho real.
        $declarado = $request->headers->get('Content-Length');
        if ($declarado !== null && (! ctype_digit($declarado) || strlen($declarado) > 12 || (int) $declarado > $maximo)) {
            return $this->responder(413, ['erro' => 'corpo grande demais']);
        }

        $corpo = $request->getContent();
        if (strlen($corpo) > $maximo) {
            return $this->responder(413, ['erro' => 'corpo grande demais']);
        }

        try {
            $dados = json_decode($corpo, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->responder(422, ['erro' => 'corpo não é JSON válido']);
        }
        if (! is_array($dados) || array_is_list($dados)) {
            return $this->responder(422, ['erro' => 'o corpo deve ser um objeto JSON com um aviso']);
        }

        // Só as chaves do contrato; as demais são ignoradas.
        $payload = array_intersect_key($dados, array_flip([
            'onvio_id', 'evento', 'tipo', 'subtipo', 'titulo', 'cliente_onvio', 'recebido_em', 'link', 'assunto', 'message_id',
        ]));

        $validacao = Validator::make($payload, [
            'onvio_id' => ['required', 'string', 'regex:/^[0-9A-Fa-f]{32}$/'],
            'evento' => ['required', 'string', 'in:'.implode(',', self::EVENTOS)],
            'recebido_em' => ['required', 'string', 'max:40', 'date'],
            'link' => ['required', 'string', 'max:500', 'starts_with:'.self::PREFIXO_LINK],
            'tipo' => ['nullable', 'string', 'max:100'],
            'subtipo' => ['nullable', 'string', 'max:150'],
            'titulo' => ['nullable', 'string', 'max:500'],
            'cliente_onvio' => ['nullable', 'string', 'max:300'],
            'assunto' => ['nullable', 'string', 'max:500'],
            // Sem truncar: a função corta em 250 e dois message_id longos iguais no início colidiriam.
            'message_id' => ['nullable', 'string', 'max:250'],
        ]);
        if ($validacao->fails()) {
            // Só os nomes dos campos: as mensagens padrão podem citar valores.
            return $this->responder(422, ['erro' => 'aviso inválido', 'campos' => $validacao->errors()->keys()], $payload);
        }

        try {
            $resultado = DB::transaction(
                fn () => DB::selectOne('SELECT registrar_evento_onvio(?::jsonb) AS r', [json_encode($payload, JSON_THROW_ON_ERROR)])->r
            );
        } catch (QueryException $e) {
            // Classe 22 (data exception): RAISE ... invalid_parameter_value da função, JSON/data inválidos.
            if (str_starts_with((string) $e->getCode(), '22')) {
                $motivo = collect(self::RECUSAS_DA_FUNCAO)->first(fn ($m) => str_contains($e->getMessage(), $m));

                return $this->responder(422, array_filter(['erro' => 'aviso recusado pela função de registro', 'motivo' => $motivo]), $payload);
            }

            return $this->falhar($e, $payload);
        } catch (Throwable $e) {
            return $this->falhar($e, $payload);
        }

        return $this->responder(200, ['resultado' => $resultado], $payload, $resultado);
    }

    /** 500 sem detalhes. A mensagem da QueryException tem o SQL com o aviso: não vai para o log. */
    private function falhar(Throwable $e, array $payload): JsonResponse
    {
        Log::error('integracao_onvio', ['status' => 500, 'resultado' => 'erro', 'excecao' => class_basename($e)] + $this->identificacao($payload));

        return new JsonResponse(['erro' => 'erro interno'], 500);
    }

    private function responder(int $status, array $corpo, array $payload = [], ?string $resultado = null): JsonResponse
    {
        Log::log($status === 200 ? 'info' : 'warning', 'integracao_onvio',
            ['status' => $status, 'resultado' => $resultado ?? 'recusado'] + $this->identificacao($payload));

        return new JsonResponse($corpo, $status);
    }

    /** Só onvio_id e evento, e só quando estão no formato esperado (nunca texto livre do aviso). */
    private function identificacao(array $payload): array
    {
        $id = $payload['onvio_id'] ?? null;
        $evento = $payload['evento'] ?? null;

        return array_filter([
            'onvio_id' => is_string($id) && preg_match('/^[0-9A-Fa-f]{32}$/', $id) ? strtoupper($id) : null,
            'evento' => is_string($evento) && in_array($evento, self::EVENTOS, true) ? $evento : null,
        ]);
    }
}
