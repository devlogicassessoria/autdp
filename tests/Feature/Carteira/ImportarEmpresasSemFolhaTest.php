<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use App\Services\Carteira\ImportadorEmpresasSemFolha;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| Dados fictícios. CNPJ/CPF de teste com dígito verificador válido (gerados), sem relação com clientes reais.
*/

function csvSemFolha(array $linhas, string $cabecalho = 'codigo;razao_social;documento'): string
{
    $arquivo = tempnam(sys_get_temp_dir(), 'semfolha').'.csv';
    file_put_contents($arquivo, "\xEF\xBB\xBF".$cabecalho."\n".implode("\n", $linhas)."\n");

    return $arquivo;
}

/** Roda o comando e devolve [código de saída, saída]. */
function rodarSemFolha(string $arquivo, array $opcoes = []): array
{
    $codigo = Artisan::call('dp:importar-empresas-sem-folha', ['arquivo' => $arquivo] + $opcoes);

    return [$codigo, Artisan::output()];
}

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-28 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente', 'email' => 'gerente@exemplo.test']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id, 'documento' => '11222333000181']);
    $this->nov = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-28');
    $this->dez = app(AbrirCompetencia::class)->executar('2026-12', $this->gerente, '2026-11-28');
});

it('cria empresas sem folha, sem analista, com registros "não aplicável" nas competências abertas a partir do início', function () {
    $arquivo = csvSemFolha([
        '500;beta   comercio ltda;11.444.777/0001-61',
        'd07;MARIA EXEMPLO;529.982.247-25',
        '501;GAMA SERVICOS;3344455000112', // zero à esquerda perdido pela planilha
    ]);

    [$codigo, $saida] = rodarSemFolha($arquivo, ['--por' => 'GERENTE@exemplo.test']);
    expect($codigo)->toBe(0, $saida);

    $beta = Empresa::query()->where('codigo', '500')->sole();
    expect($beta)
        ->razao_social->toBe('BETA COMERCIO LTDA')
        ->tipo_folha->toBe('sem_folha')
        ->analista_id->toBeNull()
        ->revisar->toBeNull()
        ->ativo->toBeTrue()
        ->codigo_dominio->toBeTrue()
        ->documento->toBe('11444777000161')
        ->and($beta->inicio_competencia->format('Y-m-d'))->toBe('2026-11-01');

    $domestica = Empresa::query()->where('codigo', 'D07')->sole();
    expect($domestica->codigo_dominio)->toBeFalse()->and($domestica->documento)->toBe('52998224725');
    expect(Empresa::query()->where('codigo', '501')->value('documento'))->toBe('03344455000112');

    foreach ([$beta, $domestica] as $empresa) {
        foreach ([$this->nov, $this->dez] as $competencia) {
            $registros = Registro::query()->where('empresa_id', $empresa->id)->where('competencia_id', $competencia->id)->get();
            expect($registros)->not->toBeEmpty()
                ->and($registros->every(fn ($r) => $r->status === 'nao_aplicavel' && $r->responsavel_id === null && $r->prazo === null))->toBeTrue();
        }
    }
    expect($saida)->not->toContain('11444777000161')->not->toContain('52998224725');
});

it('com --inicio só gera registros a partir daquela competência', function () {
    rodarSemFolha(csvSemFolha(['500;BETA LTDA;11444777000161']), ['--por' => 'gerente@exemplo.test', '--inicio' => '2026-12']);

    $beta = Empresa::query()->where('codigo', '500')->sole();
    expect($beta->inicio_competencia->format('Y-m-d'))->toBe('2026-12-01')
        ->and(Registro::query()->where('empresa_id', $beta->id)->where('competencia_id', $this->nov->id)->count())->toBe(0)
        ->and(Registro::query()->where('empresa_id', $beta->id)->where('competencia_id', $this->dez->id)->count())->toBeGreaterThan(0);
});

it('grava histórico de criação com o gerente do --por como autor, sem o CNPJ/CPF', function () {
    rodarSemFolha(csvSemFolha(['500;BETA LTDA;11444777000161']), ['--por' => 'gerente@exemplo.test']);

    $beta = Empresa::query()->where('codigo', '500')->sole();
    $h = Historico::query()->where('entidade', 'empresa')->where('entidade_id', $beta->id)->where('acao', 'criacao')->sole();
    expect($h->usuario_id)->toBe($this->gerente->id)
        ->and(json_encode($h->getAttributes()))->not->toContain('11444777000161')
        ->and(Historico::query()->where('entidade', 'competencia')->where('acao', 'inclusao_empresas')->where('usuario_id', $this->gerente->id)->count())->toBe(2);
});

