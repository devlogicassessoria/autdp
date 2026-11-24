<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Cronograma\CronogramaCompetencia;
use App\Livewire\Cronograma;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Feriado;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use App\Services\Exportacao\ExportadorCompetencia;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Competência 11/2026, hoje 26/11/2026.
| ALFA (Ana, variável): folha concluída, FGTS aguardando documentação.
| BETA (Bruno, variável): tudo pendente.
| GAMA (sem analista, pró-labore): folha 30/11, INSS, DCTFWeb; FGTS e 13º não aplicáveis.
*/
beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->alfa = Empresa::factory()->create(['razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id, 'documento' => '11144477735']);
    $this->beta = Empresa::factory()->create(['razao_social' => 'BETA LTDA', 'analista_id' => $this->bruno->id]);
    $this->gama = Empresa::factory()->tipo('prolabore')->create(['razao_social' => 'GAMA LTDA']);
    $this->novembro = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    $reg = fn (Empresa $e, string $s) => Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $s)->sole();
    DB::table('registros')->where('id', $reg($this->alfa, 'folha')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-20']);
    DB::table('registros')->where('id', $reg($this->alfa, 'fgts')->id)
        ->update(['status' => 'aguardando_documentacao', 'pendencias' => 'Falta a relação de demitidos']);

    $this->travelTo('2026-11-26 09:00:00');
});

/** Lê a planilha baixada e apaga o arquivo (o TestResponse não envia, então não apagaria). */
function lerBaixada($resposta): array
{
    $arquivo = $resposta->baseResponse->getFile()->getPathname();
    $abas = lerPlanilha($arquivo);
    unlink($arquivo);

    return $abas;
}

function cronograma(string $responsavel = ''): CronogramaCompetencia
{
    $feriados = Feriado::query()->get()->mapWithKeys(fn ($f) => [substr((string) $f->data, 0, 10) => $f->descricao])->all();

    return new CronogramaCompetencia('2026-11-26', $feriados, $responsavel);
}

/** @return array<string, object> "prazo servico" → linha */
function prazosPorChave(array $prazos): array
{
    return collect($prazos)->keyBy(fn ($p) => "{$p->prazo} {$p->servico_codigo}".($p->tipo_folha ? ":{$p->tipo_folha}" : ''))->all();
}

it('agrupa as atividades aplicáveis por data de prazo e obrigação', function () {
    $p = prazosPorChave(cronograma()->prazos($this->novembro));

    expect(array_keys($p))->toBe([
        '2026-11-25 d13a', '2026-11-30 folha:prolabore', '2026-12-03 folha:variavel',
        '2026-12-14 fgts', '2026-12-14 inss', '2026-12-14 f13a', '2026-12-21 dctf',
    ]);
    expect($p['2026-11-25 d13a'])->previstas->toBe(2)->concluidas->toBe(0)->abertas->toBe(2)->estado->toBe('atraso');
    expect($p['2026-12-03 folha:variavel'])->previstas->toBe(2)->concluidas->toBe(1)->abertas->toBe(1)->estado->toBe('aberto');
    expect($p['2026-12-14 fgts']->previstas)->toBe(2);          // GAMA (pró-labore) não tem FGTS
    expect($p['2026-12-21 dctf']->previstas)->toBe(3);          // 20/12 é domingo
});

it('prazo sem nada em aberto fica "ok"; suspensa fica à parte, fora das previstas', function () {
    DB::table('registros')->where('servico_codigo', 'folha')->where('empresa_id', $this->beta->id)
        ->update(['status' => 'suspensa']);

    expect(prazosPorChave(cronograma()->prazos($this->novembro))['2026-12-03 folha:variavel'])
        ->previstas->toBe(1)->suspensas->toBe(1)->concluidas->toBe(1)->abertas->toBe(0)->estado->toBe('ok');
    Livewire::actingAs($this->ana)->test(Cronograma::class, ['competencia' => $this->novembro])->assertSee('Folha c/ variáveis: 1/1')->assertSee('+1 susp.');
});

