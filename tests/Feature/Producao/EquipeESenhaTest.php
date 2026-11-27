<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Equipe\GerenciarUsuarios;
use App\Models\Historico;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\ServicosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Database\Seeders\UsuarioGerenteSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function senhaDaSaida(string $saida): string
{
    preg_match('/Senha provisória \(mostrada só agora\): (\S+)/', $saida, $m);

    return $m[1];
}

it('dp:usuario cria com senha provisória forte, que exige troca, com autor e sem senha no histórico', function () {
    $g = User::factory()->gerente()->create(['email' => 'chefe@exemplo.test']);
    $this->artisan('dp:usuario', ['acao' => 'criar', '--nome' => 'Ana Souza', '--email' => 'Ana@Exemplo.test', '--papel' => 'colaborador', '--por' => 'chefe@exemplo.test'])
        ->expectsOutputToContain('Senha provisória (mostrada só agora)')->assertSuccessful();

    $u = User::where('email', 'ana@exemplo.test')->sole();
    expect($u)->papel->toBe('colaborador')->ativo->toBeTrue()->deve_trocar_senha->toBeTrue()->analista->toBeTrue();
    expect(Historico::where(['entidade' => 'usuario', 'entidade_id' => $u->id, 'acao' => 'criacao'])->sole()->usuario_id)->toBe($g->id);
    expect(json_encode(Historico::where('entidade', 'usuario')->get()))->not->toContain('password');
});

it('dp:usuario exige --por de um gerente ativo, exceto para criar o 1º gerente', function () {
    $this->artisan('dp:usuario', ['acao' => 'criar', '--nome' => 'Primeiro', '--email' => 'g1@exemplo.test', '--papel' => 'gerente'])->assertSuccessful();
    $this->artisan('dp:usuario', ['acao' => 'criar', '--nome' => 'Ana', '--email' => 'ana@exemplo.test'])
        ->expectsOutputToContain('Informe --por=')->assertFailed();
    $colab = User::factory()->create(['email' => 'colab@exemplo.test']);
    $this->artisan('dp:usuario', ['acao' => 'criar', '--nome' => 'Ana', '--email' => 'ana@exemplo.test', '--por' => 'colab@exemplo.test'])
        ->expectsOutputToContain('--por deve ser um gerente ativo')->assertFailed();
    expect(User::where('email', 'ana@exemplo.test')->exists())->toBeFalse();
});

it('dp:usuario recusa e-mail repetido, papel inválido e e-mail .invalid', function (array $opcoes, string $erro) {
    User::factory()->create(['email' => 'ana@exemplo.test']);
    User::factory()->gerente()->create(['email' => 'chefe@exemplo.test']);
    $this->artisan('dp:usuario', ['acao' => 'criar', '--nome' => 'X', '--por' => 'chefe@exemplo.test'] + $opcoes)->expectsOutputToContain($erro)->assertFailed();
})->with([
    [['--email' => 'ANA@exemplo.test'], 'Já existe usuário'],
    [['--email' => 'b@exemplo.test', '--papel' => 'admin'], 'Papel inválido'],
    [['--email' => 'c@pendente.invalid'], 'E-mail inválido'],
]);

it('dp:usuario ativa analista importado com e-mail real; desativar encerra as sessões', function () {
    $analista = User::factory()->inativo()->create(['email' => 'joana@pendente.invalid', 'nome' => 'Joana']);
    User::factory()->gerente()->create(['email' => 'chefe@exemplo.test']);
    $this->artisan('dp:usuario', ['acao' => 'alterar', 'usuario' => (string) $analista->id, '--email' => 'joana@exemplo.test', '--ativar' => true, '--por' => 'chefe@exemplo.test'])
        ->assertSuccessful();
    expect($analista->fresh())->email->toBe('joana@exemplo.test')->ativo->toBeTrue();

    DB::table('sessions')->insert(['id' => 'sessao-x', 'user_id' => $analista->id, 'payload' => '', 'last_activity' => time()]);
    $this->artisan('dp:usuario', ['acao' => 'alterar', 'usuario' => 'joana@exemplo.test', '--desativar' => true, '--por' => 'chefe@exemplo.test'])->assertSuccessful();
    expect($analista->fresh()->ativo)->toBeFalse()->and(DB::table('sessions')->where('user_id', $analista->id)->count())->toBe(0);
});

