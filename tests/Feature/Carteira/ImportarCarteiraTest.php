<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;

/*
| Dados fictícios. CNPJ/CPF de teste com dígito verificador válido (gerados), sem relação com clientes reais.
*/
const CABECALHO = 'codigo;codigo_dominio;razao_social;documento;grupo;qtd_funcionarios;tipo_folha;analista;terceirizado;canal_recebimento;canal_envio;observacao_fixa;inicio_competencia';

/** Layout anterior a 24/11/2026, com a coluna do responsável por rescisões (extinta). */
const CABECALHO_ANTIGO = 'codigo;codigo_dominio;razao_social;documento;grupo;qtd_funcionarios;tipo_folha;analista;resp_rescisao;terceirizado;canal_recebimento;canal_envio;observacao_fixa;inicio_competencia';

function csvCarteira(array $linhas, string $cabecalho = CABECALHO): string
{
    $arquivo = tempnam(sys_get_temp_dir(), 'carteira').'.csv';
    file_put_contents($arquivo, "\xEF\xBB\xBF".$cabecalho."\n".implode("\n", $linhas)."\n");

    return $arquivo;
}

function linhaBase(array $troca = []): string
{
    $campos = array_merge([
        'codigo' => '100', 'codigo_dominio' => 'S', 'razao_social' => 'ALFA COMERCIO LTDA', 'documento' => '11222333000181',
        'grupo' => 'alfa', 'qtd_funcionarios' => '12', 'tipo_folha' => 'variavel', 'analista' => 'kelen',
        'terceirizado' => 'NÃO', 'canal_recebimento' => 'PORTAL DO ONVIO', 'canal_envio' => 'PORTAL DO ONVIO/ACESSSÓRIAS',
        'observacao_fixa' => '', 'inicio_competencia' => '2026-11-01',
    ], $troca);

    return implode(';', $campos);
}

/** Linha no layout antigo: a coluna resp_rescisao entra logo depois de analista. */
function linhaAntiga(array $troca = [], string $respRescisao = 'JOÃO'): string
{
    $campos = explode(';', linhaBase($troca));
    array_splice($campos, 8, 0, [$respRescisao]);

    return implode(';', $campos);
}

it('importa empresas, normaliza campos e cria analistas inativos', function () {
    $arquivo = csvCarteira([
        linhaBase(),
        linhaBase(['codigo' => 'd01', 'codigo_dominio' => 'N', 'razao_social' => 'MARIA EXEMPLO', 'documento' => '529.982.247-25', 'tipo_folha' => 'domestica', 'grupo' => '', 'qtd_funcionarios' => '']),
        linhaBase(['codigo' => '200', 'razao_social' => 'BETA SERVICOS', 'documento' => '1222333000181', 'tipo_folha' => 'sem_folha', 'analista' => 'NÃO APLICÁVEL']),
    ]);

    $this->artisan('dp:importar-carteira', ['arquivo' => $arquivo])->assertSuccessful();

    expect(Empresa::count())->toBe(3);

    $alfa = Empresa::where('codigo', '100')->sole();
    expect($alfa->analista->nome)->toBe('KELEN')
        ->and($alfa->grupo)->toBe('ALFA')
        ->and($alfa->qtd_funcionarios)->toBe(12)
        ->and($alfa->canal_envio)->toBe('PORTAL DO ONVIO/ACESSÓRIAS')
        ->and($alfa->codigo_dominio)->toBeTrue()
        ->and($alfa->revisar)->toBeNull()
        ->and($alfa->inicio_competencia->format('Y-m-d'))->toBe('2026-11-01');

    $domestica = Empresa::where('codigo', 'D01')->sole();
    expect($domestica->documento)->toBe('52998224725')
        ->and($domestica->codigo_dominio)->toBeFalse()
        ->and($domestica->qtd_funcionarios)->toBeNull();

    $beta = Empresa::where('codigo', '200')->sole();
    expect($beta->documento)->toBe('01222333000181')
        ->and($beta->analista_id)->toBeNull();

    $analistas = User::orderBy('nome')->get();
    expect($analistas->pluck('nome')->all())->toBe(['KELEN'])
        ->and($analistas->every(fn ($u) => ! $u->ativo && $u->papel === 'colaborador' && $u->analista))->toBeTrue();

    expect(Historico::where('entidade', 'empresa')->where('acao', 'importacao')->count())->toBe(3);
});

