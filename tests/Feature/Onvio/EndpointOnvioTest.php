<?php

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
| POST /api/integracao/onvio/eventos — o n8n manda um aviso por chamada (docs/integracao-onvio-n8n.md).
| As regras do aviso continuam na função registrar_evento_onvio (IntegracaoOnvioTest); aqui só autenticação,
| forma, limites e o que vai (ou não) para o log.
*/

const URL_ONVIO = '/api/integracao/onvio/eventos';
const TOKEN_ONVIO = 'token-ficticio-de-teste-0123456789abcdefghijklmnop';

beforeEach(function () {
    $this->travelTo('2026-11-23 10:00:00');
    config(['dp.integracao.onvio_token_sha256' => hash('sha256', TOKEN_ONVIO)]);
    $ana = User::factory()->create(['nome' => 'Ana']);
    Empresa::factory()->create(['codigo' => '12', 'razao_social' => 'ACME ASSESSORIA EMPRESARIAL', 'analista_id' => $ana->id]);
});

function corpoOnvio(string $nome = 'ferias-cadastrada', array $troca = []): array
{
    return $troca + json_decode(file_get_contents(base_path("tests/Fixtures/onvio/{$nome}.json")), true);
}

/** Envia o corpo cru (string) ou um array como JSON. */
function enviarOnvio($teste, array|string $corpo, ?string $authorization = 'Bearer '.TOKEN_ONVIO, array $servidor = [])
{
    $headers = $servidor + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($authorization !== null) {
        $headers['HTTP_AUTHORIZATION'] = $authorization;
    }

    return $teste->call('POST', URL_ONVIO, [], [], [], $headers, is_string($corpo) ? $corpo : json_encode($corpo));
}

it('registra o aviso e, com o mesmo message_id, responde duplicado', function () {
    enviarOnvio($this, corpoOnvio())->assertOk()->assertExactJson(['resultado' => 'registrado']);
    enviarOnvio($this, corpoOnvio())->assertOk()->assertExactJson(['resultado' => 'duplicado']);

    $aviso = DB::table('onvio_solicitacoes')->where('onvio_id', '7B4B073A38514C699F4DFDC30D13848C')->first();
    expect($aviso)->status->toBe('Aguardando escritório')->cod_cliente->toBe('12')->cliente_ok->toBeTrue();
    expect(DB::table('onvio_eventos')->count())->toBe(1);
});

it('ignora chaves fora do contrato e aceita campos opcionais nulos', function () {
    enviarOnvio($this, corpoOnvio('ferias-tramite', ['extra' => ['x' => 1], 'subtipo' => null, 'message_id' => null]))
        ->assertOk()->assertJson(['resultado' => 'registrado']);
});

it('401 sem token, com token errado ou esquema errado (mensagem genérica)', function (?string $authorization) {
    enviarOnvio($this, corpoOnvio(), $authorization)
        ->assertStatus(401)->assertExactJson(['erro' => 'não autorizado'])->assertHeader('WWW-Authenticate', 'Bearer');
    expect(DB::table('onvio_eventos')->count())->toBe(0);
})->with([
    'sem header' => [null],
    'token errado' => ['Bearer outro-token-qualquer'],
    'esquema Basic' => ['Basic '.base64_encode('n8n:'.TOKEN_ONVIO)],
    'token sem esquema' => [TOKEN_ONVIO],
    'Bearer vazio' => ['Bearer '],
    'espaço no meio do token' => ['Bearer '.substr(TOKEN_ONVIO, 0, 10).' '.substr(TOKEN_ONVIO, 10)],
    'quebra de linha no meio do token' => ['Bearer '.substr(TOKEN_ONVIO, 0, 10)."\n".substr(TOKEN_ONVIO, 10)],
    'quebra de linha no fim do token' => ['Bearer '.TOKEN_ONVIO."\n"],
    'CRLF + outro header' => ['Bearer '.TOKEN_ONVIO."\r\nX-Outro: 1"],
]);

