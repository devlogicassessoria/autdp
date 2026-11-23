<?php

use App\Domain\Competencias\AbrirCompetencia;
use App\Domain\Competencias\FecharCompetencia;
use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\RotinaException;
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

beforeEach(function () {
    $this->seed([ServicosSeeder::class, FeriadosSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->analista = User::factory()->create(['nome' => 'Ana']);
    $this->outro = User::factory()->create(['nome' => 'Bruno']);
    $this->empresa = Empresa::factory()->create(['analista_id' => $this->analista->id]);
    DB::table('dp.empresa_servico_excecoes')->insert(['empresa_id' => $this->empresa->id, 'servico_codigo' => 'dctf', 'motivo' => 'teste']);
    $this->competencia = app(AbrirCompetencia::class)->executar('2026-11', $this->gerente, '2026-11-23');
});

function registroDe(string $servico): Registro
{
    return Registro::query()->where('servico_codigo', $servico)->sole();
}

/**
 * Salva a atividade partindo do estado atual (como a tela faz) e sobrescrevendo $dados.
 *
 * @param  array<string, mixed>  $dados
 */
function salvarRegistro(Registro $r, User $u, array $dados = []): bool
{
    $r->refresh();

    return app(AtualizarRegistro::class)->executar($r->id, $u, new AlteracaoRegistro(...$dados + [
        'versao' => AtualizarRegistro::versao($r->id),
        'status' => $r->status,
        'pendencias' => $r->pendencias,
        'observacoes' => $r->observacoes,
        'responsavelId' => $r->responsavel_id,
    ]), '2026-11-23');
}

function marcarEntrega(Registro $r, User $u): void
{
    $etapa = DB::table('dp.registro_etapas as re')->join('dp.servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.indica_entrega', true)->value('re.etapa_id');
    app(MarcarEtapa::class)->executar($r->id, $etapa, true, $u);
}

function historicoDe(Registro $r, string $acao): ?Historico
{
    return Historico::query()->where('entidade', 'registro')->where('entidade_id', $r->id)->where('acao', $acao)->latest('id')->first();
}

it('em andamento grava a data de início e o histórico de status', function () {
    $r = registroDe('folha');
    expect(salvarRegistro($r, $this->analista, ['status' => 'em_andamento']))->toBeTrue();

    $r->refresh();
    expect($r->status)->toBe('em_andamento')
        ->and($r->data_inicio->format('Y-m-d'))->toBe('2026-11-23')
        ->and($r->atualizado_por)->toBe($this->analista->id);
    expect(historicoDe($r, 'status'))
        ->valor_anterior->toBe(['status' => 'pendente'])
        ->valor_novo->toEqual(['status' => 'em_andamento', 'data_inicio' => '2026-11-23'])
        ->usuario_id->toBe($this->analista->id);
});

it('voltar para em andamento não troca a data de início já gravada', function () {
    $r = registroDe('folha');
    salvarRegistro($r, $this->analista, ['status' => 'em_andamento']);
    $this->travelTo('2026-11-25 10:00:00');
    salvarRegistro($r, $this->analista, ['status' => 'pendente']);
    salvarRegistro($r, $this->analista, ['status' => 'em_andamento']);

    expect($r->fresh()->data_inicio->format('Y-m-d'))->toBe('2026-11-23');
});

it('aguardando documentação exige pendências', function () {
    $r = registroDe('folha');
    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'aguardando_documentacao', 'pendencias' => '  ']))
        ->toThrow(RotinaException::class, 'descreva em Pendências');

    salvarRegistro($r, $this->analista, ['status' => 'aguardando_documentacao', 'pendencias' => 'Faltam as horas extras de outubro']);
    expect($r->fresh())->status->toBe('aguardando_documentacao')->pendencias->toBe('Faltam as horas extras de outubro');

    // Apagar a pendência sem sair do status também é recusado.
    expect(fn () => salvarRegistro($r, $this->analista, ['pendencias' => '']))->toThrow(RotinaException::class, 'descreva em Pendências');
});