it('--simular não grava nada', function () {
    $arquivo = csvCarteira([linhaBase()]);

    $this->artisan('dp:importar-carteira', ['arquivo' => $arquivo, '--simular' => true])
        ->expectsOutputToContain('Simulação: nada foi gravado.')
        ->assertSuccessful();

    expect(Empresa::count())->toBe(0)
        ->and(User::count())->toBe(0)
        ->and(Historico::count())->toBe(0);
});

it('atualiza por código, registra o diff no histórico e é idempotente', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();

    $novo = csvCarteira([linhaBase(['qtd_funcionarios' => '15', 'analista' => 'GISELE'])]);
    $this->artisan('dp:importar-carteira', ['arquivo' => $novo, '--simular' => true])
        ->expectsOutputToContain('qtd_funcionarios: 12 → 15')
        ->expectsOutputToContain('analista_id: KELEN → GISELE')
        ->assertSuccessful();
    $this->artisan('dp:importar-carteira', ['arquivo' => $novo])->assertSuccessful();

    $empresa = Empresa::where('codigo', '100')->sole();
    expect($empresa->qtd_funcionarios)->toBe(15)
        ->and($empresa->analista->nome)->toBe('GISELE');

    $ultimo = Historico::where('entidade_id', $empresa->id)->latest('id')->first();
    expect($ultimo->valor_anterior)->toEqual(['qtd_funcionarios' => 12, 'analista_id' => 'KELEN'])
        ->and($ultimo->valor_novo)->toEqual(['qtd_funcionarios' => 15, 'analista_id' => 'GISELE']);

    $antes = Historico::count();
    $this->artisan('dp:importar-carteira', ['arquivo' => $novo])->assertSuccessful();
    expect(Historico::count())->toBe($antes);
});

it('nunca apaga empresa ausente do arquivo; só reporta', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(), linhaBase(['codigo' => '300', 'razao_social' => 'GAMA LTDA'])])])->assertSuccessful();

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])
        ->expectsOutputToContain('300 — GAMA LTDA')
        ->assertSuccessful();

    expect(Empresa::where('codigo', '300')->sole()->ativo)->toBeTrue();
});

it('não altera inicio_competencia de empresa já cadastrada', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['inicio_competencia' => '2026-12-01'])])])
        ->expectsOutputToContain('mantido o cadastro')
        ->assertSuccessful();

    expect(Empresa::where('codigo', '100')->sole()->inicio_competencia->format('Y-m-d'))->toBe('2026-11-01');
});

it('marca revisão quando falta analista em empresa com folha ou o tipo de folha está vazio', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([
        linhaBase(['analista' => '']),
        linhaBase(['codigo' => '400', 'tipo_folha' => '']),
        linhaBase(['codigo' => '500', 'tipo_folha' => 'sem_folha', 'analista' => '']),
    ])])->assertSuccessful();

    expect(Empresa::where('codigo', '100')->sole()->revisar)->toBe('Empresa com folha sem analista');

    $semTipo = Empresa::where('codigo', '400')->sole();
    expect($semTipo->tipo_folha)->toBe('sem_folha')
        ->and($semTipo->revisar)->toBe('Tipo de folha vazio na importação');

    expect(Empresa::where('codigo', '500')->sole()->revisar)->toBeNull();
});

it('não apaga marcação de revisão feita pela gerência', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();
    Empresa::where('codigo', '100')->update(['revisar' => 'Conferir CNPJ']);

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();

    expect(Empresa::where('codigo', '100')->sole()->revisar)->toBe('Conferir CNPJ');
});

it('aceita a classificação da planilha mensal do DP', function (string $classificacao, string $tipo) {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => $classificacao])])])->assertSuccessful();

    expect(Empresa::where('codigo', '100')->sole()->tipo_folha)->toBe($tipo);
})->with([
    ['FOLHA VARIÁVEL', 'variavel'],
    ['PRODUTOR RURAL', 'variavel'],
    ['FIXAS', 'fixa'],
    ['DOMESTICA', 'domestica'],
    ['PRÓ -LABORE', 'prolabore'],
    ['SEM MOVIMENTO', 'sem_folha'],
    ['FOLHA COM OUTRA CONTABILIDADE', 'sem_folha'],
]);

it('ignora colunas e observações com credenciais', function () {
    $arquivo = csvCarteira(
        [linhaBase(['observacao_fixa' => 'senha gov.br 123']).';usuario-x;segredo'],
        CABECALHO.';login_portal;senha_portal'
    );

    $this->artisan('dp:importar-carteira', ['arquivo' => $arquivo])
        ->expectsOutputToContain('"login_portal" parece conter credenciais e foi IGNORADA')
        ->expectsOutputToContain('"senha_portal" parece conter credenciais e foi IGNORADA')
        ->expectsOutputToContain('observacao_fixa parece conter credenciais e NÃO foi importado')
        ->assertSuccessful();

    $empresa = Empresa::where('codigo', '100')->sole();
    expect($empresa->observacao_fixa)->toBeNull()
        ->and(json_encode(Historico::all()->toArray()))->not->toContain('segredo')->not->toContain('usuario-x');
});

