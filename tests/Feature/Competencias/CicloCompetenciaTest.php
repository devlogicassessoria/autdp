<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\CompetenciaException;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Competencias\PreviaAbertura;
use App\Domain\Competencias\ReabrirCompetencia;
use App\Domain\Competencias\RecalcularPrazos;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use App\Services\Carteira\ImportadorCarteira;
use App\Services\Exportacao\ExportadorCompetencia;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');

    $this->gerente = User::factory()->gerente()->create();
    $this->analista = User::factory()->create(['nome' => 'KELEN']);

    // Carteira de teste: 6 elegíveis em 11/2026 + 3 fora.
    $this->variavel = Empresa::factory()->create(['analista_id' => $this->analista->id]);
    $this->fixa = Empresa::factory()->tipo('fixa')->create(['analista_id' => $this->analista->id]);
    $this->domestica = Empresa::factory()->tipo('domestica')->create();
    $this->prolabore = Empresa::factory()->tipo('prolabore')->create();
    $this->semFolha = Empresa::factory()->tipo('sem_folha')->create();
    $this->comExcecao = Empresa::factory()->create();
    DB::table('empresa_servico_excecoes')->insert(['empresa_id' => $this->comExcecao->id, 'servico_codigo' => 'dctf', 'motivo' => 'DCTFWeb pela contabilidade']);

    Empresa::factory()->create(['ativo' => false]);
    $this->entraEmDezembro = Empresa::factory()->create(['inicio_competencia' => '2026-12-01']);
    Empresa::factory()->create(['inicio_competencia' => '2026-09-01', 'saida_competencia' => '2026-10-01']);
});

function abrir(string $ref, string $hoje = '2026-11-23'): Competencia
{
    return app(AbrirCompetencia::class)->executar($ref, test()->gerente, $hoje);
}

function registro(Competencia $c, Empresa $e, string $servico): Registro
{
    return Registro::where(['competencia_id' => $c->id, 'empresa_id' => $e->id, 'servico_codigo' => $servico])->sole();
}

it('abre 11/2026: elegíveis × serviços da competência, aplicáveis e não aplicáveis', function () {
    $c = abrir('2026-11');

    // 6 elegíveis × 6 serviços de novembro (folha, fgts, inss, dctf, d13a, f13a)
    expect($c->registros()->count())->toBe(36)
        ->and($c->registros()->where('status', 'nao_aplicavel')->count())->toBe(11) // dom: dctf; pró-labore: fgts, d13a, f13a; sem folha: 6; exceção: dctf
        ->and($c->registros()->where('status', 'pendente')->count())->toBe(25)
        ->and($c->registros()->distinct()->pluck('servico_codigo')->sort()->values()->all())->toBe(['d13a', 'dctf', 'f13a', 'fgts', 'folha', 'inss']);

    expect(Registro::where('competencia_id', $c->id)->whereIn('empresa_id', [$this->entraEmDezembro->id])->exists())->toBeFalse();
});

it('grava prazo base, prazo efetivo e responsável = analista', function () {
    $c = abrir('2026-11');

    $folha = registro($c, $this->variavel, 'folha');
    expect($folha->prazo->format('Y-m-d'))->toBe('2026-12-03')
        ->and($folha->responsavel_id)->toBe($this->analista->id);

    $dctf = registro($c, $this->fixa, 'dctf');
    expect($dctf->prazo_base->format('Y-m-d'))->toBe('2026-12-20')
        ->and($dctf->prazo->format('Y-m-d'))->toBe('2026-12-21');

    expect(registro($c, $this->domestica, 'folha')->prazo->format('Y-m-d'))->toBe('2026-12-02');
});

it('empresa com exceção de DCTFWeb fica não aplicável, sem prazo e sem etapas', function () {
    $c = abrir('2026-11');

    $r = registro($c, $this->comExcecao, 'dctf');
    expect($r->status)->toBe('nao_aplicavel')
        ->and($r->prazo)->toBeNull()
        ->and(DB::table('registro_etapas')->where('registro_id', $r->id)->count())->toBe(0);
});

