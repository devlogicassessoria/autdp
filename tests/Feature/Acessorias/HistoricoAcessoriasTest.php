<?php

use App\Domain\Acessorias\AlertaConferencia;
use App\Domain\Acessorias\MontarConferencia;
use App\Domain\Acessorias\SincronizarConferencia;
use App\Domain\Competencias\AbrirCompetencia;
use App\Livewire\ConferenciaAcessorias;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

/*
| Visualização e linha do tempo das entregas do Acessórias (§6c, decisão de 25/11/2026).
| Tudo FICTÍCIO: documentos, nomes, e-mails, telefones, IPs e arquivos. Acessórias sempre falso (Http::fake).
*/

const HIST_ACS_DOC_A = '11111111000111';
const HIST_ACS_DOC_B = '22222222000122';
const HIST_ACS_CLIENTE = 'CLIENTE FICTICIO SOBRENOME';
const HIST_ACS_EMAIL = 'cliente.ficticio@exemplo.invalid';
const HIST_ACS_FONE = '62 97777-1234';
const HIST_ACS_IP = '198.51.100.23';
const HIST_ACS_ARQUIVO = 'Folha Ficticia (15).pdf';
const HIST_ACS_ANALISTA = 'ANALISTA INTERNA FICTICIA';

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-24 10:00:00');
    config()->set('dp.acessorias.base_url', 'https://api.acessorias.com');
    config()->set('dp.acessorias.token', 'token-teste-hist');
    config()->set('dp.acessorias.tentativas', 2);
    Http::preventStrayRequests();
    Sleep::fake();

    $this->gerente = User::factory()->gerente()->create(['nome' => 'GERENTE G']);
    $this->visualizador = User::factory()->visualizador()->create();
    $this->a = Empresa::factory()->create(['razao_social' => 'EMPRESA ALFA', 'documento' => HIST_ACS_DOC_A]);
    $this->b = Empresa::factory()->create(['razao_social' => 'EMPRESA BETA', 'documento' => HIST_ACS_DOC_B]);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-24');

    $this->respostas = [
        HIST_ACS_DOC_A => [
            // Folha: enviada por agendamento, 2 acessos pelo link do e-mail.
            histAcsEntrega('RecibodePagamento', 'Ent. antecipada', '2026-11-10', 1001, lida: true, comentarios: [
                histAcsComentario('2026-11-10 09:15:00', 'Mudou o Status: de Pendente para Ent. antecipada. Anexo: '.HIST_ACS_ARQUIVO.' (IP: '.HIST_ACS_IP.') (e-Contínuo)'
                    ."\n• 10/11/2026 14:40:57 Guia enviada (via agendamento) para ".HIST_ACS_CLIENTE.'.'
                    ."\n• 12/11/2026 10:44:23 ".HIST_ACS_CLIENTE.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_ACS_IP.' - e-mail: '.HIST_ACS_EMAIL.'.'),
                histAcsComentario('2026-11-13 08:01:02', '• 13/11/2026 08:01:02 '.HIST_ACS_CLIENTE.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_ACS_IP.' - e-mail: '.HIST_ACS_EMAIL.'.'),
            ]),
            // FGTS: ainda pendente (não lida) na 1ª sincronização.
            histAcsEntrega('GUIA FGTS', 'Pendente', null, 1002),
            // INSS: já estava lida na 1ª consulta, sem linha de acesso no histórico.
            histAcsEntrega('GUIA DARF INSS-IRRF', 'Ent. PzTéc', '2026-11-18', 1003, lida: true, comentarios: [
                histAcsComentario('2026-11-18 11:00:00', '• Guia enviada para '.HIST_ACS_CLIENTE.' (E-mail: '.HIST_ACS_EMAIL.' / WhatsApp: '.HIST_ACS_FONE.')'),
            ]),
        ],
        HIST_ACS_DOC_B => [
            // Folha lida, sem EntID (sem acompanhamento possível): data não informada.
            histAcsEntrega('RecibodePagamento', 'Ent. antecipada', '2026-11-10', null, lida: true),
            // FGTS enviada e não lida.
            histAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-11-11', 2002, comentarios: [
                histAcsComentario('2026-11-11 16:00:00', 'Anexo: '.HIST_ACS_ARQUIVO.' (IP: '.HIST_ACS_IP.')'
                    ."\n• Guia enviada para ".HIST_ACS_CLIENTE.' (WhatsApp: '.HIST_ACS_FONE.')'
                    ."\n• Comentário livre: ligar para ".HIST_ACS_CLIENTE.' no '.HIST_ACS_FONE),
            ]),
            // INSS: uma visualização só.
            histAcsEntrega('GUIA DARF INSS-IRRF', 'Ent. PzTéc', '2026-11-18', 2003, lida: true, comentarios: [
                histAcsComentario('2026-11-19 07:30:00', '• 19/11/2026 07:30:00 '.HIST_ACS_CLIENTE.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_ACS_IP.' - e-mail: '.HIST_ACS_EMAIL.'.'),
            ]),
        ],
    ];
    Http::fake(function (Request $r) {
        preg_match('#/deliveries/([0-9A-Z]+)/#', $r->url(), $m);
        $entregas = $this->respostas[$m[1] ?? ''] ?? null;

        return $entregas === null
            ? Http::response('', 204)
            : Http::response(['ID' => '1', 'Identificador' => $m[1], 'Razao' => HIST_ACS_CLIENTE, 'Entregas' => $entregas], 200);
    });
});

