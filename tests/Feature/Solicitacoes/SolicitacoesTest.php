<?php

use App\Domain\Solicitacoes\AlteracaoSolicitacao;
use App\Domain\Solicitacoes\AtualizarSolicitacao;
use App\Domain\Solicitacoes\CriarSolicitacao;
use App\Domain\Solicitacoes\MarcarEtapaSolicitacao;
use App\Domain\Solicitacoes\NovaSolicitacao;
use App\Domain\Solicitacoes\SolicitacaoException;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Solicitacao;
use App\Models\User;
use Database\Seeders\FeriadosSeeder;
use Database\Seeders\SolicitacaoEtapasSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed([FeriadosSeeder::class, SolicitacaoEtapasSeeder::class]);
    $this->travelTo('2026-11-23 10:00:00');
    $this->gerente = User::factory()->gerente()->create(['nome' => 'Gerente']);
    $this->ana = User::factory()->create(['nome' => 'Ana']);
    $this->rita = User::factory()->create(['nome' => 'Rita']);
    $this->empresa = Empresa::factory()->create(['analista_id' => $this->ana->id, 'resp_rescisao_id' => $this->rita->id]);
});

function criar(User $u, array $dados = []): Solicitacao
{
    return app(CriarSolicitacao::class)->executar(new NovaSolicitacao(...$dados + [
        'tipo' => 'ferias',
        'empresaId' => test()->empresa->id,
        'funcionarioNome' => 'Fulano de Tal',
        'canal' => 'onvio',
        'recebidaEm' => '2026-11-19',
    ]), $u, '2026-11-23');
}

/** Salva a partir do estado atual (como a tela), sobrescrevendo $dados. */
function editar(Solicitacao $s, User $u, array $dados = [], string $hoje = '2026-11-23'): bool
{
    $s->refresh();

    return app(AtualizarSolicitacao::class)->executar($s->id, $u, new AlteracaoSolicitacao(...$dados + [
        'versao' => AtualizarSolicitacao::versao($s->id),
        'status' => $s->status,
        'funcionarioNome' => $s->funcionario_nome,
        'canal' => $s->canal,
        'titulo' => $s->titulo,
        'observacoes' => $s->observacoes,
        'documentacaoPendente' => $s->documentacao_pendente,
        'documentacaoCompletaEm' => $s->documentacao_completa_em?->format('Y-m-d'),
        'responsavelId' => $s->responsavel_id,
    ]), $hoje);
}

function marcarEntregaSolicitacao(Solicitacao $s, User $u): void
{
    $ordem = DB::table('dp.solicitacao_etapas')->where('solicitacao_id', $s->id)->where('indica_entrega', true)->value('ordem');
    app(MarcarEtapaSolicitacao::class)->executar($s->id, $ordem, true, $u);
}

it('cria com prazo no 1º dia útil após o recebimento (casos da §8)', function (string $recebida, string $prazo) {
    expect(criar($this->ana, ['recebidaEm' => $recebida])->prazo->format('Y-m-d'))->toBe($prazo);
})->with([
    ['2026-11-19', '2026-11-23'],   // 20/11 feriado + fim de semana
    ['2026-11-20', '2026-11-23'],
]);

it('copia as etapas do tipo, com a etapa de entrega marcada no modelo', function (string $tipo, int $total, string $entrega) {
    $s = criar($this->ana, ['tipo' => $tipo]);
    $etapas = DB::table('dp.solicitacao_etapas')->where('solicitacao_id', $s->id)->orderBy('ordem')->get();

    expect($etapas)->toHaveCount($total)
        ->and($etapas->where('indica_entrega', true)->pluck('descricao')->all())->toBe([$entrega]);
})->with([
    ['admissao', 4, 'Enviado ao cliente'],
    ['ferias', 4, 'Enviado ao cliente'],
    ['rescisao', 9, 'Documentos enviados ao cliente'],
    ['decimo_terceiro', 3, 'Enviado ao cliente'],
    ['afastamento', 3, 'Enviado ao cliente'],
    ['rubricas', 3, 'Enviado ao cliente'],
    ['outra', 1, 'Enviado ao cliente'],
]);

