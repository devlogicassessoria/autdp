<?php

use App\Domain\Acessorias\AlertaConferencia;
use App\Domain\Acessorias\CompetenciaEmEntrega;
use App\Domain\Acessorias\ConsultaAcessorias;
use App\Domain\Acessorias\LinhaConferencia;
use App\Domain\Acessorias\MontarConferencia;
use App\Domain\Acessorias\MotivoVerificar;
use App\Domain\Acessorias\SincronizacaoException;
use App\Domain\Acessorias\SincronizarConferencia;
use App\Domain\Acessorias\SituacaoConferencia;
use App\Domain\Competencias\AbrirCompetencia;
use App\Jobs\AtualizarConferenciaAcessorias;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Acessorias\ResultadoConsulta;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
| Conferência com o Acessórias (§6c): sincronização, leitura, comando, job, Gate e agendamento.
| Documentos fictícios. Acessórias sempre falso (Http::fake + preventStrayRequests).
*/

const SINC_ACS_DOC_A = '11111111000111';
const SINC_ACS_DOC_B = '12345678901';     // doméstica (CPF)
const SINC_ACS_DOC_C = '22222222000122';
const SINC_ACS_DOC_REPETIDO = '33333333000133';
const SINC_ACS_DOC_FORA = '44444444000144';
const SINC_ACS_DOC_PROLABORE = '55555555000155';
const SINC_ACS_DOC_INATIVA = '66666666000166';

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-24 10:00:00'); // terça-feira, dia útil
    config()->set('dp.acessorias.base_url', 'https://api.acessorias.com');
    config()->set('dp.acessorias.token', 'token-teste-sinc');
    config()->set('dp.acessorias.pausa_ms', 600);
    config()->set('dp.acessorias.tentativas', 3);
    Http::preventStrayRequests();
    Sleep::fake();

    $this->gerente = User::factory()->gerente()->create();
    $this->analista = User::factory()->create(['nome' => 'ANALISTA A']);
    $this->outraAnalista = User::factory()->create(['nome' => 'ANALISTA B']);

    $this->a = Empresa::factory()->create(['razao_social' => 'EMPRESA A', 'documento' => SINC_ACS_DOC_A, 'analista_id' => $this->analista->id]);
    $this->b = Empresa::factory()->tipo('domestica')->create(['razao_social' => 'EMPRESA B', 'documento' => SINC_ACS_DOC_B, 'analista_id' => $this->outraAnalista->id]);
    $this->c = Empresa::factory()->create(['razao_social' => 'EMPRESA C', 'documento' => SINC_ACS_DOC_C, 'analista_id' => $this->analista->id]);
    $this->d = Empresa::factory()->create(['razao_social' => 'EMPRESA D', 'documento' => SINC_ACS_DOC_REPETIDO]);
    $this->e = Empresa::factory()->create(['razao_social' => 'EMPRESA E', 'documento' => SINC_ACS_DOC_REPETIDO]);
    $this->semDoc = Empresa::factory()->create(['razao_social' => 'EMPRESA F', 'documento' => null]);
    $this->prolabore = Empresa::factory()->tipo('prolabore')->create(['razao_social' => 'EMPRESA P', 'documento' => SINC_ACS_DOC_PROLABORE]);
    // Ativa, mas só entra em 12/2026: sem registro em 11/2026 (consultada por ser ativa).
    $this->fora = Empresa::factory()->create(['razao_social' => 'EMPRESA FORA', 'documento' => SINC_ACS_DOC_FORA, 'inicio_competencia' => '2026-12-01']);
    // Inativa e sem registro na competência: não é consultada.
    $this->inativa = Empresa::factory()->create(['razao_social' => 'EMPRESA INATIVA', 'documento' => SINC_ACS_DOC_INATIVA, 'ativo' => false]);

    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-24');

    // Lado DP: alguns status diferentes.
    sincAcsStatus($this->a, 'folha', 'concluida', '2026-12-02');
    sincAcsStatus($this->c, 'fgts', 'concluida', '2026-12-10');

    // Respostas do Acessórias por documento: array de entregas, ou int = status HTTP sem corpo.
    $this->respostas = [
        SINC_ACS_DOC_A => [
            sincAcsEntrega('RecibodePagamento', 'Ent. antecipada', '2026-12-02'),
            sincAcsEntrega('GUIA FGTS', 'Pendente'),
            sincAcsEntrega('ExtratoMensal', 'Ent. antecipada', '2026-12-02'),      // complementar: fora do mapa
            sincAcsEntrega('Parcelamento INSS', 'Pendente'),                       // fora do escopo
            sincAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-11-05', '2026-10-01'), // outra competência
        ],
        SINC_ACS_DOC_B => [
            sincAcsEntrega('GUIA DAE', 'Ent. PzTéc', '2026-12-05', lida: 'Guia já acessada/lida'),
            sincAcsEntrega('Recibo de Pagamento - Doméstica', 'Atrasada!'),
        ],
        SINC_ACS_DOC_C => 204,
        SINC_ACS_DOC_REPETIDO => [sincAcsEntrega('GUIA FGTS', 'Pendente')],
        SINC_ACS_DOC_PROLABORE => [sincAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-12-03')],
        SINC_ACS_DOC_FORA => [sincAcsEntrega('RecibodePagamento', 'Pendente')],
    ];
    Http::fake(function (Request $r) {
        preg_match('#/deliveries/([0-9A-Z]+)/#', $r->url(), $m);
        $resposta = $this->respostas[$m[1] ?? ''] ?? 204;
        if ($resposta instanceof Throwable) {
            throw $resposta;
        }

        return is_int($resposta)
            ? Http::response('', $resposta)
            : Http::response(['ID' => '1', 'Identificador' => $m[1], 'Razao' => 'X', 'Entregas' => $resposta], 200);
    });
});