it('não deixa o sistema sem gerente ativo', function () {
    $g = User::factory()->gerente()->create();
    $this->artisan('dp:usuario', ['acao' => 'alterar', 'usuario' => (string) $g->id, '--desativar' => true, '--por' => (string) $g->id])
        ->expectsOutputToContain('único gerente ativo')->assertFailed();
    $this->artisan('dp:usuario', ['acao' => 'alterar', 'usuario' => (string) $g->id, '--papel' => 'colaborador', '--por' => (string) $g->id])->assertFailed();

    $outro = User::factory()->gerente()->create();
    $this->artisan('dp:usuario', ['acao' => 'alterar', 'usuario' => (string) $g->id, '--papel' => 'colaborador', '--por' => (string) $outro->id])->assertSuccessful();
});

it('senha provisória: só acessa a troca de senha (telas, Livewire e Excel bloqueados)', function () {
    $u = User::factory()->create(['deve_trocar_senha' => true]);

    $this->actingAs($u)->get('/rotinas')->assertRedirect(route('senha'));
    $this->actingAs($u)->get('/solicitacoes')->assertRedirect(route('senha'));
    $this->actingAs($u)->get(route('senha'))->assertOk()->assertSee('senha provisória')->assertDontSee('Cronograma</a>', false);
    $this->actingAs($u)->post(route('logout'))->assertRedirect(route('login'));
});

