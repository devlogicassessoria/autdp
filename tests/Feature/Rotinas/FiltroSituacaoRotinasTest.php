<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Livewire\Rotinas;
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
| Filtro de situação com várias escolhas nas Rotinas (30/11/2026): OU entre as situações, E com os outros filtros.
| Cenário em 26/11/2026: 13º 1ª parcela (prazo 25/11) da ALFA pendente → vencida; a da BETA concluída;
| FGTS da BETA em revisão interna; FGTS da GAMA aguardando documentação.
*/

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->alfa = Empresa::factory()->create(['codigo' => '101', 'razao_social' => 'ALFA COMERCIO LTDA']);
    $this->beta = Empresa::factory()->create(['codigo' => '202', 'razao_social' => 'BETA SERVICOS LTDA']);
    $this->gama = Empresa::factory()->create(['codigo' => '303', 'razao_social' => 'GAMA INDUSTRIA LTDA']);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');

    $reg = fn (Empresa $e, string $s) => Registro::query()->where('empresa_id', $e->id)->where('servico_codigo', $s)->sole();
    $this->reg = $reg;
    DB::table('registros')->where('id', $reg($this->beta, 'd13a')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-25']);
    DB::table('registros')->where('id', $reg($this->gama, 'd13a')->id)
        ->update(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-11-25']);
    DB::table('registros')->where('id', $reg($this->beta, 'fgts')->id)->update(['status' => 'revisao_interna']);
    DB::table('registros')->where('id', $reg($this->gama, 'fgts')->id)
        ->update(['status' => 'aguardando_documentacao', 'pendencias' => 'Falta a relação de demitidos']);
    $this->travelTo('2026-11-26 09:00:00');
});

function fsTela(User $u, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($u)->test(Rotinas::class, ['competencia' => Competencia::sole()]);
}

it('várias situações: OU entre elas (nova URL com vírgula)', function () {
    fsTela($this->gerente, ['situacao' => 'em_atraso,revisao_interna'])
        ->assertSet('situacao', 'em_atraso,revisao_interna')
        ->assertSee(['ALFA COMERCIO LTDA', 'BETA SERVICOS LTDA'])->assertDontSee('GAMA INDUSTRIA LTDA')
        ->assertSee('Situação: <strong>2 situações</strong>', false);
});

it('E com os outros filtros (busca e serviço)', function () {
    fsTela($this->gerente, ['situacao' => 'em_atraso,revisao_interna', 'busca' => 'beta'])
        ->assertSee('BETA SERVICOS LTDA')->assertDontSee('ALFA COMERCIO LTDA');
    fsTela($this->gerente, ['situacao' => 'revisao_interna,aguardando_documentacao', 'servico' => 'fgts'])
        ->assertSee(['BETA SERVICOS LTDA', 'GAMA INDUSTRIA LTDA'])->assertDontSee('ALFA COMERCIO LTDA');
    fsTela($this->gerente, ['situacao' => 'revisao_interna', 'servico' => 'd13a'])
        ->assertSee('Nenhuma empresa com esses filtros.');
});

it('status gravado inclui os vencidos; link antigo de uma situação continua valendo', function () {
    // 13º da ALFA está pendente e vencido: aparece em "pendente" e em "em atraso".
    fsTela($this->gerente, ['situacao' => 'pendente', 'servico' => 'd13a'])
        ->assertSet('situacao', 'pendente')
        ->assertSee('ALFA COMERCIO LTDA')->assertDontSee('BETA SERVICOS LTDA');
    fsTela($this->gerente, ['situacao' => 'em_atraso'])
        ->assertSee('ALFA COMERCIO LTDA')->assertDontSee('BETA SERVICOS LTDA')->assertDontSee('GAMA INDUSTRIA LTDA');
});

it('descarta valores inválidos e repetidos da URL', function () {
    fsTela($this->gerente, ['situacao' => "revisao_interna,xyz,revisao_interna,x' or 1=1"])
        ->assertOk()->assertSet('situacao', 'revisao_interna')
        ->assertSee('BETA SERVICOS LTDA')->assertDontSee('ALFA COMERCIO LTDA');
    fsTela($this->gerente, ['situacao' => 'xyz,,'])->assertOk()->assertSet('situacao', '')->assertSee('GAMA INDUSTRIA LTDA');
});

it('totais clicáveis acrescentam e retiram; números não mudam; limpar volta ao padrão', function () {
    $totais = null;
    $t = fsTela($this->gerente)->assertViewHas('totais', function ($v) use (&$totais) {
        $totais = $v;

        return $v['revisao_interna'] === 1 && $v['em_atraso'] === 1;
    });

    $t->call('alternarSituacao', 'em_atraso')->assertSet('situacao', 'em_atraso')
        ->call('alternarSituacao', 'revisao_interna')->assertSet('situacao', 'em_atraso,revisao_interna')
        ->assertSeeHtml('aria-pressed="true"')
        ->assertViewHas('totais', fn ($v) => $v === $totais)
        ->assertSee('BETA SERVICOS LTDA')->assertDontSee('GAMA INDUSTRIA LTDA')
        ->call('alternarSituacao', 'em_atraso')->assertSet('situacao', 'revisao_interna')
        ->call('alternarSituacao', 'nao_existe')->assertSet('situacao', 'revisao_interna')
        ->call('limparFiltros')->assertSet('situacao', '')
        ->assertDontSeeHtml('aria-pressed="true"')
        ->assertSee('GAMA INDUSTRIA LTDA');
});

it('"marcar todas do filtro" da alteração em massa respeita a seleção múltipla', function () {
    fsTela($this->gerente, ['situacao' => 'revisao_interna,aguardando_documentacao'])
        ->call('iniciarMassa')
        ->set('massaServico', 'fgts')
        ->call('marcarTodasMassa')
        ->assertSet('massaSelecionadas', [
            (string) ($this->reg)($this->beta, 'fgts')->id,
            (string) ($this->reg)($this->gama, 'fgts')->id,
        ]);
});

it('colaborador com várias situações não vê nem conta empresa de outra carteira', function () {
    $ana = User::factory()->create(['nome' => 'Ana']);
    $bruno = User::factory()->create(['nome' => 'Bruno']);
    DB::table('empresas')->where('id', $this->alfa->id)->update(['analista_id' => $ana->id]);
    DB::table('empresas')->whereIn('id', [$this->beta->id, $this->gama->id])->update(['analista_id' => $bruno->id]);
    // Uma vencida também na carteira do Bruno (FGTS da BETA está em revisão; a INSS fica vencida).
    DB::table('registros')->where('id', ($this->reg)($this->beta, 'inss')->id)->update(['prazo' => '2026-11-20']);

    fsTela($ana, ['situacao' => 'em_atraso,revisao_interna'])
        ->assertSet('situacao', 'em_atraso,revisao_interna')
        ->assertSee('ALFA COMERCIO LTDA')->assertDontSee('BETA SERVICOS LTDA')->assertDontSee('GAMA INDUSTRIA LTDA')
        ->assertSee('1 empresa(s)')
        ->assertViewHas('totais', fn ($t) => $t['em_atraso'] === 1 && ($t['revisao_interna'] ?? 0) === 0);

    // O gerente vê as duas carteiras com o mesmo filtro.
    fsTela($this->gerente, ['situacao' => 'em_atraso,revisao_interna'])
        ->assertSee(['ALFA COMERCIO LTDA', 'BETA SERVICOS LTDA'])
        ->assertViewHas('totais', fn ($t) => $t['em_atraso'] === 2 && $t['revisao_interna'] === 1);
});