function histAcsComentario(string $data, string $texto): array
{
    return ['Nome' => HIST_ACS_CLIENTE, 'Email' => HIST_ACS_EMAIL, 'Data' => $data, 'Texto' => $texto];
}

function histAcsEntrega(string $nome, string $status, ?string $enviado, ?int $entId, bool $lida = false, array $comentarios = []): array
{
    $item = [
        'Nome' => $nome,
        'EntCompetencia' => '2026-11-01',
        'EntDtPrazo' => '2026-12-19',
        'EntDtAtraso' => '2026-12-24',
        'EntDtEntrega' => $enviado ?? '0000-00-00',
        'EntDtFinalizacao' => $enviado === null ? '' : $enviado.' 10:00:00',
        'EntGuiaLida' => $lida ? 'Guia já acessada/lida' : '',
        'Status' => $status,
        'RespEntrega' => HIST_ACS_ANALISTA,
        'Comentarios' => $comentarios,
    ];
    if ($entId !== null) {
        $item['Config'] = ['EntID' => (string) $entId, 'RespEntrega' => HIST_ACS_ANALISTA, 'RespPrazo' => 'OUTRA ANALISTA',
            'RespEntregaEmail' => 'analista.interna@exemplo.invalid', 'RespPrazoEmail' => 'outra@exemplo.invalid'];
    }

    return $item;
}

function histAcsSincronizar(): void
{
    expect(app(SincronizarConferencia::class)->executar('2026-11', 'agendada')->concluida())->toBeTrue();
}

function histAcsEntregaDb(Empresa $empresa, string $servico): object
{
    return DB::table('acessorias_entregas')->where('empresa_id', $empresa->id)->where('servico_codigo', $servico)->sole();
}

function histAcsLeitura(Empresa $empresa, int $entId): ?object
{
    return DB::table('acessorias_leituras')->where('empresa_id', $empresa->id)->where('ent_id', $entId)->first();
}

/** Tudo o que está gravado nas tabelas acessorias_*, como texto. */
function histAcsBancoComoTexto(): string
{
    $texto = '';
    foreach (['acessorias_sincronizacoes', 'acessorias_consultas', 'acessorias_entregas', 'acessorias_entrega_eventos', 'acessorias_leituras'] as $tabela) {
        $texto .= DB::selectOne("SELECT coalesce(string_agg(t::text, '|'), '') AS v FROM {$tabela} t")->v;
    }

    return $texto;
}