function sincAcsEntrega(string $nome, string $status, string $enviado = '0000-00-00', string $competencia = '2026-11-01', string $lida = ''): array
{
    return [
        'Nome' => $nome,
        'EntCompetencia' => $competencia,
        'EntDtPrazo' => '2026-12-19',
        'EntDtAtraso' => '2026-12-24',
        'EntDtEntrega' => $enviado,
        'EntDtFinalizacao' => $enviado === '0000-00-00' ? '' : $enviado.' 10:00:00',
        'EntGuiaLida' => $lida,
        'Status' => $status,
        'Comentarios' => [['Data' => '2026-12-01', 'Texto' => 'não deve ser gravado']],
    ];
}

function sincAcsStatus(Empresa $empresa, string $servico, string $status, ?string $conclusao = null): void
{
    DB::table('registros')->where(['competencia_id' => test()->competencia->id, 'empresa_id' => $empresa->id, 'servico_codigo' => $servico])
        ->update(['status' => $status, 'data_conclusao' => $conclusao, 'entrega_confirmada' => $conclusao !== null]);
}

function sincAcsExecutar(string $origem = 'agendada', ?User $usuario = null)
{
    return app(SincronizarConferencia::class)->executar('2026-11', $origem, $usuario);
}

/** @return array<string, list<array{servico: string, obrigacao: string, status: string}>> */
function sincAcsEntregasDe(Empresa $empresa): array
{
    return DB::table('acessorias_entregas')->where('empresa_id', $empresa->id)->orderBy('servico_codigo')->orderBy('id')
        ->get(['servico_codigo', 'obrigacao', 'status_acs'])->map(fn ($e) => [$e->servico_codigo, $e->obrigacao, $e->status_acs])->all();
}

function sincAcsConsulta(Empresa $empresa): ?string
{
    return DB::table('acessorias_consultas')->where('empresa_id', $empresa->id)->value('resultado');
}

/** Contagem + checksum de cada tabela do DP que a conferência nunca pode tocar. */
function sincAcsTabelasDp(): array
{
    $out = [];
    foreach (['registros', 'registro_etapas', 'historico', 'solicitacoes', 'empresas'] as $tabela) {
        $out[$tabela] = (array) DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS h FROM {$tabela} t");
    }

    return $out;
}

function sincAcsDocsConsultados(): array
{
    return collect(Http::recorded())->map(fn (array $par) => preg_match('#/deliveries/([0-9A-Z]+)/#', $par[0]->url(), $m) ? $m[1] : null)->all();
}

function sincAcsLinha(array $linhas, Empresa $empresa, string $servico): LinhaConferencia
{
    return collect($linhas)->sole(fn (LinhaConferencia $l) => $l->empresaId === $empresa->id && $l->servico === $servico);
}

// ---------------------------------------------------------------- sincronização

it('grava consultas e entregas: DAE vira fgts e inss, obrigação fora do mapa e outra competência são descartadas', function () {
    $r = sincAcsExecutar();

    expect($r->concluida())->toBeTrue()
        ->and(sincAcsEntregasDe($this->a))->toBe([
            ['fgts', 'GUIA FGTS', 'Pendente'],
            ['folha', 'RecibodePagamento', 'Ent. antecipada'],
        ])
        ->and(sincAcsEntregasDe($this->b))->toBe([
            ['fgts', 'GUIA DAE', 'Ent. PzTéc'],
            ['folha', 'Recibo de Pagamento - Doméstica', 'Atrasada!'],
            ['inss', 'GUIA DAE', 'Ent. PzTéc'],
        ])
        ->and(sincAcsConsulta($this->a))->toBe('ok')
        ->and(sincAcsConsulta($this->c))->toBe('sem_dados')
        ->and(sincAcsEntregasDe($this->c))->toBe([]);

    $dae = DB::table('acessorias_entregas')->where('empresa_id', $this->b->id)->where('servico_codigo', 'fgts')->first();
    expect($dae->enviado_em)->toBe('2026-12-05')
        ->and($dae->prazo_tecnico)->toBe('2026-12-19')
        ->and($dae->atraso_a_partir)->toBe('2026-12-24')
        ->and($dae->guia_lida)->toBeTrue();
    $pendente = DB::table('acessorias_entregas')->where('empresa_id', $this->a->id)->where('servico_codigo', 'fgts')->first();
    expect($pendente->enviado_em)->toBeNull()->and($pendente->finalizado_em)->toBeNull()->and($pendente->guia_lida)->toBeFalse();

    // 7 empresas consultadas (D e E contam as duas; F sem documento e a inativa ficam fora), 2 + 3 + 1 + 1 + 1 + 1 linhas.
    $s = DB::table('acessorias_sincronizacoes')->sole();
    expect($s->situacao)->toBe('concluida')
        ->and($s->origem)->toBe('agendada')
        ->and($s->disparada_por)->toBeNull()
        ->and($s->concluida_em)->not->toBeNull()
        ->and($s->empresas_consultadas)->toBe(7)
        ->and($s->entregas_lidas)->toBe(9)
        ->and($s->erros)->toBe(0)
        ->and($s->mensagem_erro)->toBeNull()
        ->and([$r->empresasConsultadas, $r->entregasLidas, $r->erros])->toBe([7, 9, 0]);
});