it('pula código já cadastrado (ativa, inativa, diferença de maiúsculas) sem alterar o cadastro', function () {
    $inativa = Empresa::factory()->create(['codigo' => 'x-9', 'razao_social' => 'INATIVA LTDA', 'ativo' => false, 'tipo_folha' => 'fixa']);
    $antes = [$this->alfa->fresh()->getAttributes(), $inativa->fresh()->getAttributes()];

    [$codigo, $saida] = rodarSemFolha(csvSemFolha([
        '101;OUTRO NOME;98765432000198',
        'X-9;OUTRA;22233344000183',
        '500;BETA LTDA;55566677000183',
    ]), ['--por' => 'gerente@exemplo.test']);

    expect($codigo)->toBe(0)
        ->and([$this->alfa->fresh()->getAttributes(), $inativa->fresh()->getAttributes()])->toBe($antes)
        ->and(Empresa::query()->count())->toBe(3)
        ->and($saida)->toContain('101 já cadastrado — ALFA LTDA')
        ->and($saida)->toContain('x-9 já cadastrado — INATIVA LTDA (inativa)')
        ->and($saida)->not->toContain('OUTRO NOME')
        ->and($saida)->not->toContain('98765432000198');
});

it('CNPJ/CPF repetido não é motivo para pular: cadastra e só informa, sem mostrar o número', function () {
    [$codigo, $saida] = rodarSemFolha(csvSemFolha([
        '500;BETA LTDA;11.222.333/0001-81',   // mesmo da ALFA (produtor rural com vários códigos)
        '501;GAMA LTDA;11444777000161',
        '502;DELTA LTDA;11444777000161',      // repetido no arquivo
    ]), ['--por' => 'gerente@exemplo.test']);

    expect($codigo)->toBe(0, $saida)
        ->and(Empresa::query()->whereIn('codigo', ['500', '501', '502'])->count())->toBe(3)
        ->and(Empresa::query()->where('codigo', '500')->value('documento'))->toBe('11222333000181')
        ->and($this->alfa->fresh()->documento)->toBe('11222333000181')
        ->and($saida)->toMatch('/igual ao de outra empresa \(cadastradas mesmo assim\)\s*\|\s*2\s/')
        ->and($saida)->toContain('2 empresa(s) compartilham CNPJ/CPF com outra (cadastradas mesmo assim')
        ->and($saida)->toContain('Linha 2: código 500 — BETA LTDA: mesmo CNPJ/CPF da empresa 101')
        ->and($saida)->toContain('Linha 4: código 502 — DELTA LTDA: mesmo CNPJ/CPF da linha 3 do arquivo')
        ->and($saida)->not->toContain('11222333000181')
        ->and($saida)->not->toContain('11444777000161');
});

it('--simular não grava e mostra as contagens', function () {
    $antes = [Empresa::query()->count(), Registro::query()->count(), Historico::query()->count()];

    [$codigo, $saida] = rodarSemFolha(csvSemFolha([
        '500;BETA LTDA;11444777000161',
        '101;ALFA;98765432000198',
        '502;DELTA;11222333000181',           // mesmo CNPJ da ALFA: entra (só informação)
    ]), ['--por' => 'gerente@exemplo.test', '--simular' => true]);

    expect($codigo)->toBe(0)
        ->and([Empresa::query()->count(), Registro::query()->count(), Historico::query()->count()])->toBe($antes)
        ->and($saida)->toContain('Simulação: nada foi gravado')
        ->and($saida)->toMatch('/Empresas novas \(sem folha, sem analista\)\s*\|\s*2\s/')
        ->and($saida)->toMatch('/código já cadastrado\s*\|\s*1\s/')
        ->and($saida)->toMatch('/igual ao de outra empresa \(cadastradas mesmo assim\)\s*\|\s*1\s/')
        ->and($saida)->not->toContain('11222333000181')
        ->and($saida)->not->toContain('11444777000161');
});

it('recusa --por ausente, desconhecido, inativo ou que não é gerente', function (?string $por) {
    User::factory()->create(['email' => 'colab@exemplo.test']);
    User::factory()->gerente()->inativo()->create(['email' => 'antigo@exemplo.test']);

    [$codigo, $saida] = rodarSemFolha(csvSemFolha(['500;BETA LTDA;11444777000161']), $por === null ? [] : ['--por' => $por]);

    expect($codigo)->toBe(1)
        ->and($saida)->toMatch('/--por/')
        ->and(Empresa::query()->where('codigo', '500')->exists())->toBeFalse();
})->with([
    'ausente' => [null],
    'desconhecido' => ['ninguem@exemplo.test'],
    'colaborador' => ['colab@exemplo.test'],
    'gerente inativo' => ['antigo@exemplo.test'],
]);

it('erro em qualquer linha não grava nada e lista as linhas com o motivo, sem o documento', function () {
    $antes = [Empresa::query()->count(), Registro::query()->count(), Historico::query()->count()];

    [$codigo, $saida] = rodarSemFolha(csvSemFolha([
        '500;BETA LTDA;11444777000161',
        '501;GAMA LTDA;11444777000162',   // dígito verificador errado
        '502;;98765432000198',            // sem razão social
        'código inválido!;X;',
        '500;BETA DE NOVO;',              // código repetido no arquivo
    ]), ['--por' => 'gerente@exemplo.test']);

    expect($codigo)->toBe(1)
        ->and([Empresa::query()->count(), Registro::query()->count(), Historico::query()->count()])->toBe($antes)
        ->and($saida)->toContain('nada foi gravado')
        ->and($saida)->toContain('Linha 3 (código 501): CNPJ/CPF inválido')
        ->and($saida)->toContain('Linha 4 (código 502): razão social obrigatória')
        ->and($saida)->toContain('Linha 5 (código CÓDIGO INVÁLIDO!): código inválido')
        ->and($saida)->toContain('Linha 6 (código 500): código repetido no arquivo (já na linha 2)')
        ->and($saida)->not->toContain('11444777000162')
        ->and($saida)->not->toContain('98765432000198');
});

