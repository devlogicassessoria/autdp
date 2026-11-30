<?php

use App\Domain\Prazos\Situacao;

it('em atraso = prazo antes de hoje e status não final', function (?string $prazo, string $status, string $esperado) {
    expect(Situacao::de($prazo, $status, '2026-11-23'))->toBe($esperado);
})->with([
    'pendente vencido' => ['2026-11-20', 'pendente', 'em_atraso'],
    'em andamento vencido' => ['2026-11-22', 'em_andamento', 'em_atraso'],
    'aguardando documentação vencido' => ['2026-11-01', 'aguardando_documentacao', 'em_atraso'],
    'vence hoje não está atrasado' => ['2026-11-23', 'pendente', 'pendente'],
    'futuro' => ['2026-12-14', 'pendente', 'pendente'],
    'sem prazo' => [null, 'aguardando_documentacao', 'aguardando_documentacao'],
    'concluída nunca atrasa' => ['2026-11-01', 'concluida', 'concluida'],
    'suspensa nunca atrasa' => ['2026-11-01', 'suspensa', 'suspensa'],
    'não aplicável nunca atrasa' => ['2026-11-01', 'nao_aplicavel', 'nao_aplicavel'],
    'revisão interna vencida' => ['2026-11-20', 'revisao_interna', 'em_atraso'],
    'revisão interna no prazo' => ['2026-11-23', 'revisao_interna', 'revisao_interna'],
]);

it('revisão interna: não é final, fica antes de concluída e tem rótulo', function () {
    expect(Situacao::STATUS)->toBe(['pendente', 'em_andamento', 'aguardando_documentacao', 'revisao_interna', 'concluida', 'suspensa', 'nao_aplicavel'])
        ->and(Situacao::STATUS_FINAIS)->not->toContain('revisao_interna')
        ->and(Situacao::rotulo('revisao_interna'))->toBe('Revisão interna');
});
