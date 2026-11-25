<?php

namespace App\Services\Acessorias;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;

/**
 * Cliente SOMENTE LEITURA da API do Acessórias (docs/regras-negocio.md §6c).
 *
 * Trava: a única chamada HTTP é o método privado get(). Não existe (e não deve existir) post/put/patch/delete.
 * Chamadas sequenciais, com pausa entre elas (em paralelo a API devolve 429).
 */
final class ClienteAcessorias
{
    /** Máximo de entregas por página na API. */
    public const ITENS_POR_PAGINA = 50;

    /** Limite de segurança contra paginação infinita. */
    private const MAX_PAGINAS = 100;

    /**
     * Parâmetros SEM valor pedidos em toda consulta de entregas (contrato verificado em 25/11/2026):
     * comments = histórico da entrega (interpretado em memória e descartado — LGPD); config = EntID e responsáveis.
     */
    public const PARAMETROS_SEM_VALOR = ['comments', 'config'];

    /** Teto da espera entre tentativas (ms). */
    private const ESPERA_MAXIMA_MS = 60_000;

    private string $baseUrl;

    private string $token;

    private int $departamentoId;

    private int $timeout;

    private int $pausaMs;

    private int $tentativas;

    private bool $jaChamou = false;

    /** @param array<string, mixed>|null $config null = config('dp.acessorias') */
    public function __construct(?array $config = null)
    {
        $config ??= (array) config('dp.acessorias', []);

        $this->baseUrl = rtrim((string) ($config['base_url'] ?? 'https://api.acessorias.com'), '/');
        $this->token = trim((string) ($config['token'] ?? ''));
        $this->departamentoId = (int) ($config['departamento_id'] ?? 3);
        $this->timeout = max(1, (int) ($config['timeout'] ?? 30));
        $this->pausaMs = max(0, (int) ($config['pausa_ms'] ?? 600));
        $this->tentativas = max(1, (int) ($config['tentativas'] ?? 6));
    }

    /**
     * Entregas do Departamento Pessoal de um CNPJ/CPF na competência (filtradas por EntCompetencia).
     *
     * @param  string  $documento  CPF (11) ou CNPJ (14, inclusive alfanumérico), com ou sem máscara
     * @param  DateTimeInterface|string  $competencia  'YYYY-MM', 'YYYY-MM-DD' ou data qualquer do mês
     *
     * @throws AcessoriasException token ausente ou recusado (vale para todas as empresas: interrompe o lote)
     */
    public function entregas(string $documento, DateTimeInterface|string $competencia): ResultadoConsulta
    {
        if ($this->token === '') {
            throw AcessoriasException::tokenAusente();
        }

        $doc = self::normalizarDocumento($documento);
        if ($doc === null) {
            return ResultadoConsulta::erro('Documento inválido: esperado CPF (11 dígitos) ou CNPJ (14 caracteres, os 2 últimos dígitos).');
        }

        $mes = self::mesDaCompetencia($competencia);
        [$inicio, $fim] = self::janela($mes);
        $chaveCompetencia = $mes->format('Y-m');

        $entregas = [];
        for ($pagina = 1; $pagina <= self::MAX_PAGINAS; $pagina++) {
            $resposta = $this->consultarPagina($doc, $inicio, $fim, $pagina);
            if (is_string($resposta)) {
                return ResultadoConsulta::erro($resposta);
            }
            if ($resposta === null) {
                // 204: sem dados ou fim da paginação.
                break;
            }

            foreach ($resposta as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $entrega = EntregaAcessorias::daApi($item);
                if ($entrega->competencia?->format('Y-m') === $chaveCompetencia) {
                    $entregas[] = $entrega;
                }
            }

            if (count($resposta) < self::ITENS_POR_PAGINA) {
                return ResultadoConsulta::comEntregas($entregas);
            }
        }

        if ($pagina > self::MAX_PAGINAS) {
            return ResultadoConsulta::erro('Paginação do Acessórias excedeu '.self::MAX_PAGINAS.' páginas.');
        }

        return ResultadoConsulta::comEntregas($entregas);
    }

    /**
     * Janela de prazo da competência M: do dia 1 ao último dia de M+1 (limite da API: 31 dias).
     *
     * @return array{0: string, 1: string} [DtInitial, DtFinal] em 'Y-m-d'
     */
    public static function janela(DateTimeInterface|string $competencia): array
    {
        $seguinte = self::mesDaCompetencia($competencia)->addMonthNoOverflow();

        return [$seguinte->startOfMonth()->format('Y-m-d'), $seguinte->endOfMonth()->format('Y-m-d')];
    }