it('consulta documento repetido uma única vez e grava para as duas empresas; sem documento e inativa sem registro não são consultadas', function () {
    sincAcsExecutar();

    $docs = sincAcsDocsConsultados();
    expect(array_count_values($docs)[SINC_ACS_DOC_REPETIDO])->toBe(1)
        ->and($docs)->not->toContain(SINC_ACS_DOC_INATIVA)
        ->and(count($docs))->toBe(6)
        ->and(sincAcsEntregasDe($this->d))->toBe([['fgts', 'GUIA FGTS', 'Pendente']])
        ->and(sincAcsEntregasDe($this->e))->toBe([['fgts', 'GUIA FGTS', 'Pendente']])
        ->and(sincAcsConsulta($this->semDoc))->toBeNull()
        ->and(sincAcsConsulta($this->inativa))->toBeNull();
});

it('consulta empresa inativa que ainda tem registro na competência', function () {
    Empresa::whereKey($this->a->id)->update(['ativo' => false]);

    sincAcsExecutar();

    expect(sincAcsDocsConsultados())->toContain(SINC_ACS_DOC_A)
        ->and(sincAcsConsulta($this->a))->toBe('ok');
});

it('toda requisição ao Acessórias é GET', function () {
    sincAcsExecutar();

    expect(collect(Http::recorded())->map(fn (array $par) => $par[0]->method())->unique()->values()->all())->toBe(['GET']);
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});

it('segunda sincronização substitui a fotografia; erro mantém a anterior; sem_dados limpa', function () {
    sincAcsExecutar();
    $primeira = DB::table('acessorias_sincronizacoes')->value('id');

    $this->respostas[SINC_ACS_DOC_A] = [sincAcsEntrega('GUIA FGTS', 'Ent. PzTéc', '2026-12-10')];
    $this->respostas[SINC_ACS_DOC_B] = 404;   // erro de consulta
    $this->respostas[SINC_ACS_DOC_REPETIDO] = 204;   // passou a não ter entregas
    $this->travelTo('2026-11-25 10:00:00');
    $r = sincAcsExecutar();

    expect($r->concluida())->toBeTrue()
        ->and($r->erros)->toBe(1)
        ->and(sincAcsEntregasDe($this->a))->toBe([['fgts', 'GUIA FGTS', 'Ent. PzTéc']])
        // B: consulta vira erro, fotografia anterior fica (da 1ª sincronização)
        ->and(sincAcsConsulta($this->b))->toBe('erro')
        ->and(sincAcsEntregasDe($this->b))->toHaveCount(3)
        ->and(DB::table('acessorias_entregas')->where('empresa_id', $this->b->id)->distinct()->pluck('sincronizacao_id')->all())->toBe([$primeira])
        ->and(sincAcsConsulta($this->d))->toBe('sem_dados')
        ->and(sincAcsEntregasDe($this->d))->toBe([])
        ->and(DB::table('acessorias_consultas')->where('empresa_id', $this->a->id)->count())->toBe(1)
        ->and(DB::table('acessorias_consultas')->where('empresa_id', $this->a->id)->value('sincronizacao_id'))->toBe($r->id);
});

it('nunca altera registros, etapas, histórico, solicitações nem empresas', function () {
    $antes = sincAcsTabelasDp();
    expect($antes['registros']['n'])->toBeGreaterThan(0)->and($antes['registro_etapas']['n'])->toBeGreaterThan(0);

    $this->travelTo('2026-11-24 15:00:00');
    sincAcsExecutar();
    sincAcsExecutar('manual', $this->gerente);
    app(MontarConferencia::class)->executar('2026-11');
    $this->artisan('dp:conferir-acessorias', ['competencia' => '2026-11'])->assertSuccessful();

    expect(sincAcsTabelasDp())->toBe($antes);
});

// ---------------------------------------------------------------- falhas

it('sem token: falhou, sem nenhuma requisição e sem linha em andamento', function () {
    config()->set('dp.acessorias.token', null);

    $r = sincAcsExecutar();

    Http::assertNothingSent();
    expect($r->concluida())->toBeFalse()
        ->and($r->mensagemErro)->toContain('ACESSORIAS_TOKEN')
        ->and(DB::table('acessorias_sincronizacoes')->where('situacao', 'em_andamento')->exists())->toBeFalse()
        ->and(DB::table('acessorias_sincronizacoes')->value('situacao'))->toBe('falhou')
        ->and(DB::table('acessorias_sincronizacoes')->value('concluida_em'))->not->toBeNull();
});