it('responsável padrão: rescisão → responsável de rescisões; demais → analista', function () {
    expect(criar($this->ana, ['tipo' => 'rescisao'])->responsavel_id)->toBe($this->rita->id)
        ->and(criar($this->ana, ['tipo' => 'admissao'])->responsavel_id)->toBe($this->ana->id);

    $semResc = Empresa::factory()->create(['analista_id' => $this->ana->id]);
    expect(criar($this->ana, ['tipo' => 'rescisao', 'empresaId' => $semResc->id])->responsavel_id)->toBe($this->ana->id);
});

it('quem lança escolhe outro responsável na criação; depois só a gerência troca', function () {
    $s = criar($this->ana, ['responsavelId' => $this->rita->id]);
    expect($s->responsavel_id)->toBe($this->rita->id);

    expect(fn () => editar($s, $this->ana, ['responsavelId' => $this->ana->id]))->toThrow(SolicitacaoException::class, 'Só a gerência troca o responsável');
    editar($s, $this->gerente, ['responsavelId' => $this->ana->id]);
    expect($s->fresh()->responsavel_id)->toBe($this->ana->id);
    expect(Historico::where(['entidade' => 'solicitacao', 'entidade_id' => $s->id, 'acao' => 'responsavel'])->sole()->valor_novo)
        ->toEqual(['responsavel_id' => $this->ana->id, 'nome' => 'Ana']);

    expect(fn () => criar($this->ana, ['responsavelId' => User::factory()->inativo()->create()->id]))
        ->toThrow(SolicitacaoException::class, 'Responsável inválido');
});

it('documentação incompleta: sem prazo e aguardando; ao completar, prazo conta da data completa', function () {
    expect(fn () => criar($this->ana, ['documentacaoCompleta' => false]))->toThrow(SolicitacaoException::class, 'o que falta da documentação');

    $s = criar($this->ana, ['documentacaoCompleta' => false, 'documentacaoPendente' => 'Aviso de férias assinado']);
    expect($s)->status->toBe('aguardando_documentacao')->prazo->toBeNull();

    // Não sai de "aguardando" sem informar quando ficou completa.
    expect(fn () => editar($s, $this->ana, ['status' => 'em_andamento']))->toThrow(SolicitacaoException::class, 'Documentação incompleta');

    editar($s, $this->ana, ['documentacaoCompletaEm' => '2026-12-24', 'status' => 'pendente'], hoje: '2026-12-24');
    expect($s->fresh())->prazo->format('Y-m-d')->toBe('2026-12-28')->status->toBe('pendente');   // caso da §8
    expect(Historico::where(['entidade_id' => $s->id, 'acao' => 'documentacao'])->sole()->valor_novo)
        ->toEqual(['documentacao_completa_em' => '2026-12-24', 'prazo' => '2026-12-28']);
});

it('data da documentação completa não pode ser antes do recebimento nem futura', function (string $data, string $erro) {
    $s = criar($this->ana, ['documentacaoCompleta' => false, 'documentacaoPendente' => 'Falta o atestado de saúde ocupacional']);
    expect(fn () => editar($s, $this->ana, ['documentacaoCompletaEm' => $data, 'status' => 'pendente']))->toThrow(SolicitacaoException::class, $erro);
})->with([
    ['2026-11-18', 'anterior ao recebimento'],
    ['2026-11-24', 'não pode ser futura'],
]);