    /**
     * Formato aceito depois de tirar a máscara: CPF (11 dígitos) ou CNPJ (12 alfanuméricos + 2 dígitos verificadores).
     * MESMA regra do CHECK acessorias_consultas_documento_check: documento fora dela nunca é consultado nem gravado.
     */
    public const PADRAO_DOCUMENTO = '/^([0-9]{11}|[0-9A-Z]{12}[0-9]{2})$/';

    /** Remove máscara e devolve o documento só se estiver no PADRAO_DOCUMENTO; senão null (vai para "verificar cadastro"). */
    public static function normalizarDocumento(string $documento): ?string
    {
        $doc = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $documento));

        return preg_match(self::PADRAO_DOCUMENTO, $doc) === 1 ? $doc : null;
    }

    private static function mesDaCompetencia(DateTimeInterface|string $competencia): CarbonImmutable
    {
        if ($competencia instanceof DateTimeInterface) {
            return CarbonImmutable::instance($competencia)->setTimezone(EntregaAcessorias::FUSO)->startOfMonth()->startOfDay();
        }

        if (preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/', trim($competencia), $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 12) {
            throw new InvalidArgumentException('Competência inválida: use YYYY-MM ou YYYY-MM-DD.');
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, EntregaAcessorias::FUSO);
    }

    /**
     * Uma página de entregas.
     *
     * @return list<mixed>|string|null lista de entregas; null = 204 (sem dados/fim); string = mensagem de erro
     */
    private function consultarPagina(string $doc, string $inicio, string $fim, int $pagina): array|string|null
    {
        $resposta = $this->get("/deliveries/{$doc}/", [
            'DtInitial' => $inicio,
            'DtFinal' => $fim,
            'department_id' => $this->departamentoId,
            'Pagina' => $pagina,
        ], self::PARAMETROS_SEM_VALOR);
        if (is_string($resposta)) {
            return $resposta;
        }

        $status = $resposta->status();
        if ($status === 204) {
            return null;
        }
        if ($status !== 200) {
            return "Acessórias respondeu HTTP {$status}.";
        }
        if (trim($resposta->body()) === '') {
            return null;
        }

        $json = $resposta->json();
        if (! is_array($json)) {
            return 'Resposta inesperada do Acessórias (corpo não é JSON).';
        }
        $entregas = $json['Entregas'] ?? [];

        return is_array($entregas) ? array_values($entregas) : [];
    }

    /**
     * ÚNICA chamada HTTP do sistema ao Acessórias: sempre GET.
     * Repete em 429 (Retry-After ou espera crescente), 5xx e falha de conexão.
     *
     * @param  array<string, scalar>  $query
     * @param  list<string>  $semValor  parâmetros enviados sem valor (ex.: "&comments&config"), como a API espera
     * @return Response|string resposta final ou mensagem de erro (sem token nem dados de cliente)
     *
     * @throws AcessoriasException em 401/403
     */
    private function get(string $caminho, array $query, array $semValor = []): Response|string
    {
        $url = $this->baseUrl.$caminho.'?'.implode('&', array_filter([
            http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            ...array_map('rawurlencode', $semValor),
        ], fn (string $p) => $p !== ''));

        $ultimoProblema = '';
        for ($tentativa = 1; $tentativa <= $this->tentativas; $tentativa++) {
            if ($this->jaChamou) {
                Sleep::for($this->pausaMs)->milliseconds();
            }
            $this->jaChamou = true;

            try {
                $resposta = Http::withToken($this->token)
                    ->acceptJson()
                    ->timeout($this->timeout)
                    ->get($url);
            } catch (ConnectionException) {
                // A mensagem da exceção traz a URL (com o documento): não repassar.
                $ultimoProblema = 'falha de conexão';
                $this->esperar($tentativa, null);

                continue;
            }

            $status = $resposta->status();
            if ($status === 401 || $status === 403) {
                throw AcessoriasException::tokenInvalido($status);
            }
            if ($status === 429 || $status >= 500) {
                $ultimoProblema = "HTTP {$status}";
                $this->esperar($tentativa, $resposta->header('Retry-After'));

                continue;
            }

            return $resposta;
        }

        return "Acessórias indisponível ({$ultimoProblema}) após {$this->tentativas} tentativas.";
    }

    /** Espera antes da próxima tentativa (não espera depois da última). */
    private function esperar(int $tentativa, ?string $retryAfter): void
    {
        if ($tentativa >= $this->tentativas) {
            return;
        }

        $ms = ($retryAfter !== null && ctype_digit(trim($retryAfter)))
            ? (int) trim($retryAfter) * 1000
            : max($this->pausaMs, 500) * 2 ** ($tentativa - 1);

        Sleep::for(min($ms, self::ESPERA_MAXIMA_MS))->milliseconds();
    }
}