/** Dados pessoais fictícios que nunca podem aparecer no banco nem na tela. */
function histAcsProibidos(): array
{
    return [HIST_ACS_CLIENTE, 'FICTICIO', HIST_ACS_EMAIL, 'exemplo.invalid', '@', '97777', HIST_ACS_IP, '198.51', 'Folha Ficticia', '.pdf',
        'Comentário livre', 'ligar para', 'OUTRA ANALISTA', 'e-Contínuo'];
}

function histAcsTabelasDp(): array
{
    $out = [];
    foreach (['registros', 'registro_etapas', 'historico', 'solicitacoes', 'empresas'] as $tabela) {
        $out[$tabela] = (array) DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS h FROM {$tabela} t");
    }

    return $out;
}

// ---------------------------------------------------------------- sincronização

it('grava EntID, responsável interno, envio e visualizações do histórico e a linha do tempo', function () {
    histAcsSincronizar();

    $folha = histAcsEntregaDb($this->a, 'folha');
    expect($folha->ent_id)->toBe(1001)
        ->and($folha->responsavel_entrega)->toBe(HIST_ACS_ANALISTA)
        ->and($folha->visualizacoes)->toBe(2)
        ->and(Carbon::parse($folha->primeira_visualizacao_em)->format('Y-m-d H:i:s'))->toBe('2026-11-12 10:44:23')
        ->and(Carbon::parse($folha->ultima_visualizacao_em)->format('Y-m-d H:i:s'))->toBe('2026-11-13 08:01:02')
        ->and(Carbon::parse($folha->enviada_em)->format('Y-m-d H:i:s'))->toBe('2026-11-10 14:40:57')
        ->and($folha->canal_envio)->toBe('agendamento');

    $inss = histAcsEntregaDb($this->a, 'inss');
    expect($inss->visualizacoes)->toBe(0)->and($inss->primeira_visualizacao_em)->toBeNull()
        ->and($inss->canal_envio)->toBe('email_whatsapp');

    $semId = histAcsEntregaDb($this->b, 'folha');
    expect($semId->ent_id)->toBeNull()->and($semId->guia_lida)->toBeTrue();

    $eventos = DB::table('acessorias_entrega_eventos')->where('empresa_id', $this->a->id)->where('ent_id', 1001)
        ->orderBy('ocorrido_em')->orderBy('id')->get(['tipo', 'status_de', 'status_para', 'canal', 'com_anexo'])
        ->map(fn ($e) => array_values((array) $e))->all();
    expect($eventos)->toBe([
        ['status', 'Pendente', 'Ent. antecipada', null, true],
        ['envio', null, null, 'agendamento', null],
        ['visualizacao', null, null, 'link_email', null],
        ['visualizacao', null, null, 'link_email', null],
    ]);

    // B/fgts: anexo + envio por WhatsApp + linha livre (vira "outro", sem texto).
    expect(DB::table('acessorias_entrega_eventos')->where('empresa_id', $this->b->id)->where('ent_id', 2002)->orderBy('id')->pluck('tipo')->all())
        ->toBe(['anexo', 'envio', 'outro']);
    // Entrega sem EntID não gera eventos.
    expect(DB::table('acessorias_entrega_eventos')->whereNull('ent_id')->count())->toBe(0);
});

