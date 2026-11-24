<?php

use App\Models\Empresa;
use Database\Seeders\ServicosSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(ServicosSeeder::class);

    $this->empresa = Empresa::create([
        'codigo' => '1', 'razao_social' => 'EMPRESA TESTE', 'tipo_folha' => 'variavel', 'inicio_competencia' => '2026-11-01',
    ]);
    $this->competenciaId = DB::table('competencias')->insertGetId(['referencia' => '2026-11-01']);
});

function novoRegistro(array $campos): int
{
    return DB::table('registros')->insertGetId($campos + [
        'competencia_id' => test()->competenciaId,
        'empresa_id' => test()->empresa->id,
        'servico_codigo' => 'fgts',
        'tipo_folha' => 'variavel',
    ]);
}

it('view calcula em_atraso e nunca para status final', function () {
    $vencido = novoRegistro(['servico_codigo' => 'folha', 'prazo' => '2000-01-03']);
    $futuro = novoRegistro(['servico_codigo' => 'fgts', 'prazo' => '2999-01-04']);
    $suspenso = novoRegistro(['servico_codigo' => 'inss', 'prazo' => '2000-01-03', 'status' => 'suspensa']);

    $situacao = DB::table('v_registros_situacao')->pluck('situacao', 'id');

    expect($situacao[$vencido])->toBe('em_atraso')
        ->and($situacao[$futuro])->toBe('pendente')
        ->and($situacao[$suspenso])->toBe('suspensa');
});

it('não deixa concluir sem entrega confirmada e data de conclusão', function () {
    novoRegistro(['status' => 'concluida', 'entrega_confirmada' => false, 'data_conclusao' => '2026-12-10']);
})->throws(QueryException::class, 'registros_concluida_check');

it('aceita concluir com entrega confirmada e data', function () {
    $id = novoRegistro(['status' => 'concluida', 'entrega_confirmada' => true, 'data_conclusao' => '2026-12-10']);

    expect(DB::table('registros')->find($id)->status)->toBe('concluida');
});

it('aguardando documentação exige pendência', function () {
    novoRegistro(['status' => 'aguardando_documentacao', 'pendencias' => '  ']);
})->throws(QueryException::class, 'registros_aguardando_doc_check');

it('um único registro por empresa × serviço × competência', function () {
    novoRegistro([]);
    novoRegistro([]);
})->throws(QueryException::class, 'unique');

it('competência sempre no dia 1', function () {
    DB::table('competencias')->insert(['referencia' => '2026-12-15']);
})->throws(QueryException::class, 'competencias_referencia_dia_1_check');

it('conexão usa o fuso de São Paulo', function () {
    expect(DB::selectOne('show timezone')->TimeZone)->toBe('America/Sao_Paulo');
});

it('empresa: início e saída no dia 1 e saída depois do início', function (array $campos, string $constraint) {
    expect(fn () => Empresa::create($campos + ['codigo' => '2', 'razao_social' => 'X', 'tipo_folha' => 'fixa', 'inicio_competencia' => '2026-11-01']))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'início fora do dia 1' => [['inicio_competencia' => '2026-11-15'], 'empresas_inicio_dia_1_check'],
    'saída fora do dia 1' => [['saida_competencia' => '2026-12-10'], 'empresas_saida_dia_1_check'],
    'saída antes do início' => [['saida_competencia' => '2026-10-01'], 'empresas_saida_apos_inicio_check'],
]);

it('etapa geral (tipo de folha nulo) não pode repetir', function () {
    DB::table('servico_etapas')->insert(['servico_codigo' => 'folha', 'tipo_folha' => null, 'ordem' => 1, 'descricao' => 'Duplicada']);
})->throws(QueryException::class, 'servico_etapas_unica');

function novaSolicitacao(array $campos): void
{
    DB::table('solicitacoes')->insert($campos + ['tipo' => 'ferias', 'canal' => 'email', 'recebida_em' => '2026-11-19']);
}

it('solicitação aguardando documentação exige o que está pendente', function () {
    novaSolicitacao(['status' => 'aguardando_documentacao', 'documentacao_completa' => false]);
})->throws(QueryException::class, 'solicitacoes_aguardando_doc_check');

it('solicitação com documentação incompleta não tem prazo', function () {
    novaSolicitacao(['documentacao_completa' => false, 'documentacao_pendente' => 'RG', 'prazo' => '2026-11-23']);
})->throws(QueryException::class, 'solicitacoes_sem_prazo_doc_incompleta_check');

it('conferência Acessórias: competência dia 1, manual exige quem disparou e conclusão exige data', function (array $campos, string $constraint) {
    expect(fn () => DB::table('acessorias_sincronizacoes')->insert($campos + ['competencia' => '2026-11-01', 'origem' => 'agendada']))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'competência fora do dia 1' => [['competencia' => '2026-11-15'], 'acessorias_sincronizacoes_competencia_dia_1_check'],
    'manual sem disparada_por' => [['origem' => 'manual'], 'acessorias_sincronizacoes_manual_check'],
    'concluída sem concluida_em' => [['situacao' => 'concluida'], 'acessorias_sincronizacoes_conclusao_check'],
]);

it('conferência Acessórias: no máximo uma sincronização em andamento por competência', function () {
    DB::table('acessorias_sincronizacoes')->insert(['competencia' => '2026-11-01', 'origem' => 'agendada']);
    DB::table('acessorias_sincronizacoes')->insert(['competencia' => '2026-11-01', 'origem' => 'agendada']);
})->throws(QueryException::class, 'acessorias_sincronizacoes_uma_em_andamento');

it('conferência Acessórias: aceita mais de uma entrega para a mesma chave (tela mostra verificar)', function () {
    $sync = DB::table('acessorias_sincronizacoes')->insertGetId(['competencia' => '2026-11-01', 'origem' => 'agendada']);
    $entrega = [
        'competencia' => '2026-11-01', 'empresa_id' => $this->empresa->id, 'servico_codigo' => 'fgts', 'obrigacao' => 'GUIA FGTS',
        'status_acs' => 'Pendente', 'sincronizacao_id' => $sync, 'consultado_em' => now(),
    ];
    DB::table('acessorias_entregas')->insert([$entrega, $entrega]);

    expect(DB::table('acessorias_entregas')->count())->toBe(2);
});
