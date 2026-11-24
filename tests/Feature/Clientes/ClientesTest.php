<?php

use App\Domain\Clientes\ClienteException;
use App\Domain\Clientes\SalvarCliente;
use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Livewire\Clientes;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use App\Services\Carteira\ImportadorCarteira;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->bruno = User::factory()->create(['nome' => 'Bruno']);
    $this->carla = User::factory()->create(['nome' => 'Carla']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA LTDA', 'analista_id' => $this->ana->id]);
});

/** Formulário completo a partir de uma empresa, com alterações. */
function formCliente(Empresa $e, array $mudar = []): array
{
    return $mudar + [
        'codigo' => $e->codigo, 'codigo_dominio' => $e->codigo_dominio, 'razao_social' => $e->razao_social, 'documento' => $e->documento,
        'grupo' => $e->grupo, 'qtd_funcionarios' => (string) $e->qtd_funcionarios, 'tipo_folha' => $e->tipo_folha,
        'analista_id' => (string) $e->analista_id, 'terceirizado' => $e->terceirizado,
        'canal_recebimento' => $e->canal_recebimento, 'canal_envio' => $e->canal_envio, 'observacao_fixa' => $e->observacao_fixa,
        'revisar' => $e->revisar, 'inicio_competencia' => $e->inicio_competencia->format('Y-m'),
        'saida_competencia' => $e->saida_competencia?->format('Y-m'), 'ativo' => $e->ativo,
    ];
}

function alterarCliente(Empresa $e, array $mudar, ?User $autor = null, bool $repassar = true): array
{
    return app(SalvarCliente::class)->alterar($e->id, SalvarCliente::versao($e->id), formCliente($e->fresh(), $mudar), $autor ?? test()->gerente, $repassar);
}

it('gerente cadastra cliente pela tela; com competência aberta ele já ganha as atividades', function () {
    $nov = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->call('novo')
        ->set('form.codigo', '202')->set('form.razao_social', 'beta comércio ltda')->set('form.documento', '11.222.333/0001-81')
        ->set('form.tipo_folha', 'fixa')->set('form.analista_id', (string) $this->bruno->id)
        ->call('salvar')
        ->assertSee('Cliente 202 — BETA COMÉRCIO LTDA cadastrado.')
        ->assertSee('Competência 11/2026: 6 atividade(s) criada(s)');

    $beta = Empresa::query()->where('codigo', '202')->sole();
    expect($beta)->documento->toBe('11222333000181')->analista_id->toBe($this->bruno->id)->revisar->toBeNull()
        ->and(Registro::query()->where('competencia_id', $nov->id)->where('empresa_id', $beta->id)->where('responsavel_id', $this->bruno->id)->count())->toBe(6)
        ->and(Historico::query()->where('entidade', 'empresa')->where('entidade_id', $beta->id)->value('acao'))->toBe('criacao');
});

it('valida código repetido, CNPJ inválido, tipo de folha e texto com senha', function (array $mudar, string $erro) {
    Empresa::factory()->create(['codigo' => '202']);
    $inativo = User::factory()->create(['ativo' => false]);
    if (($mudar['analista_id'] ?? null) === 'INATIVO') {
        $mudar['analista_id'] = (string) $inativo->id;
    }

    expect(fn () => alterarCliente($this->alfa, $mudar))->toThrow(ClienteException::class, $erro);
})->with([
    'código repetido' => [['codigo' => '202'], 'Já existe cliente com o código 202'],
    'cnpj inválido' => [['documento' => '11.222.333/0001-82'], 'CNPJ/CPF inválido'],
    'sem tipo' => [['tipo_folha' => ''], 'Escolha o tipo de folha'],
    'senha na observação' => [['observacao_fixa' => 'senha do eSocial 1234'], 'não registre senhas'],
    'saída antes do início' => [['saida_competencia' => '2026-10'], 'A saída não pode ser antes do início'],
    'analista inativo' => [['analista_id' => 'INATIVO'], 'escolha um usuário ativo'],
]);

