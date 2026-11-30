<?php

use App\Domain\Acessorias\AlertaConferencia;
use App\Domain\Acessorias\ClassificadorConferencia;
use App\Domain\Acessorias\ConsultaAcessorias;
use App\Domain\Acessorias\EntregaConferida;
use App\Domain\Acessorias\MotivoVerificar;
use App\Domain\Acessorias\RegistroDp;
use App\Domain\Acessorias\ResultadoConferencia;
use App\Domain\Acessorias\SituacaoConferencia;

const CONFERENCIA_HOJE = '2026-11-24';

/**
 * Atalho: classifica com o padrão de 5 dias. $acs: 'enviado' | 'nao_enviado' | 'dispensada' | 'sem' | status cru.
 */
function conferenciaClassificar(?RegistroDp $dp, string $acs, string $consulta = ConsultaAcessorias::OK): ?ResultadoConferencia
{
    $entregas = match ($acs) {
        'sem' => [],
        'enviado' => [new EntregaConferida('Ent. PzTéc', '2026-11-20', true)],
        'nao_enviado' => [new EntregaConferida('Pendente')],
        'dispensada' => [new EntregaConferida('Dispensada')],
        default => [new EntregaConferida($acs)],
    };

    return (new ClassificadorConferencia)->classificar($dp, $consulta, $entregas, CONFERENCIA_HOJE);
}

function conferenciaDp(string $status, bool $fechada = false): RegistroDp
{
    return new RegistroDp($status, $status === 'concluida' ? '2026-11-20' : null, null, $fechada);
}