it('filtra por responsável', function () {
    $p = prazosPorChave(cronograma((string) $this->ana->id)->prazos($this->novembro));
    expect($p['2026-11-25 d13a']->previstas)->toBe(1)->and($p)->not->toHaveKey('2026-11-30 folha:prolabore');

    expect(prazosPorChave(cronograma('nenhum')->prazos($this->novembro)))->toHaveKeys(['2026-11-30 folha:prolabore', '2026-12-21 dctf']);
});

it('calendário vai do mês da competência ao do último prazo, com feriados e dias não úteis', function () {
    $c = cronograma();
    $meses = $c->meses($this->novembro, $c->prazos($this->novembro));

    expect(array_column($meses, 'rotulo'))->toBe(['novembro/2026', 'dezembro/2026']);

    $dias = collect($meses[0]['semanas'])->flatten(1)->filter()->keyBy('data');
    expect($meses[0]['semanas'][0][0]['data'])->toBe('2026-11-01');    // 01/11/2026 é domingo
    expect($dias['2026-11-20'])->toMatchArray(['util' => false, 'feriado' => 'Dia Nacional de Zumbi e da Consciência Negra']);
    expect($dias['2026-11-28']['util'])->toBeFalse();                  // sábado
    expect($dias['2026-11-26'])->toMatchArray(['util' => true, 'hoje' => true]);
    expect($dias['2026-11-25']['prazos'])->toHaveCount(1);
    expect(collect($meses[1]['semanas'])->every(fn ($s) => count($s) === 7))->toBeTrue();
});

it('competência 12 mostra dezembro e janeiro', function () {
    $this->travelTo('2026-12-02 09:00:00');
    $dezembro = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-12-02');
    $c = cronograma();

    expect(array_column($c->meses($dezembro, $c->prazos($dezembro)), 'rotulo'))->toBe(['dezembro/2026', 'janeiro/2027']);
});

it('tela do Cronograma mostra calendário, tabela e links para as Rotinas', function () {
    Livewire::actingAs($this->ana)->test(Cronograma::class, ['competencia' => $this->novembro])
        ->assertSee(['novembro/2026', 'dezembro/2026', 'Consciência Negra'])
        ->assertSee('13º 1ª: 0/2')
        ->assertSee('vencido com pendências')
        ->assertSeeHtml(route('rotinas', ['competencia' => $this->novembro->id, 'servico' => 'd13a']))
        ->assertSeeHtml(route('competencias.excel', $this->novembro->id))
        ->set('responsavel', 'eu')
        ->assertSee('13º 1ª: 0/1');

    auth()->logout();
    $this->get('/cronograma')->assertRedirect('/login');
    $this->actingAs($this->ana)->get('/cronograma')->assertRedirect(route('cronograma', $this->novembro));
});

it('exporta o Excel: Resumo, uma aba por obrigação e a cópia completa, sem CPF/CNPJ', function () {
    $resposta = $this->actingAs($this->ana)->post(route('competencias.excel', $this->novembro->id));

    $resposta->assertOk()->assertDownload('Competencia DP 2026-11 (parcial).xlsx');
    $abas = lerBaixada($resposta);

    expect(array_keys($abas))->toBe(['Resumo', 'Folha', 'FGTS', 'INSS', 'DCTFWeb', '13º 1ª', 'FGTS 13º 1ª', ExportadorCompetencia::ABA_TODAS]);

    // Resumo: título, cabeçalho e uma linha por empresa (ordem alfabética).
    expect($abas['Resumo'][1])->toBe(['Código', 'Razão social', 'Tipo de folha', 'Folha', 'FGTS', 'INSS', 'DCTFWeb', '13º 1ª', 'FGTS 13º 1ª']);
    expect(array_column(array_slice($abas['Resumo'], 2), 1))->toBe(['ALFA LTDA', 'BETA LTDA', 'GAMA LTDA']);
    expect(array_slice($abas['Resumo'][2], 3))->toBe(['Concluída', 'Aguardando documentação', 'Pendente', 'Pendente', 'Em atraso', 'Pendente']);
    expect($abas['Resumo'][4][4])->toBe('—');                         // GAMA: FGTS não aplicável

    // Abas por obrigação: só aplicáveis.
    expect($abas['Folha'])->toHaveCount(4)->and($abas['FGTS'])->toHaveCount(3);
    expect($abas['FGTS'][1])->toContain('Falta a relação de demitidos');

    expect($abas[ExportadorCompetencia::ABA_TODAS])->toHaveCount(1 + 3 * 6);
    expect(implode(' ', array_map('strval', array_merge(...array_merge(...array_values($abas))))))->not->toContain('11144477735');

    expect(Historico::where(['entidade' => 'competencia', 'acao' => 'exportacao'])->sole())
        ->usuario_id->toBe($this->ana->id);
});