it('acompanha a leitura entre duas sincronizações e o acompanhamento sobrevive à substituição da fotografia', function () {
    histAcsSincronizar();   // 24/11 10:00

    $fgts = histAcsLeitura($this->a, 1002);
    expect(Carbon::parse($fgts->nao_lida_visto_em)->format('Y-m-d H:i'))->toBe('2026-11-24 10:00')
        ->and($fgts->lida_detectada_em)->toBeNull()
        ->and($fgts->lida_no_primeiro_acompanhamento)->toBeFalse();
    $idLeitura = $fgts->id;
    $eventosAntes = DB::table('acessorias_entrega_eventos')->pluck('id')->all();

    // 25/11: FGTS foi enviada e lida (sem linha de acesso no histórico).
    $this->respostas[HIST_ACS_DOC_A][1] = histAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-11-24', 1002, lida: true);
    $this->travelTo('2026-11-25 10:00:00');
    histAcsSincronizar();

    $fgts = histAcsLeitura($this->a, 1002);
    expect($fgts->id)->toBe($idLeitura)
        ->and(Carbon::parse($fgts->nao_lida_visto_em)->format('Y-m-d H:i'))->toBe('2026-11-24 10:00')
        ->and(Carbon::parse($fgts->lida_detectada_em)->format('Y-m-d H:i'))->toBe('2026-11-25 10:00')
        ->and($fgts->lida_no_primeiro_acompanhamento)->toBeFalse();

    // A fotografia e a linha do tempo foram substituídas; o acompanhamento não.
    expect(DB::table('acessorias_entrega_eventos')->whereIn('id', $eventosAntes)->count())->toBe(0)
        ->and(DB::table('acessorias_entrega_eventos')->count())->toBeGreaterThan(0)
        ->and(DB::table('acessorias_leituras')->count())->toBe(5);

    // 26/11: depois de lida, um "não lida" é ignorado e uma nova consulta não muda nada.
    $this->respostas[HIST_ACS_DOC_A][1] = histAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-11-24', 1002);
    $this->travelTo('2026-11-26 10:00:00');
    histAcsSincronizar();
    expect((array) histAcsLeitura($this->a, 1002))->toBe((array) $fgts);
});

it('guia já lida na primeira consulta = lida no primeiro acompanhamento; não lida só tem nao_lida_visto_em', function () {
    histAcsSincronizar();

    $inss = histAcsLeitura($this->a, 1003);
    expect($inss->lida_no_primeiro_acompanhamento)->toBeTrue()
        ->and($inss->nao_lida_visto_em)->toBeNull()
        ->and(Carbon::parse($inss->lida_detectada_em)->format('Y-m-d H:i'))->toBe('2026-11-24 10:00');

    $naoLida = histAcsLeitura($this->b, 2002);
    expect($naoLida->lida_detectada_em)->toBeNull()->and($naoLida->nao_lida_visto_em)->not->toBeNull();

    // Sem EntID não há acompanhamento.
    expect(DB::table('acessorias_leituras')->where('empresa_id', $this->b->id)->pluck('ent_id')->sort()->values()->all())->toBe([2002, 2003]);
});

it('LGPD: nenhum nome, e-mail, telefone, IP, arquivo ou texto livre do cliente chega ao banco', function () {
    histAcsSincronizar();

    $banco = histAcsBancoComoTexto();
    expect($banco)->toContain(HIST_ACS_ANALISTA);
    foreach (histAcsProibidos() as $proibido) {
        expect($banco)->not->toContain($proibido);
    }
});

it('só GET, com comments e config, e nunca altera registros, etapas, histórico, solicitações nem empresas', function () {
    $antes = histAcsTabelasDp();

    histAcsSincronizar();

    expect(histAcsTabelasDp())->toBe($antes);
    expect(collect(Http::recorded())->map(fn (array $par) => $par[0]->method())->unique()->values()->all())->toBe(['GET']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '&comments&config'));
});

// ---------------------------------------------------------------- tela

