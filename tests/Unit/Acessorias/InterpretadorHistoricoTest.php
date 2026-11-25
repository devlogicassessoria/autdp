<?php

use App\Domain\Acessorias\EventoHistorico;
use App\Domain\Acessorias\HistoricoInterpretado;
use App\Domain\Acessorias\InterpretadorHistorico;

/*
| Interpretador do histórico do Acessórias (§6c "Visualização e linha do tempo" e "LGPD").
| Só dados FICTÍCIOS: nome, e-mail, telefone, IP e arquivo inventados.
*/

const HIST_NOME = 'FULANO FICTICIO DE TAL';
const HIST_EMAIL = 'fulano.ficticio@exemplo.invalid';
const HIST_FONE = '62 99999-0000';
const HIST_IP = '203.0.113.77';
const HIST_ARQUIVO = 'Recibo Ficticio Secreto.pdf';

function hist(array ...$comentarios): HistoricoInterpretado
{
    return (new InterpretadorHistorico)->interpretar($comentarios);
}

function histComentario(string $texto, string $data = '2026-10-02 09:00:00'): array
{
    return ['Nome' => HIST_NOME, 'Email' => HIST_EMAIL, 'Data' => $data, 'Texto' => $texto];
}

/** @return list<array<string, mixed>> eventos em forma de array para comparar */
function histEventos(HistoricoInterpretado $h): array
{
    return array_map(fn (EventoHistorico $e) => array_filter([
        'em' => $e->ocorridoEm->format('Y-m-d H:i:s'),
        'tipo' => $e->tipo,
        'de' => $e->statusDe,
        'para' => $e->statusPara,
        'canal' => $e->canal,
        'anexo' => $e->comAnexo,
    ], fn ($v) => $v !== null), $h->eventos);
}

it('interpreta cada formato conhecido', function (string $texto, array $esperado) {
    expect(histEventos(hist(histComentario($texto))))->toBe($esperado);
})->with([
    'status com anexo (e-Contínuo)' => [
        'Mudou o Status: de Pendente para Ent. antecipada. Anexo: '.HIST_ARQUIVO.' (IP: '.HIST_IP.') (e-Contínuo)',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'status', 'de' => 'Pendente', 'para' => 'Ent. antecipada', 'anexo' => true]],
    ],
    'status sem anexo, com texto entre colchetes' => [
        'Mudou o Status: de Pendente para Dispensada. [Inativou obrigação da empresa no cadastro da obrigação] (IP: '.HIST_IP.')',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'status', 'de' => 'Pendente', 'para' => 'Dispensada', 'anexo' => false]],
    ],
    'status para Ent. PzTéc' => [
        'Mudou o Status: de Prazo técnico para Ent. PzTéc.',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'status', 'de' => 'Prazo técnico', 'para' => 'Ent. PzTéc', 'anexo' => false]],
    ],
    'status para Atrasada!' => [
        'Mudou o Status: de Pendente para Atrasada!',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'status', 'de' => 'Pendente', 'para' => 'Atrasada!', 'anexo' => false]],
    ],
    'status desconhecido: sem de/para (nada de texto livre)' => [
        'Mudou o Status: de '.HIST_NOME.' para '.HIST_EMAIL.'.',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'status', 'anexo' => false]],
    ],
    'anexo sem mudar status' => [
        'Anexo: '.HIST_ARQUIVO.' (IP: '.HIST_IP.') (e-Contínuo)',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'anexo', 'anexo' => true]],
    ],
    'anexo com parênteses no nome do arquivo' => [
        'Anexo: Guia Ficticia (15).pdf (IP: '.HIST_IP.')',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'anexo', 'anexo' => true]],
    ],
    'envio por agendamento com data na linha' => [
        '• 02/10/2026 14:40:57 Guia enviada (via agendamento) para '.HIST_NOME.'.',
        [['em' => '2026-10-02 14:40:57', 'tipo' => 'envio', 'canal' => 'agendamento']],
    ],
    'envio por e-mail e WhatsApp sem data na linha' => [
        '• Guia enviada para '.HIST_NOME.' (E-mail: '.HIST_EMAIL.' / WhatsApp: '.HIST_FONE.')',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'envio', 'canal' => 'email_whatsapp']],
    ],
    'envio só por e-mail' => [
        '• Guia enviada para '.HIST_NOME.' (E-mail: '.HIST_EMAIL.')',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'envio', 'canal' => 'email']],
    ],
    'envio só por WhatsApp' => [
        '• Guia enviada para '.HIST_NOME.' (WhatsApp: '.HIST_FONE.')',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'envio', 'canal' => 'whatsapp']],
    ],
    'envio sem canal identificável' => [
        '• Guia enviada para '.HIST_NOME.'.',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'envio']],
    ],
    'acesso pelo link do e-mail' => [
        '• 24/11/2026 10:44:23 '.HIST_NOME.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_IP.' - e-mail: '.HIST_EMAIL.'.',
        [['em' => '2026-11-24 10:44:23', 'tipo' => 'visualizacao', 'canal' => 'link_email']],
    ],
    'acesso por outro meio' => [
        '• 24/11/2026 10:44:23 '.HIST_NOME.' acessou o arquivo através do IP: '.HIST_IP.'.',
        [['em' => '2026-11-24 10:44:23', 'tipo' => 'visualizacao']],
    ],
    'texto inesperado vira outro, só com a data' => [
        'Cliente '.HIST_NOME.' pediu para reenviar ('.HIST_FONE.').',
        [['em' => '2026-10-02 09:00:00', 'tipo' => 'outro']],
    ],
]);