it('concluir exige confirmação de entrega e data válida', function (array $dados, string $erro) {
    $r = registroDe('fgts');
    marcarEntrega($r, $this->analista);

    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'concluida'] + $dados))
        ->toThrow(RotinaException::class, $erro);
    expect($r->fresh()->status)->toBe('pendente');
})->with([
    'sem confirmação' => [['dataConclusao' => '2026-11-23'], 'confirme que a entrega'],
    'sem data' => [['entregaConfirmada' => true], 'Informe a data de conclusão'],
    'data futura' => [['entregaConfirmada' => true, 'dataConclusao' => '2026-11-24'], 'não pode ser futura'],
    'antes da competência' => [['entregaConfirmada' => true, 'dataConclusao' => '2026-10-31'], 'anterior ao início da competência'],
    'data inexistente' => [['entregaConfirmada' => true, 'dataConclusao' => '2026-11-31'], 'Data de conclusão inválida'],
]);

it('colaborador conclui com a etapa de entrega marcada', function () {
    $r = registroDe('fgts');
    marcarEntrega($r, $this->analista);
    salvarRegistro($r, $this->analista, ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-20']);

    $r->refresh();
    expect($r->status)->toBe('concluida')
        ->and($r->entrega_confirmada)->toBeTrue()
        ->and($r->data_conclusao->format('Y-m-d'))->toBe('2026-11-20');
    expect(historicoDe($r, 'status')->valor_novo)
        ->toEqual(['status' => 'concluida', 'data_conclusao' => '2026-11-20', 'entrega_confirmada' => true]);
});

it('colaborador não conclui sem a etapa de entrega, nem confirmando de novo', function () {
    $r = registroDe('folha');
    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'concluida', 'entregaConfirmada' => true,
        'dataConclusao' => '2026-11-23', 'semEtapaEntrega' => true]))
        ->toThrow(RotinaException::class, 'Marque a etapa “Enviada ao cliente” antes de concluir');
    expect($r->fresh()->status)->toBe('pendente');
});

it('gerente conclui sem a etapa de entrega só com a segunda confirmação', function () {
    $r = registroDe('inss');
    $dados = ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-23'];

    expect(fn () => salvarRegistro($r, $this->gerente, $dados))
        ->toThrow(RotinaException::class, 'Confirme para concluir mesmo assim');

    salvarRegistro($r, $this->gerente, $dados + ['semEtapaEntrega' => true]);
    expect($r->fresh()->status)->toBe('concluida');
    expect(historicoDe($r, 'status')->valor_novo['sem_etapa_entrega'])->toBe('Enviado ao cliente');
});

it('desfazer conclusão: só gerente, com motivo, e limpa entrega e data', function () {
    $r = registroDe('fgts');
    marcarEntrega($r, $this->analista);
    salvarRegistro($r, $this->analista, ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-23']);

    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'em_andamento', 'motivo' => 'Guia errada']))
        ->toThrow(RotinaException::class, 'só a gerência pode desfazer');
    expect(fn () => salvarRegistro($r, $this->gerente, ['status' => 'em_andamento']))
        ->toThrow(RotinaException::class, 'Informe o motivo para desfazer');

    salvarRegistro($r, $this->gerente, ['status' => 'em_andamento', 'motivo' => 'Guia emitida com valor errado']);
    $r->refresh();
    expect($r->status)->toBe('em_andamento')->and($r->entrega_confirmada)->toBeFalse()->and($r->data_conclusao)->toBeNull();
    expect(historicoDe($r, 'status'))
        ->valor_anterior->toEqual(['status' => 'concluida', 'data_conclusao' => '2026-11-23'])
        ->valor_novo->toMatchArray(['status' => 'em_andamento', 'motivo' => 'Guia emitida com valor errado']);
});