it('503 se a integração não estiver configurada (fail closed)', function (?string $hash) {
    config(['dp.integracao.onvio_token_sha256' => $hash]);
    enviarOnvio($this, corpoOnvio())->assertStatus(503)->assertExactJson(['erro' => 'integração não configurada']);
    expect(DB::table('onvio_eventos')->count())->toBe(0);
})->with(['vazio' => [''], 'nulo' => [null], 'fora do formato' => ['abc123']]);

it('422 para aviso com forma inválida, sem ecoar o conteúdo', function (array|string $corpo, ?string $campo) {
    $resposta = enviarOnvio($this, $corpo)->assertStatus(422);
    if ($campo) {
        $resposta->assertJson(['erro' => 'aviso inválido', 'campos' => [$campo]]);
    }
    expect($resposta->getContent())->not->toContain('ACME')->not->toContain('SOLICITAÇÃO')->not->toContain('exemplo.invalid');
    expect(DB::table('onvio_eventos')->count())->toBe(0);
})->with([
    'onvio_id inválido' => [fn () => corpoOnvio(troca: ['onvio_id' => "1' OR 1=1"]), 'onvio_id'],
    'evento inválido' => [fn () => corpoOnvio(troca: ['evento' => 'apagar']), 'evento'],
    'link de outro domínio' => [fn () => corpoOnvio(troca: ['link' => 'https://exemplo.invalid/br-portal-do-cliente/service-requesting/x?id=1']), 'link'],
    'data inválida' => [fn () => corpoOnvio(troca: ['recebido_em' => 'ontem']), 'recebido_em'],
    'campo não string' => [fn () => corpoOnvio(troca: ['titulo' => ['ACME']]), 'titulo'],
    'título longo demais' => [fn () => corpoOnvio(troca: ['titulo' => str_repeat('A', 501)]), 'titulo'],
    'JSON malformado' => ['{"onvio_id": "7B4B', null],
    'corpo vazio' => ['', null],
    'lista em vez de objeto' => [fn () => [corpoOnvio()], null],
    'JSON mais fundo que o limite do json_decode' => [fn () => json_encode(corpoOnvio(troca: ['extra' => aninhar(10)])), null],
    'JSON muito fundo (acima de 512)' => [fn () => json_encode(corpoOnvio(troca: ['extra' => aninhar(600)]), 0, 1000), null],
]);

function aninhar(int $niveis): array
{
    $v = ['x' => 1];
    for ($i = 1; $i < $niveis; $i++) {
        $v = ['x' => $v];
    }

    return $v;
}

it('422 quando a própria função recusa (data no futuro), com motivo fixo', function () {
    enviarOnvio($this, corpoOnvio(troca: ['recebido_em' => '2099-01-01T00:00:00Z']))
        ->assertStatus(422)->assertExactJson(['erro' => 'aviso recusado pela função de registro', 'motivo' => 'recebido_em no futuro']);
});

it('413 para corpo maior que o limite', function () {
    enviarOnvio($this, corpoOnvio(troca: ['assunto' => str_repeat('x', 33 * 1024)]))
        ->assertStatus(413)->assertExactJson(['erro' => 'corpo grande demais']);
    expect(DB::table('onvio_eventos')->count())->toBe(0);
});

it('413 pelo Content-Length declarado, antes de ler o corpo', function () {
    enviarOnvio($this, corpoOnvio(), servidor: ['CONTENT_LENGTH' => (string) (64 * 1024)])
        ->assertStatus(413)->assertExactJson(['erro' => 'corpo grande demais']);
    enviarOnvio($this, corpoOnvio(), servidor: ['CONTENT_LENGTH' => '99999999999999999999999'])->assertStatus(413);
    expect(DB::table('onvio_eventos')->count())->toBe(0);
});