it('lê cabeçalho e várias linhas "•" do mesmo comentário, em ordem cronológica', function () {
    $texto = 'Mudou o Status: de Pendente para Ent. antecipada. Anexo: '.HIST_ARQUIVO.' (IP: '.HIST_IP.') (e-Contínuo)'
        ."\n• 02/10/2026 14:40:57 Guia enviada (via agendamento) para ".HIST_NOME.'.'
        ."\n• 24/11/2026 10:44:23 ".HIST_NOME.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_IP.' - e-mail: '.HIST_EMAIL.'.'
        ."\n• 03/10/2026 08:01:02 ".HIST_NOME.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_IP.' - e-mail: '.HIST_EMAIL.'.';

    $h = hist(histComentario($texto, '2026-10-01 17:30:00'));

    expect(histEventos($h))->toBe([
        ['em' => '2026-10-01 17:30:00', 'tipo' => 'status', 'de' => 'Pendente', 'para' => 'Ent. antecipada', 'anexo' => true],
        ['em' => '2026-10-02 14:40:57', 'tipo' => 'envio', 'canal' => 'agendamento'],
        ['em' => '2026-10-03 08:01:02', 'tipo' => 'visualizacao', 'canal' => 'link_email'],
        ['em' => '2026-11-24 10:44:23', 'tipo' => 'visualizacao', 'canal' => 'link_email'],
    ])
        ->and($h->visualizacoes)->toBe(2)
        ->and($h->primeiraVisualizacaoEm->format('Y-m-d H:i:s'))->toBe('2026-10-03 08:01:02')
        ->and($h->ultimaVisualizacaoEm->format('Y-m-d H:i:s'))->toBe('2026-11-24 10:44:23')
        ->and($h->enviadaEm->format('Y-m-d H:i:s'))->toBe('2026-10-02 14:40:57')
        ->and($h->canalEnvio)->toBe('agendamento')
        ->and($h->primeiraVisualizacaoEm->getTimezone()->getName())->toBe('America/Sao_Paulo');
});

it('junta vários comentários e o resumo pega o último envio e seu canal', function () {
    $h = hist(
        histComentario('• Guia enviada para '.HIST_NOME.' (E-mail: '.HIST_EMAIL.')', '2026-10-05 10:00:00'),
        histComentario('• 02/10/2026 14:40:57 Guia enviada (via agendamento) para '.HIST_NOME.'.', '2026-10-01 00:00:00'),
    );

    expect(array_column(histEventos($h), 'canal'))->toBe(['agendamento', 'email'])
        ->and($h->enviadaEm->format('Y-m-d H:i:s'))->toBe('2026-10-05 10:00:00')
        ->and($h->canalEnvio)->toBe('email')
        ->and($h->visualizacoes)->toBe(0)
        ->and($h->primeiraVisualizacaoEm)->toBeNull()
        ->and($h->ultimaVisualizacaoEm)->toBeNull();
});

