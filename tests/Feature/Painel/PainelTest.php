<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Painel\ResumoPainel;
use App\Livewire\Painel;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Cenário (competência 11/2026, hoje 26/11/2026):
| ALFA (Ana, variável): 6 aplicáveis — folha concluída, FGTS aguardando documentação, 13º 1ª em atraso (prazo 25/11).
| BETA (Bruno, variável): 6 aplicáveis — INSS em andamento, folha pendente (vence 03/12), 13º 1ª em atraso.
| GAMA (sem analista, pró-labore): 3 aplicáveis (folha 30/11, INSS, DCTFWeb); FGTS e 13º não aplicáveis.
*/
beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['razao_social' => 'BETA LTDA', 'analista_id' => $this->bruno->id]);
    $this->gama = Empresa::factory()->tipo('prolabore')->create(['razao_social' => 'GAMA LTDA']);
    $this->novembro = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    $reg = fn (Empresa $e, string $s) => Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $s)->sole();
    $this->reg = $reg;
    DB::table('dp.registros')->where('id', $reg($this->alfa, 'folha')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-20']);
    DB::table('dp.registros')->where('id', $reg($this->alfa, 'fgts')->id)
        ->update(['status' => 'aguardando_documentacao', 'pendencias' => 'Falta a relação de demitidos']);
    DB::table('dp.registros')->where('id', $reg($this->beta, 'inss')->id)->update(['status' => 'em_andamento']);

    $this->travelTo('2026-11-26 09:00:00');
});

function resumo(string $responsavel = ''): ResumoPainel
{
    return new ResumoPainel('2026-11-26', $responsavel);
}

it('totais da competência: concluídas ÷ aplicáveis, atrasos, aguardando e vencendo', function () {
    expect(resumo()->totais($this->novembro))->toMatchArray([
        'aplicaveis' => 15,
        'concluidas' => 1,
        'percentual' => 6,
        'em_atraso' => 2,
        'aguardando_documentacao' => 1,
        'aguardando_validacao' => 0,
        'vencendo' => 2,           // folha GAMA 30/11 e folha BETA 03/12
    ]);
});

it('andamento por obrigação segue o catálogo e ignora não aplicáveis', function () {
    $andamento = resumo()->andamentoPorServico($this->novembro);

    expect(array_keys($andamento))->toBe(['folha', 'fgts', 'inss', 'dctf', 'd13a', 'f13a']);
    expect($andamento['folha'])->toMatchArray(['aplicaveis' => 3, 'concluidas' => 1, 'percentual' => 33]);
    expect($andamento['folha']['situacoes'])->toMatchArray(['concluida' => 1, 'pendente' => 2, 'em_atraso' => 0]);
    expect($andamento['fgts'])->toMatchArray(['aplicaveis' => 2])->and($andamento['fgts']['situacoes']['aguardando_documentacao'])->toBe(1);
    expect($andamento['d13a']['situacoes'])->toMatchArray(['em_atraso' => 2, 'pendente' => 0]);
});

it('analista × obrigação: uma linha por responsável, "sem responsável" por último', function () {
    $linhas = resumo()->analistaPorServico($this->novembro);

    expect(array_column($linhas, 'nome'))->toBe(['Ana', 'Bruno', 'Sem responsável']);
    expect($linhas[0]['total'])->toMatchArray(['aplicaveis' => 6, 'concluidas' => 1, 'em_atraso' => 1]);
    expect($linhas[0]['servicos']['folha'])->toMatchArray(['aplicaveis' => 1, 'concluidas' => 1]);
    expect($linhas[2]['total']['aplicaveis'])->toBe(3);
    expect($linhas[2]['servicos'])->not->toHaveKey('fgts');   // pró-labore: FGTS não aplicável
});

it('filtro de responsável vale para todos os blocos', function () {
    $r = resumo((string) $this->ana->id);
    expect($r->totais($this->novembro))->toMatchArray(['aplicaveis' => 6, 'em_atraso' => 1, 'vencendo' => 0]);
    expect(array_column($r->analistaPorServico($this->novembro), 'nome'))->toBe(['Ana']);
    expect($r->atrasos()['total'])->toBe(1);

    expect(resumo('nenhum')->totais($this->novembro)['aplicaveis'])->toBe(3);
});

it('listas de atenção: atrasos (mais antigos primeiro), vencimentos e aguardando documentação', function () {
    $atrasos = resumo()->atrasos();
    expect($atrasos['total'])->toBe(2)
        ->and($atrasos['itens']->pluck('razao_social')->all())->toBe(['ALFA LTDA', 'BETA LTDA'])
        ->and($atrasos['itens'][0]->dias)->toBe(-1);

    $venc = resumo()->proximosVencimentos();
    expect($venc['itens']->map(fn ($i) => "{$i->razao_social} {$i->nome_curto} {$i->prazo}")->all())
        ->toBe(['GAMA LTDA Folha 2026-11-30', 'BETA LTDA Folha 2026-12-03']);

    $aguardando = resumo()->aguardandoDocumentacao();
    expect($aguardando['total'])->toBe(1)->and($aguardando['itens'][0]->pendencias)->toBe('Falta a relação de demitidos');
});