it('trocar o analista passa para o novo as atividades e solicitações em aberto — e só as que estavam com o anterior', function () {
    $nov = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
    $reg = fn (string $s) => Registro::query()->where('empresa_id', $this->alfa->id)->where('servico_codigo', $s)->sole();
    DB::table('registros')->where('id', $reg('folha')->id)->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-20']);
    DB::table('registros')->where('id', $reg('inss')->id)->update(['responsavel_id' => $this->carla->id]);   // a gerência já tinha passado
    $sol = app(CriarSolicitacao::class)->executar(new NovaSolicitacao(tipo: 'ferias', empresaId: $this->alfa->id,
        funcionarioNome: 'Fulano', canal: 'email', recebidaEm: '2026-11-19'), $this->gerente, '2026-11-23');

    $msgs = alterarCliente($this->alfa, ['analista_id' => (string) $this->bruno->id]);

    expect($msgs)->toContain('4 atividade(s) em aberto passada(s) para Bruno.', '1 solicitação(ões) em aberto passada(s) ao novo responsável.')
        ->and($reg('folha')->responsavel_id)->toBe($this->ana->id)        // concluída: fica com quem fez
        ->and($reg('inss')->responsavel_id)->toBe($this->carla->id)       // passada à mão: fica
        ->and($reg('fgts')->responsavel_id)->toBe($this->bruno->id)
        ->and($sol->fresh()->responsavel_id)->toBe($this->bruno->id)
        ->and(Historico::query()->where('entidade', 'registro')->where('entidade_id', $reg('fgts')->id)->where('acao', 'responsavel')->value('valor_novo'))
        ->toMatchArray(['nome' => 'Bruno', 'origem' => 'cadastro do cliente']);
});

it('sem repassar, só o cadastro muda; competência fechada nunca é tocada', function () {
    $nov = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    alterarCliente($this->alfa, ['analista_id' => (string) $this->bruno->id], repassar: false);

    expect($this->alfa->fresh()->analista_id)->toBe($this->bruno->id)
        ->and(Registro::query()->where('competencia_id', $nov->id)->where('responsavel_id', $this->bruno->id)->count())->toBe(0);
});

it('trocar o analista leva também as rescisões em aberto (não há responsável separado), com histórico', function () {
    $novaSol = fn (string $tipo, ?int $resp = null) => app(CriarSolicitacao::class)->executar(new NovaSolicitacao(tipo: $tipo,
        empresaId: $this->alfa->id, funcionarioNome: 'Fulano', canal: 'email', recebidaEm: '2026-11-19', responsavelId: $resp),
        $this->gerente, '2026-11-23');
    $rescisao = $novaSol('rescisao');
    $admissao = $novaSol('admissao');
    $daCarla = $novaSol('rescisao', $this->carla->id);   // passada à mão: fica

    expect($rescisao->responsavel_id)->toBe($this->ana->id);

    $msgs = alterarCliente($this->alfa, ['analista_id' => (string) $this->bruno->id]);

    expect($rescisao->fresh()->responsavel_id)->toBe($this->bruno->id)
        ->and($admissao->fresh()->responsavel_id)->toBe($this->bruno->id)
        ->and($daCarla->fresh()->responsavel_id)->toBe($this->carla->id)
        ->and(implode(' ', $msgs))->toContain('2 solicitação(ões) em aberto passada(s)')
        ->and(Historico::query()->where('entidade', 'solicitacao')->where('entidade_id', $rescisao->id)->where('acao', 'responsavel')->value('valor_novo'))
        ->toMatchArray(['responsavel_id' => $this->bruno->id, 'nome' => 'Bruno', 'origem' => 'cadastro do cliente']);
});

it('campo antigo de responsável por rescisões enviado no formulário é ignorado', function () {
    $msgs = alterarCliente($this->alfa, ['resp_rescisao_id' => (string) $this->carla->id]);

    expect($msgs)->toBe([])
        ->and(Historico::query()->where('entidade', 'empresa')->where('entidade_id', $this->alfa->id)->count())->toBe(0);
});

it('trocar o tipo de folha avisa que vale da próxima competência e resolve a marcação de tipo vazio', function () {
    app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
    DB::table('empresas')->where('id', $this->alfa->id)->update(['revisar' => ImportadorCarteira::MOTIVO_TIPO_VAZIO.'; Conferir grupo']);

    $msgs = alterarCliente($this->alfa, ['tipo_folha' => 'fixa']);

    expect(implode(' ', $msgs))->toContain('vale a partir da próxima competência')
        ->and($this->alfa->fresh()->revisar)->toBe('Conferir grupo')
        ->and(Registro::query()->where('empresa_id', $this->alfa->id)->where('servico_codigo', 'folha')->value('tipo_folha'))->toBe('variavel');
});

it('empresa com folha e sem analista fica marcada para revisar', function () {
    alterarCliente($this->alfa, ['analista_id' => '']);

    expect($this->alfa->fresh()->revisar)->toBe(ImportadorCarteira::MOTIVO_SEM_ANALISTA);
});

it('trava contra edição simultânea', function () {
    $versao = SalvarCliente::versao($this->alfa->id);
    alterarCliente($this->alfa, ['grupo' => 'GRUPO A']);

    app(SalvarCliente::class)->alterar($this->alfa->id, $versao, formCliente($this->alfa->fresh(), ['grupo' => 'GRUPO B']), $this->gerente);
})->throws(ClienteException::class, 'alterado por outra pessoa');

