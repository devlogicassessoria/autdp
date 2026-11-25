<?php

use App\Domain\Acessorias\EntregaFotografia;
use App\Domain\Acessorias\EventoHistorico;
use Illuminate\Support\Carbon;

/*
| Texto da coluna "Visualização" (§6c). Dados fictícios.
*/

function fotoVisualizada(array $eventos, int $visualizacoes = 1): EntregaFotografia
{
    $em = Carbon::parse('2026-11-12 10:44:00', EntregaFotografia::FUSO);

    return new EntregaFotografia('GUIA FGTS', 'Ent. antecipada', null, null, null, null, true, entId: 9001,
        primeiraVisualizacaoEm: $em, ultimaVisualizacaoEm: $em, visualizacoes: $visualizacoes, eventos: $eventos);
}

it('sem linha do tempo carregada não supõe o canal da visualização', function () {
    expect(fotoVisualizada([])->visualizacao())->toBe('Visualizada em 12/11/2026 10:44');
});

it('visualização com canal null na linha do tempo não ganha sufixo', function () {
    $evento = new EventoHistorico(new DateTimeImmutable('2026-11-12 10:44:00'), EventoHistorico::VISUALIZACAO, canal: null);

    expect(fotoVisualizada([$evento])->visualizacao())->toBe('Visualizada em 12/11/2026 10:44');
});

it('visualização pelo link do e-mail mostra o canal', function () {
    $evento = new EventoHistorico(new DateTimeImmutable('2026-11-12 10:44:00'), EventoHistorico::VISUALIZACAO, canal: EventoHistorico::CANAL_LINK_EMAIL);

    expect(fotoVisualizada([$evento])->visualizacao())->toBe('Visualizada em 12/11/2026 10:44 (link do e-mail)');
});