it('token recusado (401) interrompe o lote: falhou e nada fica em andamento', function () {
    $this->respostas = array_fill_keys(array_keys($this->respostas), 401);

    $r = sincAcsExecutar();

    expect($r->concluida())->toBeFalse()
        ->and($r->mensagemErro)->toContain('HTTP 401')
        ->and($r->mensagemErro)->not->toContain('token-teste-sinc')
        ->and(count(Http::recorded()))->toBe(1)
        ->and(DB::table('acessorias_sincronizacoes')->pluck('situacao')->all())->toBe(['falhou']);
});

it('exceção inesperada: falhou com mensagem técnica sem CNPJ e nada fica em andamento', function () {
    $this->respostas[SINC_ACS_DOC_B] = new RuntimeException('falha com '.SINC_ACS_DOC_B);

    $r = sincAcsExecutar();

    $s = DB::table('acessorias_sincronizacoes')->sole();
    expect($r->concluida())->toBeFalse()
        ->and($s->situacao)->toBe('falhou')
        ->and($s->concluida_em)->not->toBeNull()
        ->and($s->mensagem_erro)->toContain('RuntimeException')
        ->and($s->mensagem_erro)->not->toContain(SINC_ACS_DOC_B);
});

it('recusa quando há sincronização em andamento recente na competência', function () {
    DB::table('acessorias_sincronizacoes')->insert(['competencia' => '2026-11-01', 'origem' => 'agendada', 'iniciada_em' => now()->subMinutes(30), 'situacao' => 'em_andamento']);

    expect(fn () => sincAcsExecutar())->toThrow(SincronizacaoException::class, 'em andamento');

    Http::assertNothingSent();
    expect(DB::table('acessorias_sincronizacoes')->count())->toBe(1);
});

it('em andamento há mais de 2 horas vira falhou (interrompida) e a nova roda', function () {
    $velha = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-11-01', 'origem' => 'agendada', 'iniciada_em' => now()->subHours(3), 'situacao' => 'em_andamento']);

    $r = sincAcsExecutar();

    $antiga = DB::table('acessorias_sincronizacoes')->find($velha);
    expect($antiga->situacao)->toBe('falhou')
        ->and($antiga->concluida_em)->not->toBeNull()
        ->and($antiga->mensagem_erro)->toContain('interrompida')
        ->and($r->concluida())->toBeTrue();
});

it('em andamento de outra competência não bloqueia', function () {
    DB::table('acessorias_sincronizacoes')->insert(['competencia' => '2026-10-01', 'origem' => 'agendada', 'iniciada_em' => now()->subMinutes(5), 'situacao' => 'em_andamento']);

    expect(sincAcsExecutar()->concluida())->toBeTrue();
});

// ---------------------------------------------------------------- leitura (MontarConferencia)

it('competência sem sincronização: tudo não consultado → verificar', function () {
    $c = app(MontarConferencia::class)->executar('2026-11', hoje: '2026-12-28');

    expect($c->ultimaSincronizacao)->toBeNull()
        ->and($c->competenciaExiste)->toBeTrue()
        ->and($c->linhas)->not->toBeEmpty()
        ->and(collect($c->linhas)->every(fn (LinhaConferencia $l) => $l->consulta === ConsultaAcessorias::NAO_CONSULTADA
            && $l->situacao() === SituacaoConferencia::VERIFICAR
            && in_array(MotivoVerificar::CONSULTA_NAO_CONSULTADA, $l->resultado->motivos, true)))->toBeTrue();
    Http::assertNothingSent();
});