it('colaborador não mexe nas etapas de atividade concluída; gerente mexe', function () {
    $r = registroDe('fgts');
    marcarEntrega($r, $this->analista);
    salvarRegistro($r, $this->analista, ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-23']);
    $etapa = DB::table('dp.registro_etapas')->where('registro_id', $r->id)->where('concluida', false)->value('etapa_id');

    expect(fn () => app(MarcarEtapa::class)->executar($r->id, $etapa, true, $this->analista))
        ->toThrow(RotinaException::class, 'só a gerência altera as etapas');
    expect(app(MarcarEtapa::class)->executar($r->id, $etapa, true, $this->gerente))->toBeTrue();
});

it('não aplicável: só gerente e com motivo', function () {
    $r = registroDe('inss');
    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'nao_aplicavel', 'motivo' => 'Sem funcionários']))
        ->toThrow(RotinaException::class, 'Só a gerência altera a aplicabilidade');
    expect(fn () => salvarRegistro($r, $this->gerente, ['status' => 'nao_aplicavel']))
        ->toThrow(RotinaException::class, 'Informe o motivo');

    salvarRegistro($r, $this->gerente, ['status' => 'nao_aplicavel', 'motivo' => 'Sem funcionários no mês']);
    expect($r->fresh())->status->toBe('nao_aplicavel')->prazo->toBeNull()->prazo_base->toBeNull();
    expect(historicoDe($r, 'status'))
        ->valor_anterior->toEqual(['status' => 'pendente', 'prazo' => '2026-12-14'])
        ->valor_novo->toEqual(['status' => 'nao_aplicavel', 'motivo' => 'Sem funcionários no mês']);
});

it('gerente torna aplicável um serviço com exceção: calcula prazo e cria etapas', function () {
    $r = registroDe('dctf');
    expect($r->status)->toBe('nao_aplicavel')->and($r->prazo)->toBeNull();

    salvarRegistro($r, $this->gerente, ['status' => 'pendente', 'motivo' => 'Empresa voltou a transmitir pela Logic']);
    $r->refresh();
    expect($r->status)->toBe('pendente')
        ->and($r->prazo_base->format('Y-m-d'))->toBe('2026-12-20')
        ->and($r->prazo->format('Y-m-d'))->toBe('2026-12-21');
    expect(DB::table('dp.registro_etapas')->where('registro_id', $r->id)->count())->toBe(2);
});

it('não torna aplicável o que o tipo de folha não prevê', function () {
    $prolabore = Empresa::factory()->tipo('prolabore')->create();
    app(GeradorRegistros::class)->gerar($this->competencia, [$prolabore->id]);
    $r = Registro::query()->where('empresa_id', $prolabore->id)->where('servico_codigo', 'fgts')->sole();

    expect(fn () => salvarRegistro($r, $this->gerente, ['status' => 'pendente', 'motivo' => 'Tentativa']))
        ->toThrow(RotinaException::class, 'Pelo tipo de folha (prolabore)');
    expect($r->fresh()->status)->toBe('nao_aplicavel');
});

it('suspensa exige motivo', function () {
    $r = registroDe('folha');
    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'suspensa']))->toThrow(RotinaException::class, 'motivo da suspensão');

    salvarRegistro($r, $this->analista, ['status' => 'suspensa', 'motivo' => 'Cliente pediu para segurar a folha']);
    expect(historicoDe($r, 'status')->valor_novo)->toEqual(['status' => 'suspensa', 'motivo' => 'Cliente pediu para segurar a folha']);
});