it('classifica cada status do DP contra o Acessórias (regras 3 a 10)', function (string $status, string $acs, string $esperado) {
    $resultado = conferenciaClassificar(conferenciaDp($status), $acs);

    expect($resultado->situacao)->toBe($esperado)
        ->and($resultado->motivos)->toBe([]);
})->with([
    // concluida
    'concluída + enviado' => ['concluida', 'enviado', SituacaoConferencia::EM_DIA],
    'concluída + não enviado' => ['concluida', 'nao_enviado', SituacaoConferencia::CONCLUIDO_SEM_ENVIO],
    'concluída + dispensada' => ['concluida', 'dispensada', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'concluída + sem obrigação' => ['concluida', 'sem', SituacaoConferencia::CONCLUIDO_SEM_ENVIO],
    // pendente
    'pendente + enviado' => ['pendente', 'enviado', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'pendente + não enviado' => ['pendente', 'nao_enviado', SituacaoConferencia::ABERTO_NOS_DOIS],
    'pendente + dispensada' => ['pendente', 'dispensada', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'pendente + sem obrigação' => ['pendente', 'sem', SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS],
    // aguardando_documentacao
    'aguardando doc + enviado' => ['aguardando_documentacao', 'enviado', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'aguardando doc + não enviado' => ['aguardando_documentacao', 'nao_enviado', SituacaoConferencia::ABERTO_NOS_DOIS],
    'aguardando doc + dispensada' => ['aguardando_documentacao', 'dispensada', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'aguardando doc + sem obrigação' => ['aguardando_documentacao', 'sem', SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS],
    // em_andamento
    'em andamento + enviado' => ['em_andamento', 'enviado', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'em andamento + não enviado' => ['em_andamento', 'nao_enviado', SituacaoConferencia::ABERTO_NOS_DOIS],
    'em andamento + dispensada' => ['em_andamento', 'dispensada', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'em andamento + sem obrigação' => ['em_andamento', 'sem', SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS],
    // revisao_interna (30/11/2026): aberto no DP
    'revisão interna + enviado' => ['revisao_interna', 'enviado', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'revisão interna + não enviado' => ['revisao_interna', 'nao_enviado', SituacaoConferencia::ABERTO_NOS_DOIS],
    'revisão interna + dispensada' => ['revisao_interna', 'dispensada', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'revisão interna + sem obrigação' => ['revisao_interna', 'sem', SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS],
    // suspensa
    'suspensa + enviado' => ['suspensa', 'enviado', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'suspensa + não enviado' => ['suspensa', 'nao_enviado', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'suspensa + dispensada' => ['suspensa', 'dispensada', SituacaoConferencia::EM_DIA],
    'suspensa + sem obrigação' => ['suspensa', 'sem', SituacaoConferencia::EM_DIA],
    // nao_aplicavel
    'não aplicável + enviado' => ['nao_aplicavel', 'enviado', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'não aplicável + não enviado' => ['nao_aplicavel', 'nao_enviado', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'não aplicável + dispensada' => ['nao_aplicavel', 'dispensada', SituacaoConferencia::EM_DIA],
    'não aplicável + sem obrigação' => ['nao_aplicavel', 'sem', SituacaoConferencia::EM_DIA],
]);

it('lê todos os status conhecidos do Acessórias', function (string $statusAcs, ?string $enviadoEm, string $esperado) {
    $entregas = [new EntregaConferida($statusAcs, $enviadoEm, true)];

    expect((new ClassificadorConferencia)->classificar(conferenciaDp('pendente'), ConsultaAcessorias::OK, $entregas, CONFERENCIA_HOJE)->situacao)
        ->toBe($esperado);
})->with([
    'Ent. antecipada' => ['Ent. antecipada', '2026-11-10', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'Ent. PzTéc' => ['Ent. PzTéc', '2026-11-19', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'Ent. atrasada' => ['Ent. atrasada', '2026-11-23', SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'enviado sem data de envio' => ['Ent. PzTéc', null, SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP],
    'Pendente' => ['Pendente', null, SituacaoConferencia::ABERTO_NOS_DOIS],
    'Prazo técnico' => ['Prazo técnico', null, SituacaoConferencia::ABERTO_NOS_DOIS],
    'Atrasada!' => ['Atrasada!', null, SituacaoConferencia::ABERTO_NOS_DOIS],
    'Dispensada' => ['Dispensada', null, SituacaoConferencia::APLICABILIDADE_DIFERENTE],
    'espaços em volta' => ['  Pendente ', null, SituacaoConferencia::ABERTO_NOS_DOIS],
]);

it('sem registro no DP', function (string $acs, ?string $esperado) {
    expect(conferenciaClassificar(null, $acs)?->situacao)->toBe($esperado);
})->with([
    'sem entrega → sem linha' => ['sem', null],
    'enviado → fora da carteira' => ['enviado', SituacaoConferencia::FORA_DA_CARTEIRA],
    'não enviado → fora da carteira' => ['nao_enviado', SituacaoConferencia::FORA_DA_CARTEIRA],
    'dispensada → fora da carteira' => ['dispensada', SituacaoConferencia::FORA_DA_CARTEIRA],
]);

it('sem registro e sem entrega não gera linha, mesmo com erro na consulta', function (string $consulta) {
    expect((new ClassificadorConferencia)->classificar(null, $consulta, [], CONFERENCIA_HOJE))->toBeNull();
})->with(ConsultaAcessorias::TODAS);

it('cai em verificar (regra 1) com o motivo, antes de qualquer outra regra', function (?RegistroDp $dp, string $consulta, array $entregas, array $motivos) {
    $resultado = (new ClassificadorConferencia)->classificar($dp, $consulta, $entregas, CONFERENCIA_HOJE);

    expect($resultado->situacao)->toBe(SituacaoConferencia::VERIFICAR)
        ->and($resultado->motivos)->toBe($motivos)
        ->and($resultado->alertas)->toBe([]);
})->with([
    'cadastro sem documento, mesmo havendo entrega' => [
        new RegistroDp('concluida', '2026-11-20', RegistroDp::SEM_DOCUMENTO), ConsultaAcessorias::OK,
        [new EntregaConferida('Ent. PzTéc', '2026-11-20', true)], [MotivoVerificar::CADASTRO_SEM_DOCUMENTO],
    ],
    'cadastro sem documento e sem consulta' => [
        new RegistroDp('pendente', null, RegistroDp::SEM_DOCUMENTO), ConsultaAcessorias::NAO_CONSULTADA,
        [], [MotivoVerificar::CADASTRO_SEM_DOCUMENTO, MotivoVerificar::CONSULTA_NAO_CONSULTADA],
    ],
    'documento repetido' => [
        new RegistroDp('pendente', null, RegistroDp::DOCUMENTO_REPETIDO), ConsultaAcessorias::OK,
        [new EntregaConferida('Pendente')], [MotivoVerificar::CADASTRO_DOCUMENTO_REPETIDO],
    ],
    'consulta com erro' => [
        new RegistroDp('pendente'), ConsultaAcessorias::ERRO, [], [MotivoVerificar::CONSULTA_ERRO],
    ],
    'consulta com erro e DP não aplicável' => [
        new RegistroDp('nao_aplicavel'), ConsultaAcessorias::ERRO, [], [MotivoVerificar::CONSULTA_ERRO],
    ],
    'empresa não consultada' => [
        new RegistroDp('concluida', '2026-11-20'), ConsultaAcessorias::NAO_CONSULTADA, [], [MotivoVerificar::CONSULTA_NAO_CONSULTADA],
    ],
    'consulta sem dados, mas com entrega' => [
        new RegistroDp('pendente'), ConsultaAcessorias::SEM_DADOS, [new EntregaConferida('Pendente')], [MotivoVerificar::CONSULTA_INCOERENTE],
    ],
    'duas entregas para a mesma chave' => [
        new RegistroDp('concluida', '2026-11-20'), ConsultaAcessorias::OK,
        [new EntregaConferida('Ent. PzTéc', '2026-11-20', true), new EntregaConferida('Pendente')],
        [MotivoVerificar::ENTREGAS_MULTIPLAS],
    ],
    'duas entregas sem registro no DP' => [
        null, ConsultaAcessorias::OK,
        [new EntregaConferida('Pendente'), new EntregaConferida('Pendente')], [MotivoVerificar::ENTREGAS_MULTIPLAS],
    ],
    'status desconhecido' => [
        new RegistroDp('pendente'), ConsultaAcessorias::OK, [new EntregaConferida('Em revisão')], [MotivoVerificar::STATUS_ACS_DESCONHECIDO],
    ],
    'status desconhecido sem registro no DP (antes de fora da carteira)' => [
        null, ConsultaAcessorias::OK, [new EntregaConferida('Cancelada')], [MotivoVerificar::STATUS_ACS_DESCONHECIDO],
    ],
    'status em caixa diferente é desconhecido' => [
        new RegistroDp('pendente'), ConsultaAcessorias::OK, [new EntregaConferida('pendente')], [MotivoVerificar::STATUS_ACS_DESCONHECIDO],
    ],
    'data de envio com status de não enviada' => [
        new RegistroDp('pendente'), ConsultaAcessorias::OK, [new EntregaConferida('Pendente', '2026-11-20')], [MotivoVerificar::ENVIO_INCONSISTENTE],
    ],
    'data de envio com Dispensada' => [
        new RegistroDp('nao_aplicavel'), ConsultaAcessorias::OK, [new EntregaConferida('Dispensada', '2026-11-20')], [MotivoVerificar::ENVIO_INCONSISTENTE],
    ],
    'Atrasada! com data de envio não gera alerta, só verificar' => [
        new RegistroDp('pendente'), ConsultaAcessorias::OK, [new EntregaConferida('Atrasada!', '2026-11-20')], [MotivoVerificar::ENVIO_INCONSISTENTE],
    ],
]);

it('consulta "sem dados" sem entrega = sem a obrigação no Acessórias', function (string $status, string $esperado) {
    expect(conferenciaClassificar(conferenciaDp($status), 'sem', ConsultaAcessorias::SEM_DADOS)->situacao)->toBe($esperado);
})->with([
    'pendente' => ['pendente', SituacaoConferencia::SEM_OBRIGACAO_ACESSORIAS],
    'concluída' => ['concluida', SituacaoConferencia::CONCLUIDO_SEM_ENVIO],
    'não aplicável' => ['nao_aplicavel', SituacaoConferencia::EM_DIA],
]);

it('guia não lida só depois de N dias corridos do envio', function (string $enviadoEm, bool $lida, bool $alerta) {
    $entregas = [new EntregaConferida('Ent. PzTéc', $enviadoEm, $lida)];
    $resultado = (new ClassificadorConferencia)->classificar(conferenciaDp('pendente'), ConsultaAcessorias::OK, $entregas, CONFERENCIA_HOJE);

    expect($resultado->temAlerta(AlertaConferencia::GUIA_NAO_LIDA))->toBe($alerta)
        ->and($resultado->situacao)->toBe(SituacaoConferencia::ENVIADO_ACESSORIAS_ABERTO_DP);
})->with([
    'enviada hoje' => ['2026-11-24', false, false],
    '5 dias, no limite: não alerta' => ['2026-11-19', false, false],
    '6 dias: alerta' => ['2026-11-18', false, true],
    '30 dias: alerta' => ['2026-10-25', false, true],
    '6 dias mas lida: não alerta' => ['2026-11-18', true, false],
    'envio no futuro: não alerta' => ['2026-11-30', false, false],
]);

it('dias para guia não lida são configuráveis', function (int $dias, bool $alerta) {
    $entregas = [new EntregaConferida('Ent. antecipada', '2026-11-21', false)];
    $resultado = (new ClassificadorConferencia($dias))->classificar(conferenciaDp('pendente'), ConsultaAcessorias::OK, $entregas, CONFERENCIA_HOJE);

    expect($resultado->temAlerta(AlertaConferencia::GUIA_NAO_LIDA))->toBe($alerta);
})->with([
    '2 dias (3 desde o envio): alerta' => [2, true],
    '3 dias (3 desde o envio): não alerta' => [3, false],
]);

it('guia não lida coexiste com em dia e com fora da carteira', function (?RegistroDp $dp, string $situacao) {
    $entregas = [new EntregaConferida('Ent. PzTéc', '2026-11-10', false)];
    $resultado = (new ClassificadorConferencia)->classificar($dp, ConsultaAcessorias::OK, $entregas, CONFERENCIA_HOJE);

    expect($resultado->situacao)->toBe($situacao)
        ->and($resultado->alertas)->toBe([AlertaConferencia::GUIA_NAO_LIDA]);
})->with([
    'em dia' => [new RegistroDp('concluida', '2026-11-10'), SituacaoConferencia::EM_DIA],
    'fora da carteira' => [null, SituacaoConferencia::FORA_DA_CARTEIRA],
]);

it('"Atrasada!" do Acessórias gera alerta próprio', function (string $status, string $situacao) {
    $resultado = conferenciaClassificar(conferenciaDp($status), 'Atrasada!');

    expect($resultado->situacao)->toBe($situacao)
        ->and($resultado->alertas)->toBe([AlertaConferencia::ACS_ATRASADA])
        ->and($resultado->rotulo())->not->toBe('Em atraso');
})->with([
    'pendente' => ['pendente', SituacaoConferencia::ABERTO_NOS_DOIS],
    'concluída' => ['concluida', SituacaoConferencia::CONCLUIDO_SEM_ENVIO],
    'não aplicável' => ['nao_aplicavel', SituacaoConferencia::APLICABILIDADE_DIFERENTE],
]);

it('outros status não geram acs_atrasada', function (string $statusAcs) {
    expect(conferenciaClassificar(conferenciaDp('pendente'), $statusAcs)->temAlerta(AlertaConferencia::ACS_ATRASADA))->toBeFalse();
})->with(['Pendente', 'Prazo técnico', 'Ent. atrasada', 'Dispensada']);

it('avisa quando a data de conclusão difere do envio, sem mudar "em dia"', function (?string $conclusao, ?string $enviadoEm, bool $alerta) {
    $entregas = [new EntregaConferida('Ent. PzTéc', $enviadoEm, true)];
    $resultado = (new ClassificadorConferencia)->classificar(new RegistroDp('concluida', $conclusao), ConsultaAcessorias::OK, $entregas, CONFERENCIA_HOJE);

    expect($resultado->situacao)->toBe(SituacaoConferencia::EM_DIA)
        ->and($resultado->temAlerta(AlertaConferencia::DATA_CONCLUSAO_DIFERENTE))->toBe($alerta);
})->with([
    'mesma data' => ['2026-11-20', '2026-11-20', false],
    'conclusão antes do envio' => ['2026-11-19', '2026-11-20', true],
    'conclusão depois do envio' => ['2026-11-21', '2026-11-20', true],
    'envio sem data: não compara' => ['2026-11-20', null, false],
]);

it('data de conclusão diferente só vale para concluída', function () {
    $entregas = [new EntregaConferida('Ent. PzTéc', '2026-11-20', true)];
    $resultado = (new ClassificadorConferencia)->classificar(new RegistroDp('em_andamento'), ConsultaAcessorias::OK, $entregas, CONFERENCIA_HOJE);

    expect($resultado->alertas)->toBe([]);
});

it('competência fechada não muda a situação nem os alertas', function (string $status, string $acs) {
    $aberta = conferenciaClassificar(conferenciaDp($status), $acs);
    $fechada = conferenciaClassificar(conferenciaDp($status, fechada: true), $acs);

    expect($fechada)->toEqual($aberta);
})->with([
    ['concluida', 'enviado'],
    ['pendente', 'enviado'],
    ['pendente', 'Atrasada!'],
    ['nao_aplicavel', 'nao_enviado'],
    ['em_andamento', 'sem'],
]);

it('tem rótulo pt-BR para cada situação', function (string $situacao) {
    expect(SituacaoConferencia::rotulo($situacao))->not->toBe($situacao);
})->with(array_keys(SituacaoConferencia::ROTULOS));

it('recusa entradas inválidas', function (Closure $criar) {
    expect($criar)->toThrow(InvalidArgumentException::class);
})->with([
    'status do DP desconhecido' => [fn () => new RegistroDp('atrasada')],
    'problema de cadastro desconhecido' => [fn () => new RegistroDp('pendente', null, 'outro')],
    'consulta desconhecida' => [fn () => (new ClassificadorConferencia)->classificar(new RegistroDp('pendente'), 'talvez', [], CONFERENCIA_HOJE)],
    'dias negativos' => [fn () => new ClassificadorConferencia(-1)],
    'data inválida' => [fn () => new EntregaConferida('Ent. PzTéc', '2026-02-30')],
]);