it('monta a conferência juntando DP, consulta e fotografia', function () {
    sincAcsExecutar();
    $c = app(MontarConferencia::class)->executar('2026-11', hoje: '2026-12-28');
    $l = $c->linhas;

    expect($c->ultimaSincronizacao->situacao)->toBe('concluida');

    // A folha: concluída e enviada; enviada há 26 dias e não lida.
    $aFolha = sincAcsLinha($l, $this->a, 'folha');
    expect($aFolha->situacao())->toBe(SituacaoConferencia::EM_DIA)
        ->and($aFolha->resultado->alertas)->toBe([AlertaConferencia::GUIA_NAO_LIDA])
        ->and($aFolha->status)->toBe('concluida')
        ->and($aFolha->dataConclusao->format('Y-m-d'))->toBe('2026-12-02')
        ->and($aFolha->entregas[0]->enviadoEm->format('Y-m-d'))->toBe('2026-12-02')
        ->and($aFolha->analistaNome)->toBe('ANALISTA A')
        ->and($aFolha->responsavelId)->toBe($this->analista->id)
        ->and($aFolha->documento)->toBe(SINC_ACS_DOC_A);

    // A fgts: aberto nos dois; em atraso interno é calculado (prazo 14/12 < 28/12).
    $aFgts = sincAcsLinha($l, $this->a, 'fgts');
    expect($aFgts->situacao())->toBe(SituacaoConferencia::ABERTO_NOS_DOIS)
        ->and($aFgts->emAtraso)->toBeTrue()
        ->and($aFgts->situacaoDp())->toBe('em_atraso')
        ->and($aFgts->prazo->format('Y-m-d'))->toBe('2026-12-14');

    // A inss: consulta ok, sem a obrigação lá.
    expect(sincAcsLinha($l, $this->a, 'inss')->situacao())->toBe(SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS);

    // B doméstica: DAE enviada (lida) nos dois serviços; recibo "Atrasada!" com alerta próprio.
    foreach (['fgts', 'inss'] as $servico) {
        $linha = sincAcsLinha($l, $this->b, $servico);
        expect($linha->situacao())->toBe(SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP)
            ->and($linha->resultado->alertas)->toBe([]);
    }
    $bFolha = sincAcsLinha($l, $this->b, 'folha');
    expect($bFolha->situacao())->toBe(SituacaoConferencia::ABERTO_NOS_DOIS)
        ->and($bFolha->resultado->alertas)->toBe([AlertaConferencia::ACS_ATRASADA]);

    // C sem dados: aberto no DP = sem a obrigação; concluído no DP = sem envio.
    expect(sincAcsLinha($l, $this->c, 'folha')->situacao())->toBe(SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS)
        ->and(sincAcsLinha($l, $this->c, 'fgts')->situacao())->toBe(SituacaoConferencia::CONCLUIDO_SEM_ENVIO)
        ->and(sincAcsLinha($l, $this->c, 'fgts')->consulta)->toBe(ConsultaAcessorias::SEM_DADOS);

    // Documento repetido e sem documento: verificar cadastro.
    $dFgts = sincAcsLinha($l, $this->d, 'fgts');
    expect($dFgts->situacao())->toBe(SituacaoConferencia::VERIFICAR)
        ->and($dFgts->problemaCadastro)->toBe('documento_repetido')
        ->and($dFgts->resultado->motivos)->toContain(MotivoVerificar::CADASTRO_DOCUMENTO_REPETIDO);
    $fFolha = sincAcsLinha($l, $this->semDoc, 'folha');
    expect($fFolha->situacao())->toBe(SituacaoConferencia::VERIFICAR)
        ->and($fFolha->resultado->motivos)->toBe([MotivoVerificar::CADASTRO_SEM_DOCUMENTO, MotivoVerificar::CONSULTA_NAO_CONSULTADA]);

    // Pró-labore: FGTS não aplicável no DP e enviado lá.
    expect(sincAcsLinha($l, $this->prolabore, 'fgts')->situacao())->toBe(SituacaoConferencia::APLICABILIDADE_DIFERENTE)
        ->and(sincAcsLinha($l, $this->prolabore, 'fgts')->status)->toBe('nao_aplicavel');

    // Sem registro no DP e com obrigação lá: fora da carteira.
    $fora = sincAcsLinha($l, $this->fora, 'folha');
    expect($fora->situacao())->toBe(SituacaoConferencia::FORA_DA_CARTEIRA)
        ->and($fora->registroId)->toBeNull()
        ->and($fora->emAtraso)->toBeFalse();
    expect(collect($l)->where('empresaId', $this->fora->id)->count())->toBe(1);

    // Contagem do resumo bate com as linhas.
    expect(array_sum(array_map('array_sum', $c->contagemPorSituacao())))->toBe(count($l))
        ->and($c->contagemPorAlerta()[AlertaConferencia::ACS_ATRASADA]['folha'])->toBe(1);
});

it('aplica filtros de serviço, situação e analista', function () {
    sincAcsExecutar();
    $montar = app(MontarConferencia::class);

    $fgts = $montar->executar('2026-11', ['servico' => 'fgts'], '2026-12-28')->linhas;
    expect(collect($fgts)->pluck('servico')->unique()->all())->toBe(['fgts']);

    $verificar = $montar->executar('2026-11', ['situacao' => SituacaoConferencia::VERIFICAR], '2026-12-28')->linhas;
    expect($verificar)->not->toBeEmpty()
        ->and(collect($verificar)->every(fn ($l) => $l->situacao() === SituacaoConferencia::VERIFICAR))->toBeTrue();

    $daAnalista = $montar->executar('2026-11', ['analista_id' => $this->analista->id], '2026-12-28')->linhas;
    expect(collect($daAnalista)->pluck('empresaId')->unique()->sort()->values()->all())->toBe([$this->a->id, $this->c->id]);

    $naoLida = $montar->executar('2026-11', ['alerta' => AlertaConferencia::GUIA_NAO_LIDA], '2026-12-28')->linhas;
    expect(collect($naoLida)->map(fn ($l) => [$l->empresaId, $l->servico])->all())->toBe([[$this->a->id, 'folha'], [$this->prolabore->id, 'fgts']]);
});

it('monta em número fixo de queries (sem N+1) e só com SELECT', function () {
    sincAcsExecutar();
    DB::flushQueryLog();
    DB::enableQueryLog();

    app(MontarConferencia::class)->executar('2026-11', hoje: '2026-12-28');

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($queries->count())->toBeLessThanOrEqual(7)
        ->and($queries->every(fn ($q) => str_starts_with(strtolower(ltrim($q)), 'select')))->toBeTrue();
});

it('competência fechada também é conferida', function () {
    sincAcsExecutar();
    DB::table('competencias')->where('id', $this->competencia->id)->update(['status' => 'fechada', 'fechada_em' => now(), 'fechada_por' => $this->gerente->id]);

    $c = app(MontarConferencia::class)->executar('2026-11', hoje: '2026-12-28');

    expect($c->competenciaFechada)->toBeTrue()
        ->and(sincAcsLinha($c->linhas, $this->a, 'folha')->competenciaFechada)->toBeTrue()
        ->and(sincAcsLinha($c->linhas, $this->a, 'folha')->situacao())->toBe(SituacaoConferencia::EM_DIA);
});