it('cria as etapas do tipo de folha (específicas da doméstica substituem as gerais)', function () {
    $c = abrir('2026-11');
    $etapas = fn (Empresa $e, string $s) => DB::table('registro_etapas as re')
        ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', registro($c, $e, $s)->id)->orderBy('se.ordem')->pluck('se.descricao')->all();

    expect($etapas($this->variavel, 'folha'))->toHaveCount(8)->toContain('Lançado/importado na Domínio')
        ->and($etapas($this->domestica, 'folha'))->toHaveCount(8)->toContain('Folha lançada no eSocial Doméstico')->not->toContain('Lançado/importado na Domínio')
        ->and($etapas($this->domestica, 'fgts'))->toBe(['DAE emitido (eSocial Doméstico)', 'Salvo na pasta', 'Enviado ao cliente'])
        ->and($etapas($this->variavel, 'dctf'))->toBe(['Valores conferidos', 'Transmitida']);

    // variável 21 + fixa 21 + exceção 19 + doméstica 19 + pró-labore 13 + sem folha 0
    expect(DB::table('registro_etapas')->count())->toBe(93);
});

it('13º só nas competências 11 e 12', function () {
    abrir('2026-11');
    $dez = abrir('2026-12', '2026-12-01');
    $jan = abrir('2027-01', '2027-01-04');

    // dezembro: 7 elegíveis (entra a empresa de 12/2026) × 7 serviços (4 mensais + d13b, i13b, f13b)
    expect($dez->registros()->count())->toBe(49)
        ->and($dez->registros()->whereIn('servico_codigo', ['d13a', 'f13a'])->exists())->toBeFalse()
        ->and($jan->registros()->count())->toBe(28)
        ->and($jan->registros()->distinct()->pluck('servico_codigo')->sort()->values()->all())->toBe(['dctf', 'fgts', 'folha', 'inss']);
});

it('registra a abertura no histórico com os totais', function () {
    $c = abrir('2026-11');

    $h = Historico::where(['entidade' => 'competencia', 'entidade_id' => $c->id, 'acao' => 'abertura'])->sole();
    expect($h->usuario_id)->toBe($this->gerente->id)
        ->and($h->valor_novo)->toMatchArray(['empresas' => 6, 'registros' => 36, 'aplicaveis' => 25, 'nao_aplicaveis' => 11, 'etapas' => 93]);
});

it('abrir a mesma competência duas vezes dá erro', function () {
    abrir('2026-11');
    abrir('2026-11');
})->throws(CompetenciaException::class, 'já existe');

it('a primeira competência é a do mês atual e as seguintes não pulam meses', function () {
    expect(fn () => abrir('2026-12'))->toThrow(CompetenciaException::class, 'próxima competência a abrir é 11/2026');
    abrir('2026-11');
    expect(fn () => abrir('2027-01'))->toThrow(CompetenciaException::class, 'próxima competência a abrir é 12/2026');
});

it('fechar com atividades não concluídas exige confirmação', function () {
    $c = abrir('2026-11');

    expect(fn () => app(FecharCompetencia::class)->executar($c, $this->gerente))
        ->toThrow(CompetenciaException::class, 'Há 25 atividade(s) não concluída(s)');
    expect($c->fresh()->status)->toBe('aberta');
});

it('fecha, grava quem fechou e salva o Excel de segurança', function () {
    $c = abrir('2026-11');

    $arquivo = app(FecharCompetencia::class)->executar($c, $this->gerente, confirmarNaoConcluidas: true);

    $c->refresh();
    expect($c->status)->toBe('fechada')
        ->and($c->fechada_por)->toBe($this->gerente->id)
        ->and($c->fechada_em)->not->toBeNull();

    Storage::disk('local')->assertExists($arquivo);
    $abas = lerPlanilha(Storage::disk('local')->path($arquivo));
    $linhas = $abas[ExportadorCompetencia::ABA_TODAS];
    expect($linhas)->toHaveCount(37)
        ->and($linhas[0][0])->toBe('Código')
        ->and(implode(' ', array_merge(...array_merge(...array_values($abas)))))->not->toContain('documento');

    $h = Historico::where(['entidade' => 'competencia', 'entidade_id' => $c->id, 'acao' => 'fechamento'])->sole();
    expect($h->valor_novo)->toMatchArray(['nao_concluidas' => 25, 'copia_excel' => $arquivo]);
});