it('falhas de autenticação estouram o limite por IP, mas o token válido continua passando', function () {
    config(['dp.integracao.onvio_limite_falhas_por_minuto' => 3]);
    foreach (range(1, 3) as $_) {
        enviarOnvio($this, corpoOnvio(), 'Bearer errado')->assertStatus(401);
    }
    // Estourou: 429 sem chegar a responder 401.
    enviarOnvio($this, corpoOnvio(), 'Bearer errado')->assertStatus(429)
        ->assertExactJson(['erro' => 'limite de requisições excedido'])->assertHeader('Retry-After');
    enviarOnvio($this, corpoOnvio(), null)->assertStatus(429);

    // Mesmo IP (ex. todos os clientes IPv6 atrás do proxy do Docker): o n8n não é afetado.
    enviarOnvio($this, corpoOnvio())->assertOk()->assertExactJson(['resultado' => 'registrado']);

    // Outro IP ainda tem o próprio limite de falhas.
    enviarOnvio($this, corpoOnvio(), 'Bearer errado', ['REMOTE_ADDR' => '203.0.113.9'])->assertStatus(401);

    // Passada a janela, volta a responder 401.
    $this->travel(61)->seconds();
    enviarOnvio($this, corpoOnvio(), 'Bearer errado')->assertStatus(401);
});

it('503 (não configurada) também conta no limite de falhas por IP', function () {
    config(['dp.integracao.onvio_token_sha256' => '', 'dp.integracao.onvio_limite_falhas_por_minuto' => 2]);
    enviarOnvio($this, corpoOnvio())->assertStatus(503);
    enviarOnvio($this, corpoOnvio())->assertStatus(503);
    enviarOnvio($this, corpoOnvio())->assertStatus(429)->assertHeader('Retry-After');
});

it('pedidos autenticados têm o próprio limite, por token, que as falhas não consomem', function () {
    config(['dp.integracao.onvio_limite_por_minuto' => 2, 'dp.integracao.onvio_limite_falhas_por_minuto' => 100]);
    foreach (range(1, 5) as $_) {
        enviarOnvio($this, corpoOnvio(), 'Bearer errado')->assertStatus(401);
    }
    enviarOnvio($this, corpoOnvio())->assertOk();
    // Conta pelo token, não pelo IP: trocar de IP não renova o limite.
    enviarOnvio($this, corpoOnvio(), servidor: ['REMOTE_ADDR' => '203.0.113.9'])->assertOk()->assertJson(['resultado' => 'duplicado']);
    enviarOnvio($this, corpoOnvio())->assertStatus(429)
        ->assertExactJson(['erro' => 'limite de requisições excedido'])->assertHeader('Retry-After');
    // As falhas continuam com o limite delas (não somam ao do token).
    enviarOnvio($this, corpoOnvio(), 'Bearer errado')->assertStatus(401);

    $this->travel(61)->seconds();
    enviarOnvio($this, corpoOnvio())->assertOk();
});