it('avisa documento inválido, doméstica com código Domínio e falta de documento', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([
        linhaBase(['documento' => '11222333000199']),
        linhaBase(['codigo' => '582', 'tipo_folha' => 'domestica']),
        linhaBase(['codigo' => 'D02', 'codigo_dominio' => 'N', 'tipo_folha' => 'domestica', 'documento' => '']),
    ])])
        ->expectsOutputToContain('(código 100): CNPJ/CPF com dígito verificador inválido')
        ->expectsOutputToContain('(código 582): doméstica com código Domínio')
        ->expectsOutputToContain('(código D02): sem CNPJ/CPF')
        ->assertSuccessful();

    expect(Empresa::count())->toBe(3);
});

it('com qualquer erro no arquivo nada é gravado', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([
        linhaBase(),
        linhaBase(['codigo' => '600', 'tipo_folha' => 'mensalista']),
        linhaBase(['codigo' => '700', 'codigo_dominio' => 'X']),
        linhaBase(['codigo' => '100']),
    ])])
        ->expectsOutputToContain('tipo de folha inválido "mensalista"')
        ->expectsOutputToContain('codigo_dominio deve ser S ou N')
        ->expectsOutputToContain('código 100 repetido')
        ->assertFailed();

    expect(Empresa::count())->toBe(0)->and(User::count())->toBe(0);
});

it('recusa arquivo sem as colunas do layout', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira(['1;X'], 'codigo;razao_social')])
        ->expectsOutputToContain('Colunas obrigatórias ausentes')
        ->assertFailed();
});

it('recusa arquivo inexistente', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => '/nao/existe.csv'])->assertFailed();
});

it('campo acima do tamanho da coluna é erro, sem repetir o valor', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([
        linhaBase(['razao_social' => str_repeat('A', 201)]),
        linhaBase(['codigo' => '101', 'documento' => '112223330001811']),
    ])])
        ->expectsOutputToContain('razao_social tem 201 caracteres (máximo 200)')
        ->expectsOutputToContain('documento com mais de 14 dígitos')
        ->doesntExpectOutputToContain('112223330001811')
        ->assertFailed();

    expect(Empresa::count())->toBe(0);
});

it('campo rejeitado não apaga o valor já cadastrado', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['observacao_fixa' => 'Folha sai dia 25'])])])->assertSuccessful();

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['observacao_fixa' => 'senha do portal 123', 'qtd_funcionarios' => 'doze', 'terceirizado' => 'login: x'])])])
        ->expectsOutputToContain('terceirizado parece conter credenciais')
        ->assertSuccessful();

    $empresa = Empresa::where('codigo', '100')->sole();
    expect($empresa->observacao_fixa)->toBe('Folha sai dia 25')
        ->and($empresa->qtd_funcionarios)->toBe(12)
        ->and($empresa->terceirizado)->toBe('NÃO');
});

it('analista com e sem acento é a mesma pessoa', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([
        linhaBase(['analista' => 'JOÃO']),
        linhaBase(['codigo' => '101', 'analista' => 'joao']),
    ])])->assertSuccessful();

    expect(User::pluck('nome')->all())->toBe(['JOÃO']);

    // Reimportar sem acento não gera alteração.
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['analista' => 'JOAO'])])])
        ->expectsOutputToContain('Empresas alteradas')
        ->assertSuccessful();
    expect(Historico::where('entidade', 'empresa')->count())->toBe(2);
});

it('não usa gerente ou visualizador como analista', function () {
    User::factory()->gerente()->create(['nome' => 'KELEN']);

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();

    expect(Empresa::where('codigo', '100')->sole()->analista->analista)->toBeTrue()
        ->and(User::where('nome', 'KELEN')->count())->toBe(2);
});

it('avisa que alteração de cadastro não muda registros da competência aberta', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();
    DB::table('competencias')->insert(['referencia' => '2026-11-01']);

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => 'fixa'])]), '--simular' => true])
        ->expectsOutputToContain('ATENÇÃO: competência aberta (11/2026)')
        ->assertSuccessful();
});