// ---------------------------------------------------------------- comando

it('comando --resumo só lê: nenhuma chamada HTTP e nenhuma sincronização', function () {
    sincAcsExecutar();
    $chamadas = count(Http::recorded());

    $this->artisan('dp:conferir-acessorias', ['competencia' => '2026-11', '--resumo' => true])
        ->expectsOutputToContain('Conferência 11/2026')
        ->expectsOutputToContain('Em dia')
        ->expectsOutputToContain('Guia não lida')
        ->doesntExpectOutputToContain(SINC_ACS_DOC_A)
        ->doesntExpectOutputToContain('EMPRESA A')
        ->assertSuccessful();

    expect(count(Http::recorded()))->toBe($chamadas)
        ->and(DB::table('acessorias_sincronizacoes')->count())->toBe(1);
});

it('comando sem argumento sincroniza a competência em entrega (mês anterior) e as abertas (origem agendada)', function () {
    $this->artisan('dp:conferir-acessorias')
        ->expectsOutputToContain('Competência 10/2026')
        ->expectsOutputToContain('7 empresa(s) consultada(s)')
        ->doesntExpectOutputToContain(SINC_ACS_DOC_B)
        ->assertSuccessful();

    $s = DB::table('acessorias_sincronizacoes')->orderBy('competencia')->get();
    expect($s->pluck('competencia')->all())->toBe(['2026-10-01', '2026-11-01'])
        ->and($s->pluck('origem')->unique()->all())->toBe(['agendada'])
        ->and($s->pluck('disparada_por')->filter()->all())->toBe([]);
});

it('competência em entrega já aberta no sistema não é sincronizada duas vezes', function () {
    $this->travelTo('2026-12-02 10:00:00'); // em entrega = 11/2026, que já está aberta

    $this->artisan('dp:conferir-acessorias')->assertSuccessful();

    expect(DB::table('acessorias_sincronizacoes')->pluck('competencia')->all())->toBe(['2026-11-01']);
});

it('competência em entrega é a do mês anterior, inclusive na virada do ano', function (string $hoje, string $esperada) {
    expect(CompetenciaEmEntrega::referencia($hoje))->toBe($esperada);
})->with([
    'novembro → outubro' => ['2026-11-25', '2026-10-01'],
    'janeiro → dezembro do ano anterior' => ['2027-01-05', '2026-12-01'],
    'dia 31 de março → fevereiro' => ['2027-03-31', '2027-02-01'],
    'dia 1º' => ['2026-12-01', '2026-11-01'],
]);

it('comando sem token mostra mensagem clara e falha', function () {
    config()->set('dp.acessorias.token', '');

    $this->artisan('dp:conferir-acessorias', ['competencia' => '2026-11'])
        ->expectsOutputToContain('ACESSORIAS_TOKEN')
        ->assertFailed();

    Http::assertNothingSent();
});

it('comando recusa competência inválida', function () {
    $this->artisan('dp:conferir-acessorias', ['competencia' => '11/2026'])->assertFailed();
    Http::assertNothingSent();
});

it('agendado não sincroniza em fim de semana nem feriado', function (string $quando) {
    $this->travelTo($quando);

    $this->artisan('dp:conferir-acessorias', ['--agendado' => true])
        ->expectsOutputToContain('não é dia útil')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(DB::table('acessorias_sincronizacoes')->count())->toBe(0);
})->with([
    'sábado' => '2026-11-28 07:00:00',
    'domingo' => '2026-11-29 07:00:00',
    'Natal (sexta)' => '2026-12-25 07:00:00',
]);

it('agendado roda em dia útil', function () {
    $this->artisan('dp:conferir-acessorias', ['--agendado' => true])->assertSuccessful();

    expect(DB::table('acessorias_sincronizacoes')->value('situacao'))->toBe('concluida');
});

it('agenda o comando em dias de semana às 07:00, 12:00 e 17:00 (padrão), sem sobreposição', function () {
    $eventos = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'dp:conferir-acessorias --agendado'))->values();

    expect($eventos->pluck('expression')->all())->toBe(['0 7 * * 1-5', '0 12 * * 1-5', '0 17 * * 1-5']);
    foreach ($eventos as $evento) {
        expect($evento->timezone)->toBe('America/Sao_Paulo')
            ->and($evento->withoutOverlapping)->toBeTrue();
    }
});

// ---------------------------------------------------------------- Gate e job

it('só gerente ativo pode atualizar a conferência manualmente', function () {
    $colaborador = User::factory()->create();
    $visualizador = User::factory()->visualizador()->create();
    $gerenteInativo = User::factory()->gerente()->inativo()->create();

    expect(Gate::forUser($this->gerente)->allows('atualizar-conferencia-acessorias'))->toBeTrue()
        ->and(Gate::forUser($colaborador)->allows('atualizar-conferencia-acessorias'))->toBeFalse()
        ->and(Gate::forUser($visualizador)->allows('atualizar-conferencia-acessorias'))->toBeFalse()
        ->and(Gate::forUser($gerenteInativo)->allows('atualizar-conferencia-acessorias'))->toBeFalse();
});