it('tela mostra cada variação da coluna Visualização, o envio e quem entregou', function () {
    histAcsSincronizar();
    $this->respostas[HIST_ACS_DOC_A][1] = histAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-11-24', 1002, lida: true);
    $this->travelTo('2026-11-25 10:00:00');
    histAcsSincronizar();

    Livewire::actingAs($this->gerente)->test(ConferenciaAcessorias::class)
        ->assertSee('Visualização')
        // exata, várias visualizações
        ->assertSee('Visualizada em 12/11/2026 10:44 (link do e-mail) · 2 visualizações, última 13/11 08:01')
        // exata, uma só (sem contagem)
        ->assertSee('Visualizada em 19/11/2026 07:30 (link do e-mail)')
        ->assertDontSee('1 visualizações')
        // detectada pelo sistema
        ->assertSee('Lida entre 24/11 10:00 e 25/11 10:00 (detectado pelo sistema)')
        // já lida no primeiro acompanhamento
        ->assertSee('Lida (antes do acompanhamento)')
        // lida sem nenhuma informação (sem EntID)
        ->assertSee('Lida — data não informada')
        // não lida
        ->assertSee('Não visualizada')
        // envio pelo histórico e responsável interno
        ->assertSee('Enviada em 10/11 14:40 (agendamento)')
        ->assertSee('Enviada em 18/11 11:00 (e-mail e WhatsApp)')
        ->assertSee('Enviada em 11/11 16:00 (WhatsApp)')
        ->assertSee('Entregue por '.HIST_ACS_ANALISTA);
});

it('linha do tempo vem no carregamento, para todos os papéis, com data, tipo, de → para, canal e anexo', function (string $papel) {
    histAcsSincronizar();
    $usuario = $papel === 'gerente' ? $this->gerente : $this->visualizador;

    $html = $this->actingAs($usuario)->get('/acessorias')->assertOk()->getContent();

    expect($html)->toContain('Linha do tempo (4)')
        ->toContain('x-data="{ aberta: false }"')
        ->toContain('10/11/2026 09:15</time> · Mudança de situação: Pendente → Ent. antecipada')
        ->toContain('anexo: sim')
        ->toContain('10/11/2026 14:40</time> · Envio da guia')
        ->toContain('canal: agendamento')
        ->toContain('12/11/2026 10:44</time> · Visualização')
        ->toContain('canal: link do e-mail')
        ->toContain('Anexo enviado')
        ->toContain('Outro registro')
        ->toContain('Entregue por '.HIST_ACS_ANALISTA);
    foreach (histAcsProibidos() as $proibido) {
        if ($proibido === '@') {
            continue; // o HTML tem @ legítimos (Livewire/Alpine); o e-mail completo é verificado abaixo
        }
        expect($html)->not->toContain($proibido);
    }
    expect($html)->not->toContain(HIST_ACS_EMAIL)->not->toContain('exemplo.invalid');
})->with(['gerente', 'visualizador']);

it('monta a conferência com linha do tempo em número fixo de queries (sem N+1) e só com SELECT', function () {
    histAcsSincronizar();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $conf = app(MontarConferencia::class)->executar('2026-11', hoje: '2026-11-25');

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($queries->count())->toBeLessThanOrEqual(8)
        ->and($queries->every(fn ($q) => str_starts_with(strtolower(ltrim($q)), 'select')))->toBeTrue()
        ->and(collect($conf->linhas)->sum(fn ($l) => collect($l->entregas)->sum(fn ($e) => count($e->eventos))))->toBe(
            DB::table('acessorias_entrega_eventos')->count()
        );
});

it('o alerta de guia não lida continua usando o envio do Acessórias (EntDtEntrega)', function () {
    histAcsSincronizar();

    // B/fgts: enviada em 11/11 (EntDtEntrega) e não lida: em 25/11, 14 dias > 5 → alerta.
    $linhas = app(MontarConferencia::class)->executar('2026-11', ['alerta' => AlertaConferencia::GUIA_NAO_LIDA], '2026-11-25')->linhas;
    expect(collect($linhas)->map(fn ($l) => [$l->empresaId, $l->servico])->all())->toBe([[$this->b->id, 'fgts']]);
});

// ---------------------------------------------------------------- GUIA DAE e documento repetido