it('competência fechada: Policy nega e o banco recusa escrita', function () {
    $c = abrir('2026-11');
    $r = registro($c, $this->variavel, 'folha');
    app(FecharCompetencia::class)->executar($c, $this->gerente, true);

    // Cada tentativa num savepoint: o erro do trigger não pode abortar a transação do teste.
    expect(Gate::forUser($this->gerente)->allows('update', $r->fresh()))->toBeFalse()
        ->and(Gate::forUser($this->analista)->allows('update', $r->fresh()))->toBeFalse();

    expect(fn () => DB::transaction(fn () => DB::table('registros')->where('id', $r->id)->update(['status' => 'em_andamento'])))
        ->toThrow(QueryException::class, 'Competência fechada');
    expect(fn () => DB::transaction(fn () => DB::table('registro_etapas')->where('registro_id', $r->id)->update(['concluida' => true])))
        ->toThrow(QueryException::class, 'Competência fechada');
    expect(fn () => DB::transaction(fn () => DB::table('registros')->where('id', $r->id)->delete()))
        ->toThrow(QueryException::class, 'Competência fechada');
    expect(fn () => DB::transaction(fn () => DB::table('registros')->insert(['competencia_id' => $c->id, 'empresa_id' => $this->entraEmDezembro->id, 'servico_codigo' => 'folha', 'tipo_folha' => 'variavel'])))
        ->toThrow(QueryException::class, 'Competência fechada');
});

it('competência aberta: colaborador edita, visualizador não', function () {
    $c = abrir('2026-11');
    $r = registro($c, $this->variavel, 'folha');

    expect(Gate::forUser($this->analista)->allows('update', $r))->toBeTrue()
        ->and(Gate::forUser(User::factory()->visualizador()->create())->allows('update', $r))->toBeFalse()
        ->and(Gate::forUser(User::factory()->inativo()->create())->allows('update', $r))->toBeFalse();
});

it('reabrir exige justificativa, registra no histórico e libera a escrita', function () {
    $c = abrir('2026-11');
    app(FecharCompetencia::class)->executar($c, $this->gerente, true);

    expect(fn () => app(ReabrirCompetencia::class)->executar($c, $this->gerente, ' curta '))
        ->toThrow(CompetenciaException::class, 'justificativa');

    app(ReabrirCompetencia::class)->executar($c, $this->gerente, 'Cliente reenviou o FGTS com valor corrigido');

    $c->refresh();
    expect($c->status)->toBe('aberta')->and($c->fechada_em)->toBeNull();

    $h = Historico::where(['entidade' => 'competencia', 'entidade_id' => $c->id, 'acao' => 'reabertura'])->sole();
    expect($h->valor_novo['justificativa'])->toBe('Cliente reenviou o FGTS com valor corrigido')
        ->and($h->valor_anterior['fechada_por'])->toBe($this->gerente->id);

    DB::table('registros')->where('id', registro($c, $this->variavel, 'folha')->id)->update(['status' => 'em_andamento']);
    expect(registro($c, $this->variavel, 'folha')->status)->toBe('em_andamento');
});

it('só gerente abre, fecha e reabre', function () {
    $c = abrir('2026-11');

    foreach ([$this->analista, User::factory()->visualizador()->create(), User::factory()->gerente()->inativo()->create()] as $u) {
        expect(Gate::forUser($u)->allows('abrir', Competencia::class))->toBeFalse()
            ->and(Gate::forUser($u)->allows('fechar', $c))->toBeFalse();
    }
    expect(Gate::forUser($this->gerente)->allows('fechar', $c))->toBeTrue()
        ->and(Gate::forUser($this->gerente)->allows('reabrir', $c))->toBeFalse();
});