it('concluir: confirmação, data, e etapa de entrega (colaborador) ou segunda confirmação (gerente)', function () {
    $s = criar($this->ana);
    $base = ['status' => 'concluida', 'dataConclusao' => '2026-11-23'];

    expect(fn () => editar($s, $this->ana, $base))->toThrow(SolicitacaoException::class, 'confirme que os documentos foram entregues');
    expect(fn () => editar($s, $this->ana, $base + ['entregaConfirmada' => true, 'semEtapaEntrega' => true]))
        ->toThrow(SolicitacaoException::class, 'Só a gerência conclui sem ela');
    expect(fn () => editar($s, $this->gerente, $base + ['entregaConfirmada' => true]))
        ->toThrow(SolicitacaoException::class, 'Confirme para concluir mesmo assim');
    expect(fn () => editar($s, $this->ana, ['status' => 'concluida', 'dataConclusao' => '2026-11-18', 'entregaConfirmada' => true]))
        ->toThrow(SolicitacaoException::class);

    marcarEntregaSolicitacao($s, $this->ana);
    editar($s, $this->ana, $base + ['entregaConfirmada' => true]);
    expect($s->fresh())->status->toBe('concluida')->entrega_confirmada->toBeTrue()->concluida_em->format('Y-m-d')->toBe('2026-11-23');
});

it('desfazer conclusão: só gerente, com motivo', function () {
    $s = criar($this->ana);
    marcarEntregaSolicitacao($s, $this->ana);
    editar($s, $this->ana, ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]);

    expect(fn () => editar($s, $this->ana, ['status' => 'em_andamento', 'motivo' => 'Recibo errado']))->toThrow(SolicitacaoException::class, 'só a gerência');
    expect(fn () => editar($s, $this->gerente, ['status' => 'em_andamento']))->toThrow(SolicitacaoException::class, 'Informe o motivo');
    editar($s, $this->gerente, ['status' => 'em_andamento', 'motivo' => 'Recibo com dias errados']);
    expect($s->fresh())->status->toBe('em_andamento')->concluida_em->toBeNull()->entrega_confirmada->toBeFalse();

    // Etapas de solicitação concluída: só gerente.
    marcarEntregaSolicitacao($s, $this->ana);
    editar($s, $this->ana, ['status' => 'concluida', 'dataConclusao' => '2026-11-23', 'entregaConfirmada' => true]);
    expect(fn () => app(MarcarEtapaSolicitacao::class)->executar($s->id, 1, true, $this->ana))->toThrow(SolicitacaoException::class, 'só a gerência');
});

it('cancelar lançamento errado = suspensa com motivo; nunca exclui; "não aplicável" não existe', function () {
    $s = criar($this->ana);
    expect(fn () => editar($s, $this->ana, ['status' => 'suspensa']))->toThrow(SolicitacaoException::class, 'motivo da suspensão ou cancelamento');
    expect(fn () => editar($s, $this->gerente, ['status' => 'nao_aplicavel', 'motivo' => 'x']))->toThrow(SolicitacaoException::class, 'Status inválido');

    editar($s, $this->ana, ['status' => 'suspensa', 'motivo' => 'Lançada em duplicidade']);
    expect(Solicitacao::count())->toBe(1);
    expect(Historico::where(['entidade_id' => $s->id, 'acao' => 'status'])->sole()->valor_novo)
        ->toEqual(['status' => 'suspensa', 'motivo' => 'Lançada em duplicidade']);
});

it('empresa e data de recebimento: só gerente; recebimento novo recalcula o prazo', function () {
    $s = criar($this->ana);
    $outra = Empresa::factory()->create();

    expect(fn () => editar($s, $this->ana, ['empresaId' => $outra->id]))->toThrow(SolicitacaoException::class, 'Só a gerência troca a empresa');
    expect(fn () => editar($s, $this->ana, ['recebidaEm' => '2026-11-20']))->toThrow(SolicitacaoException::class, 'Só a gerência altera a data de recebimento');

    editar($s, $this->gerente, ['empresaId' => $outra->id, 'recebidaEm' => '2026-11-23']);
    expect($s->fresh())->empresa_id->toBe($outra->id)->prazo->format('Y-m-d')->toBe('2026-11-24');
    expect(Historico::where(['entidade_id' => $s->id, 'acao' => 'cadastro'])->sole()->valor_novo['campos'])->toBe(['empresa_id', 'recebida_em']);
});