it('troca de senha: confere a atual, aplica a política, libera o acesso e encerra outras sessões', function () {
    $u = User::factory()->create(['password' => 'Provisoria123456', 'deve_trocar_senha' => true]);
    DB::table('sessions')->insert(['id' => 'outra-sessao', 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);

    $this->actingAs($u)->put(route('senha.salvar'), ['senha_atual' => 'errada', 'senha' => 'NovaSenha2026x', 'senha_confirmation' => 'NovaSenha2026x'])
        ->assertSessionHasErrors('senha_atual');
    foreach ([['curta1', 'pelo menos 12'], ['sóletrasnenhumnumero', 'números'], ['123456789012345 ', 'letras']] as [$fraca, $erro]) {
        $this->actingAs($u)->put(route('senha.salvar'), ['senha_atual' => 'Provisoria123456', 'senha' => $fraca, 'senha_confirmation' => $fraca])
            ->assertSessionHasErrors('senha');
        expect(session('errors')->first('senha'))->toContain($erro);
    }
    $this->actingAs($u)->put(route('senha.salvar'), ['senha_atual' => 'Provisoria123456', 'senha' => 'Provisoria123456', 'senha_confirmation' => 'Provisoria123456'])
        ->assertSessionHasErrors('senha');
    expect(session('errors')->first('senha'))->toContain('diferente');

    $this->actingAs($u)->put(route('senha.salvar'), ['senha_atual' => 'Provisoria123456', 'senha' => 'NovaSenha2026x', 'senha_confirmation' => 'NovaSenha2026x'])
        ->assertRedirect(route('rotinas.atual'));

    $u->refresh();
    expect($u->deve_trocar_senha)->toBeFalse()->and(Hash::check('NovaSenha2026x', $u->password))->toBeTrue();
    expect(DB::table('sessions')->where('id', 'outra-sessao')->exists())->toBeFalse();
    $this->actingAs($u)->get('/competencias')->assertOk();
});

it('dp:usuario senha gera provisória e encerra as sessões', function () {
    $u = User::factory()->create(['email' => 'ana@exemplo.test']);
    User::factory()->gerente()->create(['email' => 'chefe@exemplo.test']);
    DB::table('sessions')->insert(['id' => 's1', 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);

    $this->artisan('dp:usuario', ['acao' => 'senha', 'usuario' => 'ana@exemplo.test', '--por' => 'chefe@exemplo.test'])
        ->expectsConfirmation('Gerar senha provisória para '.$u->nome.' <ana@exemplo.test>? As sessões abertas dele serão encerradas.', 'yes')
        ->assertSuccessful();
    expect($u->fresh()->deve_trocar_senha)->toBeTrue()->and(DB::table('sessions')->where('user_id', $u->id)->count())->toBe(0);
});

it('login com senha provisória cai na troca de senha', function () {
    $u = User::factory()->create(['email' => 'ana@exemplo.test']);
    $senha = app(GerenciarUsuarios::class)->senhaProvisoria($u);

    $this->post('/login', ['email' => 'ana@exemplo.test', 'password' => $senha])->assertRedirect(route('rotinas.atual'));
    $this->get(route('rotinas.atual'))->assertRedirect(route('senha'));
});

it('gerente do seeder (.env) também troca a senha no 1º acesso', function () {
    config(['dp.gerente.email' => 'gerente@exemplo.test', 'dp.gerente.senha' => 'SenhaDoEnv12345', 'dp.gerente.nome' => 'Gerente']);
    $this->seed(UsuarioGerenteSeeder::class);
    expect(User::where('email', 'gerente@exemplo.test')->sole()->deve_trocar_senha)->toBeTrue();
});

it('senha provisória bloqueia o Excel e chamadas Livewire reais (/livewire/update)', function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $u = User::factory()->gerente()->create();
    $c = app(AbrirCompetencia::class)->executar('2026-11', $u, '2026-11-23');

    $pagina = $this->actingAs($u)->get('/competencias')->assertOk()->getContent();
    preg_match('/data-update-uri="([^"]+)"/', $pagina, $uri);
    preg_match_all('/wire:snapshot="([^"]+)"/', $pagina, $snaps);
    $snap = collect($snaps[1])->map(fn ($x) => html_entity_decode($x))->first(fn ($x) => json_decode($x, true)['memo']['name'] === 'competencias');
    $chamar = fn () => $this->actingAs($u)->postJson(parse_url($uri[1], PHP_URL_PATH),
        ['components' => [['snapshot' => $snap, 'updates' => [], 'calls' => [['path' => '', 'method' => 'cancelar', 'params' => []]]]]],
        ['X-Livewire' => '1']);
    // (Uma chamada só por teste: o Livewire memoriza a última rota a que aplicou middlewares dentro do mesmo
    // processo; em produção cada requisição do PHP-FPM começa do zero — validado na stack local.)
    $u->forceFill(['deve_trocar_senha' => true])->save();
    $chamar()->assertForbidden();
    $this->actingAs($u)->post(route('competencias.excel', $c->id))->assertRedirect(route('senha'));
});

it('seeder do gerente grava a criação no histórico', function () {
    config(['dp.gerente.email' => 'gerente@exemplo.test', 'dp.gerente.senha' => 'SenhaDoEnv12345', 'dp.gerente.nome' => 'Gerente']);
    $this->seed(UsuarioGerenteSeeder::class);
    expect(Historico::where(['entidade' => 'usuario', 'acao' => 'criacao'])->sole()->valor_novo['origem'])->toBe('UsuarioGerenteSeeder');
});

it('dp:verificar-instalacao passa num banco pronto e aponta o que falta', function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->artisan('dp:verificar-instalacao')->expectsOutputToContain('Gerente ativo')->assertFailed();

    User::factory()->gerente()->create();
    $this->artisan('dp:verificar-instalacao')->expectsOutputToContain('Instalação OK.')->assertSuccessful();

    config(['app.debug' => true, 'session.secure' => false]);
    $this->artisan('dp:verificar-instalacao', ['--producao' => true])->expectsOutputToContain('APP_DEBUG=true')->assertFailed();
});

it('dp:verificar-instalacao mostra a integração do Onvio pelo token do endpoint', function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    User::factory()->gerente()->create();
    $temPapel = (bool) DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'n8n_writer' AND rolcanlogin");

    config(['dp.integracao.onvio_token_sha256' => hash('sha256', 'token-de-teste')]);
    $this->artisan('dp:verificar-instalacao')->expectsOutputToContain('endpoint com token configurado')->assertSuccessful();

    if (! $temPapel) {
        config(['dp.integracao.onvio_token_sha256' => '']);
        $this->artisan('dp:verificar-instalacao')->expectsOutputToContain('gere o token com dp:token-onvio')->assertSuccessful();
    }
});