it('o job roda a sincronização com origem manual e quem disparou', function () {
    AtualizarConferenciaAcessorias::dispatch('2026-11', $this->gerente);

    $s = DB::table('acessorias_sincronizacoes')->sole();
    expect($s->origem)->toBe('manual')
        ->and($s->disparada_por)->toBe($this->gerente->id)
        ->and($s->situacao)->toBe('concluida');
});

it('sincronização manual recusa quem não é gerente, mesmo vindo do job', function () {
    $colaborador = User::factory()->create();

    expect(fn () => sincAcsExecutar('manual', $colaborador))->toThrow(AuthorizationException::class);
    expect(fn () => (new AtualizarConferenciaAcessorias('2026-11', $colaborador))->handle(app(SincronizarConferencia::class)))
        ->toThrow(AuthorizationException::class);

    Http::assertNothingSent();
    expect(DB::table('acessorias_sincronizacoes')->count())->toBe(0);
});

it('o job é único por competência e fica na fila', function () {
    Queue::fake();

    AtualizarConferenciaAcessorias::dispatch('2026-11', $this->gerente);

    Queue::assertPushed(AtualizarConferenciaAcessorias::class, fn ($job) => $job->uniqueId() === '2026-11-01' && $job->usuario->is($this->gerente));
    expect((new AtualizarConferenciaAcessorias('2026-11-15', $this->gerente))->uniqueId())->toBe('2026-11-01')
        ->and((new AtualizarConferenciaAcessorias('2026-11', $this->gerente))->timeout)->toBeLessThan(SincronizarConferencia::LIMITE_EM_ANDAMENTO_MINUTOS * 60);
    expect(DB::table('acessorias_sincronizacoes')->count())->toBe(0);
});

// ---------------------------------------------------------------- correções da revisão

it('Acessórias fora do ar: N consultas seguidas com erro interrompem o lote e as já gravadas permanecem', function () {
    $primeira = sincAcsExecutar();
    expect($primeira->concluida())->toBeTrue();

    config()->set('dp.acessorias.max_erros_seguidos', 2);
    $this->respostas = array_fill_keys(array_keys($this->respostas), 404);
    Http::fake(fn () => Http::response('', 404));
    $this->travelTo('2026-11-25 10:00:00');
    $chamadasAntes = count(Http::recorded());

    $r = sincAcsExecutar();

    $s = DB::table('acessorias_sincronizacoes')->find($r->id);
    expect($r->concluida())->toBeFalse()
        ->and($s->situacao)->toBe('falhou')
        ->and($s->concluida_em)->not->toBeNull()
        ->and($s->mensagem_erro)->toContain('Acessórias indisponível: 2 consultas seguidas com erro')
        ->and($s->mensagem_erro)->not->toContain(SINC_ACS_DOC_A)
        ->and($s->empresas_consultadas)->toBe(2)
        ->and($s->erros)->toBe(2)
        // Só A e B consultadas (uma requisição cada: 404 não repete).
        ->and(count(Http::recorded()) - $chamadasAntes)->toBe(2)
        ->and(sincAcsConsulta($this->a))->toBe('erro')
        ->and(sincAcsConsulta($this->b))->toBe('erro')
        // Fotografia anterior de A fica; C segue com a consulta da 1ª sincronização.
        ->and(sincAcsEntregasDe($this->a))->toHaveCount(2)
        ->and(sincAcsConsulta($this->c))->toBe('sem_dados')
        ->and(DB::table('acessorias_consultas')->where('empresa_id', $this->c->id)->value('sincronizacao_id'))->toBe($primeira->id)
        ->and(DB::table('acessorias_sincronizacoes')->where('situacao', 'em_andamento')->exists())->toBeFalse();
});

it('erros não seguidos não interrompem o lote', function () {
    config()->set('dp.acessorias.max_erros_seguidos', 2);
    $this->respostas[SINC_ACS_DOC_A] = 404;
    $this->respostas[SINC_ACS_DOC_C] = 404;     // B (ok) entre A e C zera a sequência
    $this->respostas[SINC_ACS_DOC_PROLABORE] = 404;

    $r = sincAcsExecutar();

    expect($r->concluida())->toBeTrue()
        ->and($r->erros)->toBe(3)
        ->and($r->empresasConsultadas)->toBe(7);
});

it('limite padrão de erros seguidos é 5', function () {
    expect(config('dp.acessorias.max_erros_seguidos'))->toBe(5);
});

it('documento fora do padrão não é consultado, não chega ao banco e vai para verificar cadastro', function () {
    DB::table('empresas')->where('id', $this->c->id)->update(['documento' => '1234567890A']);

    $r = sincAcsExecutar();

    expect($r->concluida())->toBeTrue()
        ->and(sincAcsDocsConsultados())->not->toContain('1234567890A')
        ->and(sincAcsConsulta($this->c))->toBeNull()
        ->and(DB::table('acessorias_consultas')->where('documento', '1234567890A')->exists())->toBeFalse();

    $linhas = app(MontarConferencia::class)->executar('2026-11', hoje: '2026-11-24')->linhas;
    foreach (['folha', 'fgts', 'inss'] as $servico) {
        $l = sincAcsLinha($linhas, $this->c, $servico);
        expect($l->situacao())->toBe(SituacaoConferencia::VERIFICAR)
            ->and($l->resultado->motivos)->toContain(MotivoVerificar::CADASTRO_SEM_DOCUMENTO);
    }
    expect(MotivoVerificar::rotulo(MotivoVerificar::CADASTRO_SEM_DOCUMENTO))->toContain('válido');
});