it('trocar responsável: só gerente, com histórico, e só para usuário ativo que edita', function () {
    $r = registroDe('folha');
    expect(fn () => salvarRegistro($r, $this->analista, ['responsavelId' => $this->outro->id]))
        ->toThrow(RotinaException::class, 'Só a gerência troca o responsável');

    $inativo = User::factory()->inativo()->create();
    $visualizador = User::factory()->visualizador()->create();
    foreach ([$inativo, $visualizador] as $invalido) {
        expect(fn () => salvarRegistro($r, $this->gerente, ['responsavelId' => $invalido->id]))
            ->toThrow(RotinaException::class, 'Responsável inválido');
    }

    salvarRegistro($r, $this->gerente, ['responsavelId' => $this->outro->id]);
    expect($r->fresh()->responsavel_id)->toBe($this->outro->id);
    expect(historicoDe($r, 'responsavel'))
        ->valor_anterior->toEqual(['responsavel_id' => $this->analista->id, 'nome' => 'Ana'])
        ->valor_novo->toEqual(['responsavel_id' => $this->outro->id, 'nome' => 'Bruno']);
});

it('anotações ficam no histórico; salvar sem mudança não grava nada', function () {
    $r = registroDe('folha');
    salvarRegistro($r, $this->analista, ['observacoes' => 'Cliente envia variáveis por e-mail']);
    expect(historicoDe($r, 'anotacoes'))->valor_anterior->toBeNull()->valor_novo->toBe(['campos' => ['observacoes']]);

    $antes = Historico::count();
    expect(salvarRegistro($r, $this->analista))->toBeFalse();
    expect(Historico::count())->toBe($antes);
});

it('recusa senhas, logins e CID nos textos livres', function (string $texto) {
    $r = registroDe('folha');
    expect(fn () => salvarRegistro($r, $this->analista, ['observacoes' => $texto]))->toThrow(RotinaException::class, 'LGPD');
    expect($r->fresh()->observacoes)->toBeNull();
})->with([
    'Senha do eSocial: abc123',
    'login: empresa01 no portal',
    'Afastado com atestado CID F32',
    'CID-10 M54.5 — afastamento',
]);

it('aceita textos comuns do DP', function (string $texto) {
    $r = registroDe('folha');
    salvarRegistro($r, $this->analista, ['observacoes' => $texto]);
    expect($r->fresh()->observacoes)->toBe($texto);
})->with([
    'Usuário do cliente vai mandar as horas extras',
    'Funcionário afastado de 10/11 a 20/11 (atestado)',
    'Ponto via sistema do cliente',
]);

it('recusa gravar versão desatualizada (edição simultânea)', function () {
    $r = registroDe('folha');
    $versao = AtualizarRegistro::versao($r->id);
    salvarRegistro($r, $this->gerente, ['observacoes' => 'Alteração da gerente']);

    expect(fn () => app(AtualizarRegistro::class)->executar($r->id, $this->analista,
        new AlteracaoRegistro(versao: $versao, status: 'em_andamento', responsavelId: $this->analista->id), '2026-11-23'))
        ->toThrow(RotinaException::class, 'alterada por outra pessoa');
    expect($r->fresh())->status->toBe('pendente')->observacoes->toBe('Alteração da gerente');
});

it('visualizador não grava nada', function () {
    $r = registroDe('folha');
    $v = User::factory()->visualizador()->create();
    salvarRegistro($r, $v, ['status' => 'em_andamento']);
})->throws(AuthorizationException::class);

it('competência fechada: ninguém edita atividade nem etapa', function () {
    $r = registroDe('folha');
    app(FecharCompetencia::class)->executar(Competencia::sole(), $this->gerente, true);
    $etapa = DB::table('dp.registro_etapas')->where('registro_id', $r->id)->value('etapa_id');

    expect(fn () => salvarRegistro($r, $this->gerente, ['status' => 'em_andamento']))->toThrow(AuthorizationException::class);
    expect(fn () => app(MarcarEtapa::class)->executar($r->id, $etapa, true, $this->gerente))->toThrow(AuthorizationException::class);
});

