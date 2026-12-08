<?php

use App\Domain\Clientes\ClienteException;
use App\Domain\Clientes\SalvarCliente;
use App\Domain\Equipe\GerenciarUsuarios;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;

/*
| Auditoria no cadastro (08/12/2026, regras §6b): segmento separado do grupo; auditor só com o cargo auditor;
| troca no histórico; quem é auditor de empresas não muda de cargo nem é inativado.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->auditora = User::factory()->auditor()->create(['nome' => 'Fabiana']);
    $this->empresa = Empresa::factory()->create(['codigo' => '301', 'razao_social' => 'FAST COMERCIO LTDA', 'analista_id' => $this->ana->id]);
});

function audcForm(Empresa $e, array $mudar = []): array
{
    return $mudar + [
        'codigo' => $e->codigo, 'codigo_dominio' => $e->codigo_dominio, 'razao_social' => $e->razao_social, 'documento' => $e->documento,
        'grupo' => $e->grupo, 'segmento' => $e->segmento, 'qtd_funcionarios' => (string) $e->qtd_funcionarios, 'tipo_folha' => $e->tipo_folha,
        'analista_id' => (string) $e->analista_id, 'auditor_id' => (string) $e->auditor_id, 'terceirizado' => $e->terceirizado,
        'canal_recebimento' => $e->canal_recebimento, 'canal_envio' => $e->canal_envio, 'observacao_fixa' => $e->observacao_fixa,
        'revisar' => $e->revisar, 'inicio_competencia' => $e->inicio_competencia->format('Y-m'),
        'saida_competencia' => $e->saida_competencia?->format('Y-m'), 'ativo' => $e->ativo,
    ];
}

function audcAlterar(Empresa $e, array $mudar): array
{
    return app(SalvarCliente::class)->alterar($e->id, SalvarCliente::versao($e->id), audcForm($e->fresh(), $mudar), test()->gerente);
}

it('grava grupo, segmento e auditor independentes, com histórico', function () {
    audcAlterar($this->empresa, ['grupo' => 'FAST', 'segmento' => 'Produtor rural', 'auditor_id' => (string) $this->auditora->id]);

    expect($this->empresa->fresh())->grupo->toBe('FAST')->segmento->toBe('Produtor rural')->auditor_id->toBe($this->auditora->id);
    $h = Historico::query()->where('entidade', 'empresa')->where('entidade_id', $this->empresa->id)->latest('id')->first();
    expect($h->valor_novo)->toMatchArray(['segmento' => 'Produtor rural', 'auditor_id' => $this->auditora->id]);
});

it('auditor só com o cargo auditor e ativo', function () {
    expect(fn () => audcAlterar($this->empresa, ['auditor_id' => (string) $this->ana->id]))
        ->toThrow(ClienteException::class, 'Auditor: escolha um usuário ativo com o cargo auditor.');
    $inativa = User::factory()->auditor()->inativo()->create();
    expect(fn () => audcAlterar($this->empresa, ['auditor_id' => (string) $inativa->id]))->toThrow(ClienteException::class);
});

it('auditor não pode ser analista do cliente', function () {
    expect(fn () => audcAlterar($this->empresa, ['analista_id' => (string) $this->auditora->id]))->toThrow(ClienteException::class);
});

it('quem é auditor de empresa não muda de cargo nem é inativado; sem empresas, pode', function () {
    audcAlterar($this->empresa, ['auditor_id' => (string) $this->auditora->id]);
    $equipe = app(GerenciarUsuarios::class);

    expect(fn () => $equipe->alterar($this->auditora, ['papel' => User::PAPEL_COLABORADOR], $this->gerente))
        ->toThrow(DomainException::class, 'auditor de 1 empresa(s)');
    expect(fn () => $equipe->alterar($this->auditora, ['ativo' => false], $this->gerente))->toThrow(DomainException::class);

    audcAlterar($this->empresa, ['auditor_id' => '']);
    expect($equipe->alterar($this->auditora->fresh(), ['papel' => User::PAPEL_COLABORADOR], $this->gerente))->toHaveKey('papel');
});

it('cargo auditor pode ser criado pelo dp:usuario', function () {
    [$u] = app(GerenciarUsuarios::class)->criar('Nova Auditora', 'nova.auditora@exemplo.com', User::PAPEL_AUDITOR, false, $this->gerente);
    expect($u->papel)->toBe(User::PAPEL_AUDITOR)->and(User::ROTULOS_PAPEL[$u->papel])->toBe('Auditor');
});

it('auditor nunca fica como analista (criação e troca de cargo)', function () {
    [$u] = app(GerenciarUsuarios::class)->criar('Outra Auditora', 'outra.auditora@exemplo.com', User::PAPEL_AUDITOR, true, $this->gerente);
    expect($u->analista)->toBeFalse();

    $livre = User::factory()->create(['nome' => 'Livre', 'analista' => true]);
    app(GerenciarUsuarios::class)->alterar($livre, ['papel' => User::PAPEL_AUDITOR], $this->gerente);
    expect($livre->fresh())->papel->toBe(User::PAPEL_AUDITOR)->analista->toBeFalse();
});

it('analista com carteira só vira auditor depois do repasse', function () {
    expect(fn () => app(GerenciarUsuarios::class)->alterar($this->ana, ['papel' => User::PAPEL_AUDITOR], $this->gerente))
        ->toThrow(DomainException::class, 'repasse no cadastro dos clientes');
    expect($this->ana->fresh()->papel)->toBe(User::PAPEL_COLABORADOR);
});