it('trava: gravar recusa documento fora do padrão antes do upsert', function () {
    $sinc = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-11-01', 'origem' => 'agendada', 'iniciada_em' => now(), 'situacao' => 'em_andamento']);
    $gravar = new ReflectionMethod(SincronizarConferencia::class, 'gravar');

    expect(fn () => $gravar->invoke(app(SincronizarConferencia::class), $sinc, '2026-11-01', $this->c->id, '1234567890A', ResultadoConsulta::semDados()))
        ->toThrow(InvalidArgumentException::class);
    expect(DB::table('acessorias_consultas')->count())->toBe(0);
});

it('job que falha (timeout/worker parado) fecha a sincronização manual em andamento da competência', function () {
    $presa = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-11-01', 'origem' => 'manual', 'disparada_por' => $this->gerente->id, 'iniciada_em' => now()->subMinutes(50), 'situacao' => 'em_andamento']);
    $outraCompetencia = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-10-01', 'origem' => 'manual', 'disparada_por' => $this->gerente->id, 'iniciada_em' => now()->subMinutes(50), 'situacao' => 'em_andamento']);

    (new AtualizarConferenciaAcessorias('2026-11', $this->gerente))
        ->failed(new RuntimeException('Job timed out ao consultar '.SINC_ACS_DOC_A));

    $s = DB::table('acessorias_sincronizacoes')->find($presa);
    expect($s->situacao)->toBe('falhou')
        ->and($s->concluida_em)->not->toBeNull()
        ->and($s->mensagem_erro)->toBe('Interrompida: tempo limite do job ou parada do worker.')
        ->and($s->mensagem_erro)->not->toContain(SINC_ACS_DOC_A)
        ->and(DB::table('acessorias_sincronizacoes')->where('id', $outraCompetencia)->value('situacao'))->toBe('em_andamento');

    // Liberada: nova atualização da competência roda.
    expect(sincAcsExecutar('manual', $this->gerente)->concluida())->toBeTrue();
});

it('job que falha não mexe na sincronização agendada em andamento nem nas já terminadas', function () {
    $agendada = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-11-01', 'origem' => 'agendada', 'iniciada_em' => now()->subMinutes(5), 'situacao' => 'em_andamento']);
    $concluida = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-11-01', 'origem' => 'manual', 'disparada_por' => $this->gerente->id, 'iniciada_em' => now()->subHour(), 'concluida_em' => now()->subMinutes(40), 'situacao' => 'concluida']);

    (new AtualizarConferenciaAcessorias('2026-11', $this->gerente))->failed(null);

    expect(DB::table('acessorias_sincronizacoes')->where('id', $agendada)->value('situacao'))->toBe('em_andamento')
        ->and(DB::table('acessorias_sincronizacoes')->find($concluida))
        ->situacao->toBe('concluida')
        ->mensagem_erro->toBeNull();
});

it('horários do agendamento: válidos viram um agendamento cada; inválidos são ignorados com aviso; nenhum válido cai em 07:00', function (string $horarios, array $expressoes, int $avisos) {
    Log::spy();
    config()->set('dp.acessorias.horarios', $horarios);
    $this->app->instance(Schedule::class, $agenda = new Schedule('America/Sao_Paulo'));
    Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    $eventos = collect($agenda->events())->filter(fn ($e) => str_contains((string) $e->command, 'dp:conferir-acessorias --agendado'));
    expect($eventos->pluck('expression')->values()->all())->toBe($expressoes);

    if ($avisos > 0) {
        Log::shouldHaveReceived('warning')->times($avisos)->withArgs(fn (string $msg) => str_contains($msg, 'ACESSORIAS_HORARIOS com horário inválido'));
    } else {
        Log::shouldNotHaveReceived('warning');
    }
})->with([
    'padrão 07, 12 e 17' => ['07:00,12:00,17:00', ['0 7 * * 1-5', '0 12 * * 1-5', '0 17 * * 1-5'], 0],
    'um só' => ['18:30', ['30 18 * * 1-5'], 0],
    'espaços e repetido' => [' 07:00 , 07:00,12:30 ', ['0 7 * * 1-5', '30 12 * * 1-5'], 0],
    'meia-noite' => ['00:00', ['0 0 * * 1-5'], 0],
    'um inválido no meio' => ['07:00,24:00,17:00', ['0 7 * * 1-5', '0 17 * * 1-5'], 1],
    'minuto 60' => ['07:60', ['0 7 * * 1-5'], 1],
    'sem zero' => ['7:00', ['0 7 * * 1-5'], 1],
    'texto' => ['sete horas', ['0 7 * * 1-5'], 1],
    'vazio' => ['', ['0 7 * * 1-5'], 1],
]);