it('marcar etapa grava quem e quando, e o histórico; repetir não duplica', function () {
    $r = registroDe('folha');
    $etapa = DB::table('dp.registro_etapas as re')->join('dp.servico_etapas as se', 'se.id', '=', 're.etapa_id')
        ->where('re.registro_id', $r->id)->where('se.ordem', 1)->value('re.etapa_id');

    expect(app(MarcarEtapa::class)->executar($r->id, $etapa, true, $this->analista))->toBeTrue();
    expect(app(MarcarEtapa::class)->executar($r->id, $etapa, true, $this->analista))->toBeFalse();

    $linha = DB::table('dp.registro_etapas')->where('registro_id', $r->id)->where('etapa_id', $etapa)->first();
    expect($linha->concluida)->toBeTrue()->and($linha->concluida_por)->toBe($this->analista->id)->and($linha->concluida_em)->not->toBeNull();
    expect(historicoDe($r, 'etapa')->valor_novo)->toEqual(['etapa_id' => $etapa, 'descricao' => 'Informações recebidas', 'concluida' => true]);

    app(MarcarEtapa::class)->executar($r->id, $etapa, false, $this->analista);
    $linha = DB::table('dp.registro_etapas')->where('registro_id', $r->id)->where('etapa_id', $etapa)->first();
    expect($linha->concluida)->toBeFalse()->and($linha->concluida_por)->toBeNull()->and($linha->concluida_em)->toBeNull();
    expect(Historico::query()->where('entidade_id', $r->id)->where('acao', 'etapa')->count())->toBe(2);
});

it('não marca etapa de outro serviço', function () {
    $folha = registroDe('folha');
    $etapaFgts = DB::table('dp.registro_etapas')->where('registro_id', registroDe('fgts')->id)->value('etapa_id');

    app(MarcarEtapa::class)->executar($folha->id, $etapaFgts, true, $this->analista);
})->throws(RotinaException::class, 'Etapa não encontrada');

it('de "não aplicável" direto para concluída também exige a etapa de entrega', function () {
    $r = registroDe('dctf');
    $dados = ['status' => 'concluida', 'motivo' => 'Transmitida pela Logic neste mês', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-23'];

    expect(fn () => salvarRegistro($r, $this->gerente, $dados))->toThrow(RotinaException::class, 'Confirme para concluir mesmo assim');
    expect($r->fresh()->status)->toBe('nao_aplicavel');
    expect(DB::table('dp.registro_etapas')->where('registro_id', $r->id)->count())->toBe(0); // rollback desfaz as etapas
});

it('apagar texto sensível antigo não o copia para o histórico', function () {
    $r = registroDe('folha');
    DB::table('dp.registros')->where('id', $r->id)->update(['observacoes' => 'pw eCAC 1234', 'pendencias' => 'Senha do portal: x']);

    salvarRegistro($r, $this->analista, ['observacoes' => '', 'pendencias' => '']);
    expect($r->fresh())->observacoes->toBeNull()->pendencias->toBeNull();
    expect(DB::table('dp.historico')->where('entidade_id', $r->id)->get()->map(fn ($h) => $h->valor_anterior.$h->valor_novo)->implode(' '))
        ->not->toContain('1234')->not->toContain('Senha');
});

it('recusa credencial e CID também em pendências e motivo', function () {
    $r = registroDe('folha');
    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'aguardando_documentacao', 'pendencias' => 'Mandar senha do eSocial']))
        ->toThrow(RotinaException::class, 'Pendências: não registre senhas');
    expect(fn () => salvarRegistro($r, $this->analista, ['status' => 'suspensa', 'motivo' => 'Afastamento CID F32']))
        ->toThrow(RotinaException::class, 'Motivo: não registre dados de saúde');
});

it('ninguém marca etapa de atividade não aplicável', function (string $quem) {
    $r = registroDe('folha');
    salvarRegistro($r, $this->gerente, ['status' => 'nao_aplicavel', 'motivo' => 'Sem folha no mês']);
    $etapa = DB::table('dp.registro_etapas')->where('registro_id', $r->id)->value('etapa_id');

    expect(fn () => app(MarcarEtapa::class)->executar($r->id, $etapa, true, $this->{$quem}))
        ->toThrow(RotinaException::class, 'Atividade não aplicável');
})->with(['analista', 'gerente']);