it('colaborador e visualizador consultam, mas não cadastram nem alteram', function () {
    $v = User::factory()->visualizador()->create();

    Livewire::actingAs($this->ana)->test(Clientes::class)->assertSee('ALFA LTDA')->assertDontSee('+ Novo cliente')
        ->call('abrir', $this->alfa->id)->assertSee('Somente leitura')
        ->set('form.razao_social', 'OUTRA')->call('salvar')->assertForbidden();
    Livewire::actingAs($v)->test(Clientes::class)->call('novo')->assertForbidden();

    expect(fn () => alterarCliente($this->alfa, ['grupo' => 'X'], $this->ana))->toThrow(AuthorizationException::class)
        ->and($this->alfa->fresh()->razao_social)->toBe('ALFA LTDA');
});

it('visualizador não vê CNPJ/CPF', function () {
    DB::table('empresas')->where('id', $this->alfa->id)->update(['documento' => '11222333000181']);
    $v = User::factory()->visualizador()->create();

    Livewire::actingAs($v)->test(Clientes::class)->assertDontSee('11.222.333/0001-81');
    Livewire::actingAs($this->ana)->test(Clientes::class)->assertSee('11.222.333/0001-81');
});

it('carteira por analista e filtros da lista', function () {
    Empresa::factory()->tipo('domestica')->create(['razao_social' => 'MARIA DOMÉSTICA', 'analista_id' => $this->bruno->id]);
    Empresa::factory()->create(['razao_social' => 'ÓRFÃ LTDA', 'analista_id' => null]);
    Empresa::factory()->create(['razao_social' => 'ANTIGA LTDA', 'ativo' => false, 'analista_id' => $this->ana->id]);

    Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->assertViewHas('totais', fn ($t) => $t['ativas'] === 3 && $t['inativas'] === 1 && $t['sem_analista'] === 1)
        ->assertViewHas('carteiras', fn ($c) => collect($c)->firstWhere('nome', 'Ana')['total'] === 1
            && ! array_key_exists('rescisoes', collect($c)->firstWhere('nome', 'Ana'))
            && collect($c)->firstWhere('nome', 'Bruno')['por_tipo'] === ['domestica' => 1])
        ->call('filtrarAnalista', (string) $this->bruno->id)->assertSee('MARIA DOMÉSTICA')->assertDontSee('ALFA LTDA')
        ->call('filtrarAnalista', 'nenhum')->assertSee('ÓRFÃ LTDA')->assertDontSee('MARIA DOMÉSTICA')
        ->call('limparFiltros')->set('situacao', 'inativas')->assertSee('ANTIGA LTDA')->assertDontSee('ALFA LTDA')
        ->set('situacao', 'xyz')->assertSet('situacao', 'ativas');
});

it('reativar cliente com competência aberta gera as atividades dele', function () {
    $antiga = Empresa::factory()->create(['razao_social' => 'VOLTOU LTDA', 'ativo' => false, 'analista_id' => $this->ana->id]);
    $nov = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    $msgs = alterarCliente($antiga, ['ativo' => true]);

    expect(implode(' ', $msgs))->toContain('Competência 11/2026: 6 atividade(s)')
        ->and(Registro::query()->where('competencia_id', $nov->id)->where('empresa_id', $antiga->id)->count())->toBe(6);
});

it('aba Clientes no menu e acesso pela URL', function () {
    $this->actingAs($this->ana)->get(route('clientes', ['cliente' => $this->alfa->id]))
        ->assertOk()->assertSeeHtml('aria-label="Cliente selecionado"')->assertSee('Clientes');
    auth()->logout();
    $this->get('/clientes')->assertRedirect('/login');
});

it('cliente importado sem tipo: a tela obriga a escolher e, confirmando "sem folha", libera a abertura', function () {
    $semTipo = Empresa::factory()->tipo('sem_folha')->create(['razao_social' => 'SEM TIPO LTDA', 'revisar' => ImportadorCarteira::MOTIVO_TIPO_VAZIO]);

    Livewire::actingAs($this->gerente)->test(Clientes::class)
        ->call('abrir', $semTipo->id)->assertSet('form.tipo_folha', '')
        ->call('salvar')->assertSee('Escolha o tipo de folha')
        ->set('form.tipo_folha', 'sem_folha')->call('salvar')->assertSee('Cadastro atualizado.');

    expect($semTipo->fresh()->revisar)->toBeNull();
});

it('histórico do cadastro não guarda o número do CNPJ/CPF (LGPD)', function () {
    alterarCliente($this->alfa, ['documento' => '11.222.333/0001-81']);

    $h = Historico::query()->where('entidade', 'empresa')->where('entidade_id', $this->alfa->id)->sole();
    expect($h->valor_novo)->toBe(['documento' => 'informado'])
        ->and(json_encode($h->getAttributes()))->not->toContain('11222333000181');
});