it('recalcula prazos só das competências abertas e de registros não finalizados', function () {
    $nov = abrir('2026-11');
    $dez = abrir('2026-12', '2026-12-01');
    app(FecharCompetencia::class)->executar($nov, $this->gerente, true);

    // d13b de 12/2026 vence em 14/12; uma empresa já concluiu.
    DB::table('registros')->where('id', registro($dez, $this->fixa, 'd13b')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-12-10']);

    DB::table('feriados')->insert(['data' => '2026-12-14', 'descricao' => 'Feriado de teste', 'abrangencia' => 'municipal']);
    $resultado = app(RecalcularPrazos::class)->executar($this->gerente->id);

    expect(registro($dez, $this->variavel, 'd13b')->prazo->format('Y-m-d'))->toBe('2026-12-15')
        ->and(registro($dez, $this->variavel, 'd13b')->prazo_base->format('Y-m-d'))->toBe('2026-12-14')
        ->and(registro($dez, $this->fixa, 'd13b')->prazo->format('Y-m-d'))->toBe('2026-12-14')     // concluída: não muda
        ->and(registro($nov, $this->variavel, 'fgts')->prazo->format('Y-m-d'))->toBe('2026-12-14') // fechada: não muda
        ->and($resultado)->toHaveKey('12/2026')->not->toHaveKey('11/2026');

    // d13b de variável, domestica e comExcecao + entraEmDezembro = 4 (fixa concluída)
    expect($resultado['12/2026'])->toBe(4);
    expect(Historico::where(['entidade' => 'competencia', 'entidade_id' => $dez->id, 'acao' => 'recalculo_prazos'])->exists())->toBeTrue();
});

it('comando dp:recalcular-prazos', function () {
    abrir('2026-11');

    $this->artisan('dp:recalcular-prazos')->expectsOutputToContain('Competência 11/2026: 0 registro(s)')->assertSuccessful();
});

it('abre a competência do mês seguinte só a partir da última semana do mês', function () {
    abrir('2026-11');

    expect(fn () => abrir('2026-12', '2026-11-23'))->toThrow(CompetenciaException::class, 'só pode ser aberta a partir de 24/11/2026');
    expect(abrir('2026-12', '2026-11-24')->status)->toBe('aberta')        // últimos 7 dias de novembro
        ->and(fn () => abrir('2027-01', '2026-12-24'))->toThrow(CompetenciaException::class, 'a partir de 25/12/2026');
    expect(abrir('2027-01', '2026-12-25')->status)->toBe('aberta');
});

it('janela de abertura: últimos 7 dias do mês liberam o mês seguinte', function (string $hoje, string $ate) {
    expect(PreviaAbertura::podeAbrirAte($hoje)->format('Y-m'))->toBe($ate);
})->with([
    ['2026-11-01', '2026-11'], ['2026-11-23', '2026-11'], ['2026-11-24', '2026-12'], ['2026-11-30', '2026-12'],
    ['2027-02-21', '2027-02'], ['2027-02-22', '2027-03'], ['2026-12-31', '2027-01'],
]);

it('a competência 12 traz a 2ª parcela do 13º e suas guias', function () {
    abrir('2026-11');
    $dez = abrir('2026-12', '2026-11-24');

    $servicos = Registro::query()->where('competencia_id', $dez->id)->distinct()->pluck('servico_codigo')->sort()->values()->all();
    expect($servicos)->toContain('d13b', 'i13b', 'f13b')->not->toContain('d13a', 'f13a');
});

it('bloqueia a abertura enquanto houver empresa elegível sem tipo de folha', function () {
    $semTipo = Empresa::factory()->tipo('sem_folha')->create([
        'razao_social' => 'SEM TIPO LTDA', 'revisar' => ImportadorCarteira::MOTIVO_TIPO_VAZIO,
    ]);

    expect(fn () => abrir('2026-11'))->toThrow(CompetenciaException::class, 'SEM TIPO LTDA');
    expect(Competencia::count())->toBe(0);

    $semTipo->update(['tipo_folha' => 'fixa', 'revisar' => null]);
    expect(abrir('2026-11')->registros()->count())->toBe(42);
});

it('recálculo usa o tipo de folha congelado na abertura', function () {
    $c = abrir('2026-11');
    expect(registro($c, $this->variavel, 'folha')->tipo_folha)->toBe('variavel');

    // Cadastro muda com a competência aberta; feriado novo em 01/12.
    $this->variavel->update(['tipo_folha' => 'domestica']);
    DB::table('feriados')->insert(['data' => '2026-12-01', 'descricao' => 'Feriado de teste', 'abrangencia' => 'municipal']);
    app(RecalcularPrazos::class)->executar();

    // Variável: 3º dia útil com 01/12 feriado = 04/12 (doméstica daria 03/12).
    expect(registro($c, $this->variavel, 'folha')->prazo->format('Y-m-d'))->toBe('2026-12-04');
});

it('competência fechada sempre tem quem e quando fechou', function () {
    $c = abrir('2026-11');

    DB::table('competencias')->where('id', $c->id)->update(['status' => 'fechada']);
})->throws(QueryException::class, 'competencias_fechamento_check');

it('domínio recusa usuário que não é gerente, mesmo fora da tela', function () {
    app(AbrirCompetencia::class)->executar('2026-11', $this->analista, '2026-11-23');
})->throws(AuthorizationException::class);