it('visualizador exporta; usuário inativo e visitante não', function () {
    lerBaixada($this->actingAs(User::factory()->visualizador()->create())->post(route('competencias.excel', $this->novembro->id))->assertOk());
    $this->actingAs(User::factory()->inativo()->create())->post(route('competencias.excel', $this->novembro->id))->assertRedirect('/login');
    auth()->logout();
    $this->post(route('competencias.excel', $this->novembro->id))->assertRedirect('/login');
    // GET não exporta (gravaria histórico por link/prefetch).
    $this->actingAs($this->ana)->get('/competencias/'.$this->novembro->id.'/excel')->assertStatus(405);
});

it('nome curto de serviço novo repetido ou inválido não trava o fechamento', function () {
    DB::table('servicos')->insert([
        ['codigo' => 'x1', 'nome' => 'Teste 1', 'nome_curto' => 'FOLHA', 'regra_prazo' => '{"tipo":"dia_fixo","dia":14,"mes":"seguinte"}', 'ordem' => 20, 'tipos_aplicaveis' => '{variavel}'],
        ['codigo' => 'x2', 'nome' => 'Teste 2', 'nome_curto' => '???', 'regra_prazo' => '{"tipo":"dia_fixo","dia":14,"mes":"seguinte"}', 'ordem' => 21, 'tipos_aplicaveis' => '{variavel}'],
        ['codigo' => 'x3', 'nome' => 'Teste 3', 'nome_curto' => "'Resumo'", 'regra_prazo' => '{"tipo":"dia_fixo","dia":14,"mes":"seguinte"}', 'ordem' => 22, 'tipos_aplicaveis' => '{variavel}'],
    ]);
    $base = Registro::query()->where('empresa_id', $this->beta->id)->where('servico_codigo', 'fgts')->sole();
    foreach (['x1', 'x2', 'x3'] as $codigo) {
        DB::table('registros')->insert(['competencia_id' => $this->novembro->id, 'empresa_id' => $this->beta->id, 'servico_codigo' => $codigo,
            'tipo_folha' => 'variavel', 'prazo' => $base->prazo, 'prazo_base' => $base->prazo_base, 'status' => 'pendente']);
    }

    $arquivo = app(FecharCompetencia::class)->executar($this->novembro, $this->gerente, true);
    $abas = array_keys(lerPlanilha(Storage::disk('local')->path($arquivo)));

    expect($abas)->toContain('FOLHA (2)', 'x2', 'Resumo (2)')
        ->and(count(array_unique(array_map('mb_strtolower', $abas))))->toBe(count($abas));
});

it('texto que começa com "=" sai como texto, nunca como fórmula', function () {
    DB::table('registros')->where('empresa_id', $this->beta->id)->where('servico_codigo', 'folha')
        ->update(['observacoes' => '=HYPERLINK("http://exemplo.invalid","clique")']);

    $resposta = $this->actingAs($this->ana)->post(route('competencias.excel', $this->novembro->id));
    $arquivo = $resposta->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    $zip->open($arquivo);
    $xml = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $xml .= $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($arquivo);

    expect($xml)->not->toContain('<f>')->and($xml)->toContain('=HYPERLINK');
});