it('sem CORS: nem o preflight nem o POST com Origin devolvem Access-Control-Allow-Origin', function () {
    $preflight = $this->call('OPTIONS', URL_ONVIO, [], [], [], [
        'HTTP_ORIGIN' => 'https://exemplo.invalid',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type',
    ]);
    expect($preflight->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($preflight->headers->has('Access-Control-Allow-Methods'))->toBeFalse();

    $post = enviarOnvio($this, corpoOnvio(), servidor: ['HTTP_ORIGIN' => 'https://exemplo.invalid'])->assertOk();
    expect($post->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

it('não abre sessão nem seta cookie', function () {
    $resposta = enviarOnvio($this, corpoOnvio())->assertOk();
    expect($resposta->headers->getCookies())->toBe([]);
    expect($resposta->headers->has('Set-Cookie'))->toBeFalse();
});

it('GET na rota responde 405', function () {
    $this->getJson(URL_ONVIO, ['Authorization' => 'Bearer '.TOKEN_ONVIO])->assertStatus(405);
});

it('500 genérico se o banco falhar, sem detalhes', function () {
    DB::statement('ALTER FUNCTION registrar_evento_onvio(jsonb) RENAME TO registrar_evento_onvio_fora');
    try {
        enviarOnvio($this, corpoOnvio())->assertStatus(500)->assertExactJson(['erro' => 'erro interno']);
    } finally {
        DB::statement('ALTER FUNCTION registrar_evento_onvio_fora(jsonb) RENAME TO registrar_evento_onvio');
    }
});

it('o log tem só resultado, onvio_id, evento e status — nunca cliente, título, assunto, link ou token', function () {
    Log::spy();
    $corpo = corpoOnvio();

    enviarOnvio($this, $corpo)->assertOk();
    enviarOnvio($this, $corpo)->assertOk();
    enviarOnvio($this, corpoOnvio(troca: ['evento' => 'apagar']))->assertStatus(422);
    enviarOnvio($this, corpoOnvio(troca: ['recebido_em' => '2099-01-01T00:00:00Z']))->assertStatus(422);
    enviarOnvio($this, $corpo, 'Bearer '.TOKEN_ONVIO.'x')->assertStatus(401);
    DB::statement('ALTER FUNCTION registrar_evento_onvio(jsonb) RENAME TO registrar_evento_onvio_fora');
    try {
        enviarOnvio($this, corpoOnvio('ferias-tramite'))->assertStatus(500);
    } finally {
        DB::statement('ALTER FUNCTION registrar_evento_onvio_fora(jsonb) RENAME TO registrar_evento_onvio');
    }

    $sensiveis = [$corpo['cliente_onvio'], 'ACME', $corpo['titulo'], $corpo['assunto'], $corpo['link'], 'onvio.com.br',
        $corpo['message_id'], TOKEN_ONVIO, hash('sha256', TOKEN_ONVIO)];
    $vaza = function (...$args) use ($sensiveis) {
        $texto = json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach ($sensiveis as $s) {
            if (str_contains($texto, $s)) {
                return true;
            }
        }

        return false;
    };
    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log', 'write'] as $metodo) {
        Log::shouldNotHaveReceived($metodo, $vaza);
    }

    Log::shouldHaveReceived('log', fn ($nivel, $msg, $ctx) => $nivel === 'info' && $ctx === [
        'status' => 200, 'resultado' => 'registrado', 'onvio_id' => '7B4B073A38514C699F4DFDC30D13848C', 'evento' => 'cadastrada',
    ]);
    Log::shouldHaveReceived('warning', fn ($msg, $ctx) => $ctx === ['status' => 401, 'resultado' => 'nao_autorizado']);
    Log::shouldHaveReceived('error', fn ($msg, $ctx) => $ctx['status'] === 500 && $ctx['excecao'] === 'QueryException');
});

it('dp:token-onvio gera token cujo SHA-256 bate com a linha do .env e autentica no endpoint', function () {
    expect(Artisan::call('dp:token-onvio'))->toBe(0);
    $saida = Artisan::output();

    expect(preg_match('/^ONVIO_API_TOKEN_SHA256=([0-9a-f]{64})$/m', $saida, $h))->toBe(1);
    expect(preg_match('/^([A-Za-z0-9_-]{43})$/m', $saida, $t))->toBe(1);
    expect(hash('sha256', $t[1]))->toBe($h[1]);

    config(['dp.integracao.onvio_token_sha256' => $h[1]]);
    enviarOnvio($this, corpoOnvio(), 'Bearer '.$t[1])->assertOk()->assertJson(['resultado' => 'registrado']);
    enviarOnvio($this, corpoOnvio('ferias-tramite'))->assertStatus(401);   // o token antigo deixa de valer

    Artisan::call('dp:token-onvio');
    expect(Artisan::output())->not->toContain($t[1]);   // aleatório a cada execução
});
