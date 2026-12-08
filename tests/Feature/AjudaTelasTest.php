<?php

/*
| Telas sem legendas fixas (decisão de 08/12/2026): instruções no botão "?" (componente x-ajuda) e o texto completo em
| docs/manual-usuario.md. Avisos que respondem ao que a pessoa fez continuam na tela.
*/

it('nenhuma tela tem parágrafo de descrição fixo; cada tela principal tem o "?"', function () {
    $telas = glob(resource_path('views/livewire/*.blade.php'));
    foreach ($telas as $arquivo) {
        expect(file_get_contents($arquivo))->not->toContain('class="descricao"');
    }
    foreach (['clientes', 'competencias', 'conferencia-acessorias', 'cronograma', 'equipe', 'painel', 'pendencias-onvio', 'rotinas', 'solicitacoes'] as $tela) {
        expect(file_get_contents(resource_path("views/livewire/{$tela}.blade.php")))->toContain('<x-ajuda');
    }
    expect(file_exists(base_path('docs/manual-usuario.md')))->toBeTrue();
});