it('competência fechada também exporta, com nome "(fechada)"', function () {
    app(FecharCompetencia::class)->executar($this->novembro, $this->gerente, true);
    $resposta = $this->actingAs($this->ana)->post(route('competencias.excel', $this->novembro->id));
    $resposta->assertDownload('Competencia DP 2026-11 (fechada).xlsx');
    expect(lerBaixada($resposta)['Resumo'][0][0])->toBe('Competência 11/2026 (fechada)');
});

it('erro na exportação não deixa arquivo temporário', function () {
    $this->mock(ExportadorCompetencia::class, function ($m) {
        $m->shouldReceive('escrever')->andReturnUsing(function ($c, $arquivo) {
            file_put_contents($arquivo, 'dados');
            throw new RuntimeException('falhou');
        });
    });
    $antes = glob(storage_path('app/private/tmp/dp-export-*')) ?: [];

    $this->withoutExceptionHandling();
    expect(fn () => $this->actingAs($this->ana)->post(route('competencias.excel', $this->novembro->id)))->toThrow(RuntimeException::class);
    expect(glob(storage_path('app/private/tmp/dp-export-*')) ?: [])->toBe($antes);
});

it('responsável forjado no Cronograma é ignorado', function () {
    Livewire::withQueryParams(['responsavel' => "1' OR 1=1"])->actingAs($this->ana)
        ->test(Cronograma::class, ['competencia' => $this->novembro])
        ->assertOk()->assertSet('responsavel', '')->assertSee('13º 1ª: 0/2');
});

it('mês que começa no sábado completa a primeira e a última semana', function () {
    // 01/05/2027 é sábado.
    $this->travelTo('2027-05-03 09:00:00');
    DB::table('competencias')->insert(['referencia' => '2027-05-01', 'status' => 'aberta']);
    $maio = Competencia::query()->where('referencia', '2027-05-01')->sole();
    $meses = cronograma()->meses($maio, []);

    expect($meses)->toHaveCount(1)
        ->and(array_slice($meses[0]['semanas'][0], 0, 6))->toBe([null, null, null, null, null, null])
        ->and($meses[0]['semanas'][0][6]['data'])->toBe('2027-05-01')
        ->and(collect($meses[0]['semanas'])->every(fn ($s) => count($s) === 7))->toBeTrue();
});

it('fechamento da folha sai separado por tipo; as demais obrigações não', function () {
    $fixa = Empresa::factory()->tipo('fixa')->create(['razao_social' => 'FIXA LTDA']);
    $dom = Empresa::factory()->tipo('domestica')->create(['razao_social' => 'MARIA']);
    app(GeradorRegistros::class)->gerar($this->novembro, [$fixa->id, $dom->id]);

    $p = prazosPorChave(cronograma()->prazos($this->novembro));
    expect($p)->toHaveKeys(['2026-11-30 folha:fixa', '2026-11-30 folha:prolabore', '2026-12-02 folha:domestica', '2026-12-03 folha:variavel'])
        ->and($p['2026-11-30 folha:fixa'])->nome_curto->toBe('Folha fixa')->previstas->toBe(1)
        ->and($p['2026-12-02 folha:domestica']->nome_curto)->toBe('Folha doméstica')
        ->and($p['2026-12-14 fgts']->previstas)->toBe(4);           // FGTS não é separado por tipo

    Livewire::actingAs($this->ana)->test(Cronograma::class, ['competencia' => $this->novembro])
        ->assertSee(['Folha fixa: 0/1', 'Pró-labore: 0/1', 'Folha doméstica: 0/1', 'Folha c/ variáveis: 1/2'])
        ->assertSeeHtml(e(route('rotinas', ['competencia' => $this->novembro->id, 'servico' => 'folha', 'tipoFolha' => 'domestica'])));
});