it('empresa nova com competência aberta ganha seus registros na hora (§6)', function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23');
    $gerente = User::factory()->gerente()->create();
    $competencia = app(AbrirCompetencia::class)->executar('2026-11', $gerente, '2026-11-23');
    expect($competencia->registros()->count())->toBe(0);

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([
        linhaBase(),
        linhaBase(['codigo' => '101', 'inicio_competencia' => '2026-12-01']), // ainda não elegível em 11/2026
    ])])
        ->expectsOutputToContain('as empresas novas elegíveis ganham seus registros')
        ->assertSuccessful();

    $empresa = Empresa::where('codigo', '100')->sole();
    expect($competencia->registros()->count())->toBe(6)
        ->and($competencia->registros()->where('empresa_id', $empresa->id)->where('servico_codigo', 'folha')->value('responsavel_id'))->toBe($empresa->analista_id)
        ->and(DB::table('registro_etapas')->count())->toBe(21)
        ->and(Historico::where(['entidade' => 'competencia', 'acao' => 'inclusao_empresas'])->sole()->valor_novo['empresas'])->toBe(1);
});

it('simulação mascara o CPF/CNPJ no diff', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])->assertSuccessful();

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['documento' => '11444777000161'])]), '--simular' => true])
        ->expectsOutputToContain('documento: **********0181 → **********0161')
        ->doesntExpectOutputToContain('11444777000161')
        ->assertSuccessful();
});

it('retira o próprio motivo de revisão quando o arquivo resolve, mantendo o manual', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => '', 'analista' => ''])])])->assertSuccessful();
    $empresa = Empresa::where('codigo', '100')->sole();
    expect($empresa->revisar)->toBe('Tipo de folha vazio na importação');

    $empresa->update(['revisar' => $empresa->revisar.'; Conferir CNPJ']);

    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => 'fixa'])])])->assertSuccessful();
    expect($empresa->fresh()->tipo_folha)->toBe('fixa')
        ->and($empresa->fresh()->revisar)->toBe('Conferir CNPJ');
});

it('arquivo antigo com a coluna resp_rescisao continua importando e a coluna é ignorada', function () {
    $antigo = csvCarteira([linhaAntiga(), linhaAntiga(['codigo' => '101', 'razao_social' => 'BETA LTDA'], '')], CABECALHO_ANTIGO);

    $this->artisan('dp:importar-carteira', ['arquivo' => $antigo])
        ->expectsOutputToContain('Coluna "resp_rescisao" não é mais usada')
        ->assertSuccessful();

    $alfa = Empresa::where('codigo', '100')->sole();
    expect(Empresa::count())->toBe(2)
        ->and($alfa->analista->nome)->toBe('KELEN')
        ->and($alfa->getAttributes())->not->toHaveKey('resp_rescisao_id')
        // O nome que estava só na coluna antiga não vira analista.
        ->and(User::pluck('nome')->all())->toBe(['KELEN']);

    // O mesmo cadastro no layout novo (sem a coluna) não gera alteração.
    $antes = Historico::count();
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(), linhaBase(['codigo' => '101', 'razao_social' => 'BETA LTDA'])])])
        ->assertSuccessful();
    expect(Historico::count())->toBe($antes);
});

it('arquivo sem a coluna resp_rescisao importa sem aviso sobre ela', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase()])])
        ->doesntExpectOutputToContain('resp_rescisao')
        ->assertSuccessful();

    expect(Empresa::where('codigo', '100')->sole()->analista->nome)->toBe('KELEN');
});

it('PRODUTOR RURAL grava o segmento (separado do grupo) só quando o segmento está vazio', function () {
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => 'PRODUTOR RURAL', 'grupo' => 'fast'])])])->assertSuccessful();
    $e = Empresa::where('codigo', '100')->sole();
    expect($e->segmento)->toBe('Produtor rural')->and($e->grupo)->toBe('FAST')->and($e->tipo_folha)->toBe('variavel');

    // Empresa já existente sem segmento ganha o segmento; o definido pela gerência nunca é trocado.
    $e->update(['segmento' => null]);
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => 'PRODUTOR RURAL', 'grupo' => 'fast'])])])->assertSuccessful();
    expect($e->fresh()->segmento)->toBe('Produtor rural');

    $e->update(['segmento' => 'Agropecuária']);
    $this->artisan('dp:importar-carteira', ['arquivo' => csvCarteira([linhaBase(['tipo_folha' => 'PRODUTOR RURAL', 'grupo' => 'fast'])])])->assertSuccessful();
    expect($e->fresh()->segmento)->toBe('Agropecuária');
});