it('datas inválidas: linha com data impossível usa a do comentário; sem nenhuma data válida o evento é descartado', function (string $dataComentario, string $linha, ?string $esperado) {
    $h = hist(histComentario('• '.$linha.' Guia enviada para '.HIST_NOME.'.', $dataComentario));

    expect(array_column(histEventos($h), 'em'))->toBe($esperado === null ? [] : [$esperado]);
})->with([
    '31/02 na linha' => ['2026-10-02 09:00:00', '31/02/2026 10:00:00', '2026-10-02 09:00:00'],
    'hora 25 na linha' => ['2026-10-02 09:00:00', '02/10/2026 25:00:00', '2026-10-02 09:00:00'],
    'ano zerado na linha' => ['2026-10-02 09:00:00', '02/10/0000 10:00:00', '2026-10-02 09:00:00'],
    'linha boa, comentário ruim' => ['lixo', '02/10/2026 10:00:00', '2026-10-02 10:00:00'],
    'nenhuma data válida' => ['0000-00-00 00:00:00', '31/02/2026 10:00:00', null],
    'comentário com data em outro formato e linha sem data' => ['02/10/2026 09:00', '', null],
]);

it('entradas estranhas não quebram e não geram eventos', function (mixed $comentarios) {
    $h = (new InterpretadorHistorico)->interpretar($comentarios);

    expect($h->eventos)->toBe([])->and($h->visualizacoes)->toBe(0)->and($h->enviadaEm)->toBeNull();
})->with([
    'nulo' => [null],
    'string' => ['texto solto'],
    'lista vazia' => [[]],
    'item não-array' => [['abc', 1, null]],
    'sem Texto' => [[['Data' => '2026-10-02 09:00:00']]],
    'Texto não-string' => [[['Data' => '2026-10-02 09:00:00', 'Texto' => ['x']]]],
    'Texto só com marcadores' => [[['Data' => '2026-10-02 09:00:00', 'Texto' => ' • • ']]],
]);

it('UTF-8 inválido não quebra', function () {
    $h = hist(histComentario("• Guia enviada para \xC3\x28 (E-mail: x)"));

    expect(histEventos($h))->toBe([['em' => '2026-10-02 09:00:00', 'tipo' => 'envio', 'canal' => 'email']]);
});

it('LGPD: a saída serializada não tem nome, e-mail, telefone, IP, arquivo nem texto livre', function () {
    $texto = 'Mudou o Status: de Pendente para Ent. antecipada. Anexo: '.HIST_ARQUIVO.' (IP: '.HIST_IP.') (e-Contínuo)'
        ."\n• 02/10/2026 14:40:57 Guia enviada (via agendamento) para ".HIST_NOME.'.'
        ."\n• Guia enviada para ".HIST_NOME.' (E-mail: '.HIST_EMAIL.' / WhatsApp: '.HIST_FONE.')'
        ."\n• 24/11/2026 10:44:23 ".HIST_NOME.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_IP.' - e-mail: '.HIST_EMAIL.'.'
        ."\n• Observação livre: funcionário ".HIST_NOME.' afastado';
    $h = hist(histComentario($texto), histComentario('Mudou o Status: de '.HIST_NOME.' para '.HIST_EMAIL));

    $saida = serialize($h).json_encode($h).var_export($h, true);

    expect($h->eventos)->toHaveCount(6);
    foreach (['@', HIST_NOME, 'FULANO', HIST_EMAIL, 'exemplo', '99999', '62 9', HIST_IP, '203.0', '113.77', 'Ficticio', '.pdf', 'Observação', 'afastado', 'e-Contínuo'] as $proibido) {
        expect($saida)->not->toContain($proibido);
    }
});

it('Comentarios com um único objeto (não lista) é tratado como lista de um item', function () {
    $comentario = histComentario('• 24/11/2026 10:44:23 '.HIST_NOME.' acessou o arquivo (via link do e-mail) através do IP: '.HIST_IP.' - e-mail: '.HIST_EMAIL.'.');

    $h = (new InterpretadorHistorico)->interpretar($comentario);

    expect(histEventos($h))->toBe([['em' => '2026-11-24 10:44:23', 'tipo' => 'visualizacao', 'canal' => 'link_email']])
        ->and($h->eventos)->toEqual((new InterpretadorHistorico)->interpretar([$comentario])->eventos);
});