it('GUIA DAE (fgts e inss) gera uma só série de eventos e uma leitura; as duas linhas mostram a mesma linha do tempo', function () {
    $docC = '33333333000133';
    $c = Empresa::factory()->create(['razao_social' => 'EMPRESA DOMESTICA C', 'documento' => $docC]);
    $this->respostas[$docC] = [
        histAcsEntrega('GUIA DAE', 'Ent. antecipada', '2026-11-10', 3001, lida: true, comentarios: [
            histAcsComentario('2026-11-10 09:15:00', 'Mudou o Status: de Pendente para Ent. antecipada. Anexo: '.HIST_ACS_ARQUIVO.' (IP: '.HIST_ACS_IP.')'
                ."\n• 10/11/2026 14:40:57 Guia enviada (via agendamento) para ".HIST_ACS_CLIENTE.'.'
                ."\n• 12/11/2026 10:44:23 ".HIST_ACS_CLIENTE.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_ACS_IP.' - e-mail: '.HIST_ACS_EMAIL.'.'),
        ]),
    ];

    histAcsSincronizar();

    // Duas linhas na fotografia (fgts e inss), mesma entrega.
    expect(DB::table('acessorias_entregas')->where('empresa_id', $c->id)->orderBy('servico_codigo')->pluck('servico_codigo')->all())->toBe(['fgts', 'inss'])
        ->and(DB::table('acessorias_entregas')->where('empresa_id', $c->id)->pluck('ent_id')->unique()->all())->toBe([3001]);
    // Uma série de eventos (sem duplicar) e uma leitura.
    expect(DB::table('acessorias_entrega_eventos')->where('empresa_id', $c->id)->where('ent_id', 3001)->orderBy('ocorrido_em')->orderBy('id')->pluck('tipo')->all())
        ->toBe(['status', 'envio', 'visualizacao'])
        ->and(DB::table('acessorias_leituras')->where('empresa_id', $c->id)->where('ent_id', 3001)->count())->toBe(1);

    $linhas = collect(app(MontarConferencia::class)->executar('2026-11', hoje: '2026-11-25')->linhas)
        ->filter(fn ($l) => $l->empresaId === $c->id)->keyBy('servico');
    expect($linhas->keys()->sort()->values()->all())->toBe(['fgts', 'inss']);

    $fgts = $linhas['fgts']->entregas;
    $inss = $linhas['inss']->entregas;
    expect($fgts)->toHaveCount(1)->and($inss)->toHaveCount(1)
        ->and($fgts[0]->linhaDoTempo())->toHaveCount(3)
        ->and($fgts[0]->linhaDoTempo())->toBe($inss[0]->linhaDoTempo())
        ->and($fgts[0]->visualizacao())->toBe('Visualizada em 12/11/2026 10:44 (link do e-mail)')
        ->and($inss[0]->visualizacao())->toBe($fgts[0]->visualizacao())
        ->and($inss[0]->envio())->toBe($fgts[0]->envio());
});

it('documento repetido em duas empresas: eventos e uma leitura para cada empresa', function () {
    $docRep = '44444444000144';
    $d = Empresa::factory()->create(['razao_social' => 'EMPRESA D', 'documento' => $docRep]);
    $e = Empresa::factory()->create(['razao_social' => 'EMPRESA E', 'documento' => $docRep]);
    $this->respostas[$docRep] = [
        histAcsEntrega('GUIA FGTS', 'Ent. antecipada', '2026-11-11', 4001, comentarios: [
            histAcsComentario('2026-11-11 16:00:00', '• Guia enviada para '.HIST_ACS_CLIENTE.' (WhatsApp: '.HIST_ACS_FONE.')'),
        ]),
    ];

    histAcsSincronizar();

    foreach ([$d, $e] as $empresa) {
        expect(DB::table('acessorias_leituras')->where('empresa_id', $empresa->id)->where('ent_id', 4001)->count())->toBe(1)
            ->and(DB::table('acessorias_entrega_eventos')->where('empresa_id', $empresa->id)->where('ent_id', 4001)->pluck('tipo')->all())->toBe(['envio']);
    }
    expect(DB::table('acessorias_leituras')->where('ent_id', 4001)->count())->toBe(2);
});