it('sem competência aberta exige --inicio', function () {
    Competencia::query()->update(['status' => 'fechada', 'fechada_em' => now(), 'fechada_por' => $this->gerente->id]);

    [$codigo, $saida] = rodarSemFolha(csvSemFolha(['500;BETA LTDA;11444777000161']), ['--por' => 'gerente@exemplo.test']);

    expect($codigo)->toBe(1)->and($saida)->toContain('informe --inicio')
        ->and(Empresa::query()->where('codigo', '500')->exists())->toBeFalse();
});

it('recusa cabeçalho fora do layout', function () {
    [$codigo, $saida] = rodarSemFolha(csvSemFolha(['500;BETA'], 'codigo;nome'), ['--por' => 'gerente@exemplo.test']);

    expect($codigo)->toBe(1)->and($saida)->toContain('Colunas obrigatórias ausentes: razao_social, documento');
});

/** Contagens que uma falha na gravação não pode mudar. */
function contagensSemFolha(): array
{
    return [Empresa::query()->count(), Registro::query()->count(), Historico::query()->count(), DB::table('registro_etapas')->count()];
}

it('falha depois de algumas empresas criadas desfaz tudo (registro aplicável gerado para sem folha)', function () {
    // Catálogo "errado": FGTS passa a valer para sem folha — a proteção final do comando precisa desfazer tudo.
    DB::statement("UPDATE servicos SET tipos_aplicaveis = array_append(tipos_aplicaveis, 'sem_folha') WHERE codigo = 'fgts'");
    $antes = contagensSemFolha();

    [$codigo, $saida] = rodarSemFolha(csvSemFolha([
        '500;BETA LTDA;11444777000161',
        '501;GAMA LTDA;98765432000198',
    ]), ['--por' => 'gerente@exemplo.test']);

    expect($codigo)->toBe(1)
        ->and($saida)->toContain('Registros aplicáveis gerados para empresa sem folha')
        ->and($saida)->toContain('Nada foi gravado')
        ->and(contagensSemFolha())->toBe($antes);
});

it('código cadastrado entre o plano e a gravação: erro com a linha e nada gravado', function () {
    $importador = app(ImportadorEmpresasSemFolha::class);
    $plano = $importador->planejar(csvSemFolha([
        '500;BETA LTDA;11444777000161',
        '501;GAMA LTDA;98765432000198',
        '502;DELTA LTDA;22233344000183',
    ]), null);
    Empresa::factory()->create(['codigo' => '502', 'razao_social' => 'CONCORRENTE LTDA']); // alguém cadastrou pela tela
    $antes = contagensSemFolha();

    expect(fn () => $importador->aplicar($plano, $this->gerente))
        ->toThrow(RuntimeException::class, 'Linha 4 (código 502): Já existe cliente com o código 502.')
        ->and(contagensSemFolha())->toBe($antes)
        ->and(Empresa::query()->whereIn('codigo', ['500', '501'])->exists())->toBeFalse();
});

it('competência 11 fechada e 12 aberta com --inicio=2026-11: nada na 11, "não aplicável" na 12', function () {
    $this->nov->update(['status' => 'fechada', 'fechada_em' => now(), 'fechada_por' => $this->gerente->id]);

    [$codigo, $saida] = rodarSemFolha(csvSemFolha(['500;BETA LTDA;11444777000161']), ['--por' => 'gerente@exemplo.test', '--inicio' => '2026-11']);

    $beta = Empresa::query()->where('codigo', '500')->sole();
    $dez = Registro::query()->where('empresa_id', $beta->id)->where('competencia_id', $this->dez->id)->get();
    expect($codigo)->toBe(0, $saida)
        ->and($beta->inicio_competencia->format('Y-m-d'))->toBe('2026-11-01')
        ->and(Registro::query()->where('empresa_id', $beta->id)->where('competencia_id', $this->nov->id)->count())->toBe(0)
        ->and($dez)->not->toBeEmpty()
        ->and($dez->every(fn ($r) => $r->status === 'nao_aplicavel'))->toBeTrue()
        ->and($saida)->toContain('ganham registros "não aplicável": 12/2026.');
});

it('razão social com tags do console sai escapada no relatório', function () {
    Empresa::factory()->create(['codigo' => '700', 'razao_social' => '<error>FALSA</error> LTDA']);

    [, $saida] = rodarSemFolha(csvSemFolha(['700;X;']), ['--por' => 'gerente@exemplo.test', '--simular' => true]);

    expect($saida)->toContain('700 já cadastrado — <error>FALSA</error> LTDA');
});
