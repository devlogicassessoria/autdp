<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Equipe\ConfigurarVisibilidade;
use App\Domain\Rotinas\AlteracaoEmMassa;
use App\Domain\Rotinas\AplicarEmMassa;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\ResultadoEmMassa;
use App\Domain\Rotinas\Visibilidade;
use App\Livewire\Equipe;
use App\Livewire\Rotinas;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Visibilidade por usuário × serviço (decisão de 07/12/2026, docs/regras-negocio.md §3): a gerência escolhe, por serviço,
| todas / carteira / nenhuma, independente do cargo. Sem configuração: padrão do cargo. Gerente vê sempre tudo.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    Visibilidade::esquecer();
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->vera = User::factory()->visualizador()->create(['nome' => 'Vera']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA', 'analista_id' => $this->ana->id]);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA', 'analista_id' => $this->bruno->id]);
    app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function vsAtividade(Empresa $empresa, string $servico): Registro
{
    return Registro::query()->where('empresa_id', $empresa->id)->where('servico_codigo', $servico)->sole();
}

function vsTela(User $u)
{
    Visibilidade::esquecer();

    return Livewire::actingAs($u)->test(Rotinas::class, ['competencia' => Competencia::sole()]);
}

/** @param  list<Registro>  $atividades */
function vsMassa(User $u, array $atividades, string $servico): ResultadoEmMassa
{
    Visibilidade::esquecer();
    $versoes = [];
    foreach ($atividades as $a) {
        $versoes[$a->id] = AtualizarRegistro::versao($a->id);
    }

    return app(AplicarEmMassa::class)->executar($u, new AlteracaoEmMassa(
        competenciaId: Competencia::sole()->id, servico: $servico, versoes: $versoes, status: 'em_andamento'), '2026-11-30');
}

function vsConfigurar(User $u, array $escolhas, User $autor): int
{
    return app(ConfigurarVisibilidade::class)->salvar($u, $escolhas, $autor);
}

it('sem configuração vale o padrão do cargo', function () {
    expect(Visibilidade::escopos($this->ana))->each->toBe('carteira')
        ->and(Visibilidade::escopos($this->vera))->each->toBe('todas')
        ->and(Visibilidade::escopos($this->gerente))->each->toBe('todas');
});

it('colaborador com "todas" na folha vê a folha de outras empresas, mas os outros serviços só da carteira', function () {
    vsConfigurar($this->ana, ['folha' => 'todas'], $this->gerente);

    vsTela($this->ana)->assertSee('BETA SERVICOS LTDA')
        ->assertViewHas('celulas', fn ($c) => $c->where('empresa_id', $this->beta->id)->pluck('servico_codigo')->all() === ['folha'])
        ->call('abrir', vsAtividade($this->beta, 'folha')->id)->assertSet('registroId', vsAtividade($this->beta, 'folha')->id);

    vsTela($this->ana)->call('abrir', vsAtividade($this->beta, 'fgts')->id)->assertForbidden();
});

it('"não vê" tira a coluna do serviço e bloqueia a atividade, mesmo na própria carteira', function () {
    vsConfigurar($this->ana, ['fgts' => 'nenhuma'], $this->gerente);

    vsTela($this->ana)->assertViewHas('servicos', fn ($s) => ! $s->pluck('codigo')->contains('fgts'))
        ->call('abrir', vsAtividade($this->alfa, 'fgts')->id)->assertForbidden();
});

it('visualizador pode ser restringido à carteira e continua sem poder alterar', function () {
    $folhaBeta = vsAtividade($this->beta, 'folha');
    DB::table('registros')->where('id', vsAtividade($this->alfa, 'folha')->id)->update(['responsavel_id' => $this->vera->id]);
    vsConfigurar($this->vera, ['folha' => 'carteira'], $this->gerente);

    vsTela($this->vera)->call('abrir', $folhaBeta->id)->assertForbidden();
    vsTela($this->vera)->call('abrir', vsAtividade($this->alfa, 'folha')->id)
        ->set('status', 'em_andamento')->call('salvar')->assertForbidden();
});

it('"padrão" apaga a configuração e o histórico guarda antes e depois', function () {
    vsConfigurar($this->ana, ['folha' => 'todas', 'fgts' => 'carteira'], $this->gerente);
    expect(DB::table('usuario_visibilidade')->where('usuario_id', $this->ana->id)->count())->toBe(2);

    expect(vsConfigurar($this->ana, ['folha' => 'padrao', 'fgts' => 'carteira'], $this->gerente))->toBe(1);
    expect(DB::table('usuario_visibilidade')->where('usuario_id', $this->ana->id)->pluck('escopo', 'servico_codigo')->all())
        ->toBe(['fgts' => 'carteira']);

    $h = Historico::query()->where('entidade', 'usuario')->where('entidade_id', $this->ana->id)->where('acao', 'visibilidade')
        ->orderByDesc('id')->first();
    expect($h->valor_anterior)->toBe(['folha' => 'todas'])->and($h->valor_novo)->toBe(['folha' => 'padrao'])
        ->and($h->usuario_id)->toBe($this->gerente->id);
});