it('listas de atenção cobrem todas as competências abertas e ignoram as fechadas', function () {
    $this->travelTo('2026-12-02 09:00:00');
    $dezembro = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-12-02');
    $hoje = new ResumoPainel('2026-12-02');

    // Folha BETA de 11 (03/12) vence enquanto 12 está aberta; as folhas fixas/pró-labore de 12 também não entram (30/12).
    expect($hoje->proximosVencimentos()['itens']->pluck('referencia')->unique()->values()->all())->toBe(['2026-11-01']);
    expect($hoje->atrasos()['total'])->toBeGreaterThan(0);

    app(FecharCompetencia::class)->executar($this->novembro, $this->gerente, true);
    expect($hoje->atrasos()['total'])->toBe(0)
        ->and($hoje->proximosVencimentos()['total'])->toBe(0)
        ->and($hoje->totais($dezembro)['aplicaveis'])->toBeGreaterThan(0);
});

it('tela do Painel mostra os blocos e links para as Rotinas', function () {
    Livewire::actingAs($this->ana)->test(Painel::class, ['competencia' => $this->novembro])
        ->assertSee('6%')->assertSee('1 de 15 concluídas')
        ->assertSee('Andamento por obrigação — 11/2026')
        ->assertSee('Fechamento da folha')
        ->assertSee(['Ana', 'Bruno', 'Sem responsável'])
        ->assertSee('Falta a relação de demitidos')
        ->assertSeeHtml(route('rotinas', ['competencia' => $this->novembro->id, 'atividade' => ($this->reg)($this->alfa, 'd13a')->id]))
        ->set('responsavel', 'eu')
        ->assertSee('1 de 6 concluídas')
        ->assertDontSee('BETA LTDA');
});

it('filtro de responsável inválido na URL é ignorado', function () {
    Livewire::withQueryParams(['responsavel' => "1' OR 1=1"])->actingAs($this->ana)
        ->test(Painel::class, ['competencia' => $this->novembro])
        ->assertOk()->assertSet('responsavel', '')->assertSee('1 de 15 concluídas');
});

it('/painel leva à competência aberta; visualizador vê; visitante vai ao login', function () {
    $this->get('/painel')->assertRedirect('/login');
    $v = User::factory()->visualizador()->create();
    $this->actingAs($v)->get('/painel')->assertRedirect(route('painel', $this->novembro));
    $this->actingAs($v)->get(route('painel', $this->novembro))->assertOk()->assertSee('Painel');
});

it('link do Painel abre a atividade nas Rotinas', function () {
    $r = ($this->reg)($this->alfa, 'fgts');
    $this->actingAs($this->ana)->get(route('rotinas', ['competencia' => $this->novembro->id, 'atividade' => $r->id]))
        ->assertOk()->assertSeeHtml('aria-label="Atividade selecionada"')->assertSeeHtml('<strong>Entrega do FGTS salário</strong>');

    // Atividade de outra competência pela URL: ignorada, sem abrir painel.
    $this->travelTo('2026-12-02 09:00:00');
    $dezembro = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-12-02');
    $this->actingAs($this->ana)->get(route('rotinas', ['competencia' => $dezembro->id, 'atividade' => $r->id]))
        ->assertOk()->assertDontSeeHtml('aria-label="Atividade selecionada"');
});

it('competência fechada aparece congelada', function () {
    app(FecharCompetencia::class)->executar($this->novembro, $this->gerente, true);
    Livewire::actingAs($this->ana)->test(Painel::class, ['competencia' => Competencia::sole()])
        ->assertSee('fechada: números congelados');
});

it('janela de vencimento: inclui hoje e hoje + 7; hoje + 8 fica fora; prazo de hoje não é atraso', function () {
    $r = ($this->reg)($this->beta, 'fgts');   // prazo 14/12
    foreach (['2026-12-14' => [true, 0], '2026-12-07' => [true, 0], '2026-12-06' => [false, 0], '2026-12-15' => [false, 1]] as $hoje => [$vence, $atraso]) {
        $resumo = new ResumoPainel($hoje, (string) $this->bruno->id);
        expect($resumo->proximosVencimentos()['itens']->contains('id', $r->id))->toBe($vence, "vencimento em {$hoje}")
            ->and($resumo->atrasos()['itens']->contains('id', $r->id))->toBe((bool) $atraso, "atraso em {$hoje}");
    }
});

it('card e lista de aguardando documentação batem, mesmo com prazo vencido', function () {
    // FGTS da ALFA aguardando documentação, prazo 14/12; em 15/12 está em atraso.
    $r = new ResumoPainel('2026-12-15');
    expect($r->totais($this->novembro)['aguardando_documentacao'])->toBe(1)
        ->and($r->aguardandoDocumentacao()['total'])->toBe(1)
        ->and($r->atrasos()['itens']->contains('razao_social', 'ALFA LTDA'))->toBeTrue();
});

it('competência fechada com pendências: cards de vencendo e atraso usam o mesmo critério', function () {
    app(FecharCompetencia::class)->executar($this->novembro, $this->gerente, true);
    expect(resumo()->totais($this->novembro->fresh()))->toMatchArray(['em_atraso' => 2, 'vencendo' => 2]);
});

it('analistas em ordem alfabética do português', function () {
    $alvaro = User::factory()->create(['nome' => 'Álvaro']);
    DB::table('dp.registros')->where('id', ($this->reg)($this->gama, 'folha')->id)->update(['responsavel_id' => $alvaro->id]);

    expect(array_column(resumo()->analistaPorServico($this->novembro), 'nome'))->toBe(['Álvaro', 'Ana', 'Bruno', 'Sem responsável']);
});