it('histórico não guarda nome do funcionário nem textos livres', function () {
    $s = criar($this->ana, ['funcionarioNome' => 'Maria Sigilosa', 'observacoes' => 'Obs reservada']);
    editar($s, $this->ana, ['funcionarioNome' => 'Maria Sigilosa Silva', 'observacoes' => 'Outra obs reservada']);

    $tudo = DB::table('dp.historico')->where('entidade', 'solicitacao')->get()->map(fn ($h) => $h->valor_anterior.$h->valor_novo)->implode(' ');
    expect($tudo)->not->toContain('Sigilosa')->not->toContain('reservada')->toContain('funcionario_nome');
});

it('recusa senhas e CID nos textos', function () {
    expect(fn () => criar($this->ana, ['tipo' => 'afastamento', 'observacoes' => 'CID M54 — 15 dias']))->toThrow(SolicitacaoException::class, 'LGPD');
    expect(fn () => criar($this->ana, ['titulo' => 'senha do portal 1234']))->toThrow(SolicitacaoException::class, 'LGPD');
});

it('validações da criação', function (array $dados, string $erro) {
    expect(fn () => criar($this->ana, $dados))->toThrow(SolicitacaoException::class, $erro);
})->with([
    'tipo' => [['tipo' => 'xyz'], 'Tipo de solicitação inválido'],
    'empresa inativa' => [['empresaId' => 0], 'empresa ativa'],
    'sem funcionário' => [['funcionarioNome' => '  '], 'nome do funcionário'],
    'canal' => [['canal' => 'fax'], 'Canal inválido'],
    'recebida futura' => [['recebidaEm' => '2026-11-24'], 'não pode ser futura'],
]);

it('visualizador não cria nem edita; versão desatualizada é recusada', function () {
    $v = User::factory()->visualizador()->create();
    expect(fn () => criar($v))->toThrow(AuthorizationException::class);

    $s = criar($this->ana);
    $versao = AtualizarSolicitacao::versao($s->id);
    expect(fn () => editar($s, $v, ['observacoes' => 'x']))->toThrow(AuthorizationException::class);

    editar($s, $this->gerente, ['observacoes' => 'Primeiro']);
    expect(fn () => app(AtualizarSolicitacao::class)->executar($s->id, $this->ana, new AlteracaoSolicitacao(
        versao: $versao, status: 'em_andamento', funcionarioNome: 'Fulano de Tal', canal: 'onvio', responsavelId: $this->ana->id,
    ), '2026-11-23'))->toThrow(SolicitacaoException::class, 'alterada por outra pessoa');
});

it('etapas: grava quem e quando, histórico, e recusa ordem inexistente', function () {
    $s = criar($this->ana);
    expect(app(MarcarEtapaSolicitacao::class)->executar($s->id, 1, true, $this->ana))->toBeTrue()
        ->and(app(MarcarEtapaSolicitacao::class)->executar($s->id, 1, true, $this->ana))->toBeFalse();
    $e = DB::table('dp.solicitacao_etapas')->where('solicitacao_id', $s->id)->where('ordem', 1)->first();
    expect($e->concluida_por)->toBe($this->ana->id)->and($e->concluida_em)->not->toBeNull();

    expect(fn () => app(MarcarEtapaSolicitacao::class)->executar($s->id, 99, true, $this->ana))->toThrow(SolicitacaoException::class, 'Etapa não encontrada');
});

