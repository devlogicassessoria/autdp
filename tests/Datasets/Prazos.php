<?php

/*
| Tabela §8 de docs/regras-negocio.md (feriados 2026–2027 carregados) + casos extras da skill regras-prazos-dp.
| [competência, serviço, tipo de folha, prazo efetivo esperado (null = não se aplica)]
| Se uma linha da §8 falhar, a mudança está errada — a menos que a regra tenha mudado formalmente.
*/
dataset('prazos_referencia', [
    // §8
    '2026-11 folha variável' => ['2026-11', 'folha', 'variavel', '2026-12-03'],
    '2026-11 folha doméstica' => ['2026-11', 'folha', 'domestica', '2026-12-02'],
    '2026-11 folha fixa' => ['2026-11', 'folha', 'fixa', '2026-11-30'],
    '2026-12 folha variável' => ['2026-12', 'folha', 'variavel', '2027-01-06'],
    '2026-12 folha doméstica' => ['2026-12', 'folha', 'domestica', '2027-01-05'],
    '2026-12 folha fixa' => ['2026-12', 'folha', 'fixa', '2026-12-30'],
    '2027-01 folha fixa (30/01 sábado)' => ['2027-01', 'folha', 'fixa', '2027-02-01'],
    '2027-02 folha fixa (base 28/02 domingo)' => ['2027-02', 'folha', 'fixa', '2027-03-01'],
    '2026-11 fgts' => ['2026-11', 'fgts', 'variavel', '2026-12-14'],
    '2026-11 dctf (20/12 domingo)' => ['2026-11', 'dctf', 'fixa', '2026-12-21'],
    '2026-12 dctf' => ['2026-12', 'dctf', 'variavel', '2027-01-20'],
    '2027-01 fgts (14/02 domingo)' => ['2027-01', 'fgts', 'fixa', '2027-02-15'],
    '2027-01 dctf (20/02 sábado)' => ['2027-01', 'dctf', 'variavel', '2027-02-22'],
    '2027-02 fgts' => ['2027-02', 'fgts', 'variavel', '2027-03-15'],
    '2027-02 dctf' => ['2027-02', 'dctf', 'variavel', '2027-03-22'],
    '2026-11 d13a' => ['2026-11', 'd13a', 'variavel', '2026-11-25'],
    '2026-11 f13a' => ['2026-11', 'f13a', 'variavel', '2026-12-14'],
    '2026-12 d13b' => ['2026-12', 'd13b', 'variavel', '2026-12-14'],
    '2026-12 i13b' => ['2026-12', 'i13b', 'variavel', '2027-01-14'],
    '2026-12 f13b' => ['2026-12', 'f13b', 'variavel', '2027-01-14'],

    // Ponto facultativo conta como não útil: base 14/02/2026 (sábado), 16 e 17/02 Carnaval → Quarta de Cinzas
    '2026-01 fgts (Carnaval)' => ['2026-01', 'fgts', 'variavel', '2026-02-18'],

    // Mês sem dia 30: fevereiro de 2026 → base 28/02 (sábado) → 02/03 (segunda)
    '2026-02 folha fixa (fev sem dia 30)' => ['2026-02', 'folha', 'fixa', '2026-03-02'],
    '2026-02 folha pró-labore (fev sem dia 30)' => ['2026-02', 'folha', 'prolabore', '2026-03-02'],

    // INSS e domésticas
    '2026-11 inss variável' => ['2026-11', 'inss', 'variavel', '2026-12-14'],
    '2026-11 inss doméstica' => ['2026-11', 'inss', 'domestica', '2026-12-14'],
    '2026-11 fgts doméstica' => ['2026-11', 'fgts', 'domestica', '2026-12-14'],
    '2026-11 dctf doméstica não se aplica' => ['2026-11', 'dctf', 'domestica', null],
    '2026-11 d13a doméstica' => ['2026-11', 'd13a', 'domestica', '2026-11-25'],

    // 13º só nas competências 11 e 12
    '2026-10 d13a não existe' => ['2026-10', 'd13a', 'variavel', null],
    '2026-10 f13b não existe' => ['2026-10', 'f13b', 'variavel', null],
    '2026-12 d13a não existe' => ['2026-12', 'd13a', 'variavel', null],
    '2026-11 d13b não existe' => ['2026-11', 'd13b', 'variavel', null],
    '2026-10 folha variável (02/11 Finados)' => ['2026-10', 'folha', 'variavel', '2026-11-05'],

    // Pró-labore: folha, INSS e DCTFWeb; sem FGTS e sem 13º
    '2026-11 pró-labore folha' => ['2026-11', 'folha', 'prolabore', '2026-11-30'],
    '2026-11 pró-labore inss' => ['2026-11', 'inss', 'prolabore', '2026-12-14'],
    '2026-11 pró-labore dctf' => ['2026-11', 'dctf', 'prolabore', '2026-12-21'],
    '2026-11 pró-labore fgts não' => ['2026-11', 'fgts', 'prolabore', null],
    '2026-11 pró-labore d13a não' => ['2026-11', 'd13a', 'prolabore', null],
    '2026-12 pró-labore i13b não' => ['2026-12', 'i13b', 'prolabore', null],

    // Sem folha: nenhum serviço
    '2026-11 sem folha: folha' => ['2026-11', 'folha', 'sem_folha', null],
    '2026-11 sem folha: fgts' => ['2026-11', 'fgts', 'sem_folha', null],
    '2026-11 sem folha: inss' => ['2026-11', 'inss', 'sem_folha', null],
    '2026-11 sem folha: dctf' => ['2026-11', 'dctf', 'sem_folha', null],
    '2026-11 sem folha: d13a' => ['2026-11', 'd13a', 'sem_folha', null],
    '2026-11 sem folha: f13a' => ['2026-11', 'f13a', 'sem_folha', null],
]);

/*
| Solicitações por demanda (§5 e §8): [recebida em, documentação completa?, completa em, prazo esperado]
*/
dataset('prazos_solicitacao', [
    'recebida 19/11 (20/11 feriado + fim de semana)' => ['2026-11-19', true, null, '2026-11-23'],
    'recebida 20/11 (feriado)' => ['2026-11-20', true, null, '2026-11-23'],
    'recebida 24/12 (25/12 Natal)' => ['2026-12-24', true, null, '2026-12-28'],
    'recebida numa segunda' => ['2026-11-23', true, null, '2026-11-24'],
    'documentação incompleta: sem prazo' => ['2026-11-23', false, null, null],
    'documentação completa depois: conta da data em que completou' => ['2026-12-01', false, '2026-12-24', '2026-12-28'],
]);