it('só a gerência configura; gerente não pode ser restringido; opção inválida é recusada', function () {
    expect(fn () => vsConfigurar($this->bruno, ['folha' => 'todas'], $this->ana))->toThrow(DomainException::class, 'Só a gerência');
    expect(fn () => vsConfigurar($this->gerente, ['folha' => 'nenhuma'], $this->gerente))->toThrow(DomainException::class, 'gerente vê sempre');
    expect(fn () => vsConfigurar($this->ana, ['folha' => 'tudo'], $this->gerente))->toThrow(DomainException::class);
    expect(fn () => vsConfigurar($this->ana, ['xxx' => 'todas'], $this->gerente))->toThrow(DomainException::class);
});

it('tela Equipe: só gerente acessa; agrupa os serviços e salva', function () {
    Livewire::actingAs($this->ana)->test(Equipe::class)->assertForbidden();
    $this->actingAs($this->gerente)->get('/equipe')->assertOk()->assertSee('Guias')->assertSee('13º salário');

    Livewire::actingAs($this->gerente)->test(Equipe::class)
        ->call('abrir', $this->ana->id)
        ->assertSee('Entrega do FGTS salário')
        ->call('aplicarAoGrupo', 'Guias', 'todas')
        ->assertSet('escolhas.fgts', 'todas')->assertSet('escolhas.dctf', 'todas')->assertSet('escolhas.folha', 'padrao')
        ->call('salvar')->assertSet('mensagem', 'Visibilidade salva.');

    expect(DB::table('usuario_visibilidade')->where('usuario_id', $this->ana->id)->orderBy('servico_codigo')->pluck('servico_codigo')->all())
        ->toBe(['dctf', 'fgts', 'inss']);
});

it('massa: "todas" deixa o colaborador alterar a atividade de outro analista; "não vê" recusa ids forjados', function () {
    vsConfigurar($this->ana, ['folha' => 'todas', 'fgts' => 'nenhuma'], $this->gerente);

    $res = vsMassa($this->ana, [vsAtividade($this->beta, 'folha')], 'folha');
    expect($res->aplicadas)->toHaveCount(1)->and(vsAtividade($this->beta, 'folha')->status)->toBe('em_andamento');

    $res = vsMassa($this->ana, [vsAtividade($this->alfa, 'fgts'), vsAtividade($this->beta, 'fgts')], 'fgts');
    expect($res->aplicadas)->toBe([])->and($res->recusadas)->toHaveCount(2)
        ->and(vsAtividade($this->alfa, 'fgts')->status)->toBe('pendente');
});

it('massa: visualizador com "todas" continua sem poder alterar', function () {
    vsConfigurar($this->vera, ['folha' => 'todas'], $this->gerente);

    expect(fn () => vsMassa($this->vera, [vsAtividade($this->alfa, 'folha')], 'folha'))->toThrow(AuthorizationException::class);
});

it('quadro: atrasada mostra o status gravado e o selo; "Não aplicável" e "Fora da carteira" nas células sem atividade visível', function () {
    $folha = vsAtividade($this->alfa, 'folha');
    DB::table('registros')->where('id', $folha->id)->update(['status' => 'em_andamento', 'prazo' => '2026-11-10']);
    DB::table('registros')->where('id', vsAtividade($this->alfa, 'inss')->id)->update(['status' => 'nao_aplicavel']);
    vsConfigurar($this->ana, ['folha' => 'todas'], $this->gerente);

    $t = vsTela($this->ana)
        ->assertViewHas('celulas', fn ($c) => $c["{$this->alfa->id}|folha"]->atrasada === true && $c["{$this->alfa->id}|folha"]->exibida === 'em_andamento')
        ->assertSeeHtml('class="alerta-atraso"')->assertSee('Andamento')->assertDontSee('>Em atraso<', false)
        ->assertSee('Não aplicável')
        ->assertSee('Fora da carteira')   // FGTS etc. da BETA existem, mas a Ana só vê a folha de lá
        ->assertViewHas('ocultas', fn ($o) => isset($o["{$this->beta->id}|fgts"]) && ! isset($o["{$this->alfa->id}|fgts"]));

    $t->call('abrir', $folha->id)
        ->assertViewHas('painel', fn ($p) => $p['atrasada'] === true && $p['exibida'] === 'em_andamento')
        ->assertSeeHtml('<span class="selo s-em_andamento">Em andamento</span>');
});