it('data de documentação completa: depois de gravada, só a gerência corrige ou apaga', function () {
    $s = criar($this->ana, ['recebidaEm' => '2026-11-03', 'documentacaoCompleta' => false, 'documentacaoPendente' => 'Ficha de registro']);
    editar($s, $this->ana, ['documentacaoCompletaEm' => '2026-11-04']);
    expect($s->fresh())->status->toBe('pendente')->prazo->format('Y-m-d')->toBe('2026-11-05');   // domínio tira de "aguardando"

    expect(fn () => editar($s, $this->ana, ['documentacaoCompletaEm' => '2026-11-23']))->toThrow(SolicitacaoException::class, 'Só a gerência corrige');
    expect(fn () => editar($s, $this->ana, ['documentacaoCompletaEm' => null, 'status' => 'aguardando_documentacao']))->toThrow(SolicitacaoException::class, 'Só a gerência corrige');
    expect($s->fresh()->prazo->format('Y-m-d'))->toBe('2026-11-05');

    editar($s, $this->gerente, ['documentacaoCompletaEm' => '2026-11-06']);
    expect($s->fresh()->prazo->format('Y-m-d'))->toBe('2026-11-09');
});

it('concluída não muda documentação nem recebimento sem desfazer a conclusão', function () {
    $s = criar($this->ana, ['recebidaEm' => '2026-11-03', 'documentacaoCompleta' => false, 'documentacaoPendente' => 'Ficha de registro']);
    editar($s, $this->ana, ['documentacaoCompletaEm' => '2026-11-04']);
    marcarEntregaSolicitacao($s, $this->ana);
    expect(fn () => editar($s, $this->ana, ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-03']))
        ->toThrow(SolicitacaoException::class, 'anterior ao recebimento/documentação completa');
    editar($s, $this->ana, ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-10']);

    expect(fn () => editar($s, $this->gerente, ['documentacaoCompletaEm' => null]))->toThrow(SolicitacaoException::class, 'desfaça a conclusão');
    expect(fn () => editar($s, $this->gerente, ['recebidaEm' => '2026-11-04']))->toThrow(SolicitacaoException::class, 'desfaça a conclusão');
    expect($s->fresh())->status->toBe('concluida')->documentacao_completa_em->format('Y-m-d')->toBe('2026-11-04');
});

it('recebimento depois da conclusão é recusado com mensagem (sem erro de banco)', function () {
    $s = criar($this->ana, ['recebidaEm' => '2026-11-10']);
    marcarEntregaSolicitacao($s, $this->ana);
    editar($s, $this->ana, ['status' => 'concluida', 'entregaConfirmada' => true, 'dataConclusao' => '2026-11-12']);

    expect(fn () => editar($s, $this->gerente, ['recebidaEm' => '2026-11-20']))->toThrow(SolicitacaoException::class);
    expect($s->fresh()->recebida_em->format('Y-m-d'))->toBe('2026-11-10');
});

it('sem checklist cadastrado, não cria (a regra da etapa de entrega ficaria furada)', function () {
    DB::table('dp.solicitacao_modelo_etapas')->where('tipo', 'ferias')->delete();
    expect(fn () => criar($this->ana, ['tipo' => 'ferias']))->toThrow(SolicitacaoException::class, 'Checklist deste tipo não está cadastrado');
    expect(Solicitacao::count())->toBe(0);
});

it('banco recusa estados inválidos mesmo fora da aplicação', function (array $valores) {
    $s = criar($this->ana);
    expect(fn () => DB::transaction(fn () => DB::table('dp.solicitacoes')->where('id', $s->id)->update($valores)))
        ->toThrow(QueryException::class);
})->with([
    'não aplicável' => [['status' => 'nao_aplicavel']],
    'data de conclusão sem concluir' => [['concluida_em' => '2026-11-20']],
    'completa com data' => [['documentacao_completa_em' => '2026-11-20']],
    'concluída com doc incompleta' => [['status' => 'concluida', 'entrega_confirmada' => true, 'concluida_em' => '2026-11-20', 'documentacao_completa' => false, 'prazo' => null]],
]);

it('recebida em 24/12 vence em 28/12 pelo recebimento (§8)', function () {
    $s = app(CriarSolicitacao::class)->executar(new NovaSolicitacao('ferias', $this->empresa->id, 'Fulano', 'onvio', '2026-12-24'), $this->ana, '2026-12-24');
    expect($s->prazo->format('Y-m-d'))->toBe('2026-12-28');
});
