---
name: regras-prazos-dp
description: Calcula e testa prazos do DP (folha por tipo, FGTS, INSS, DCTFWeb, 13º, solicitações por demanda) com dias úteis e feriados. Use ao criar ou alterar qualquer cálculo de prazo, dia útil ou "em atraso".
---

# Prazos do DP

Regras oficiais: `docs/regras-negocio.md` §1, §5 e §8. Não altere regra sem aprovação registrada lá.

## Onde fica o código

```
app/Domain/Prazos/
  CalendarioUtil.php        # isDiaUtil, proximoDiaUtil, enesimoDiaUtil — feriados injetados (dp.feriados)
  CalculadoraPrazo.php      # prazo(servico, competencia, tipoFolha): PrazoCalculado {base, efetivo}
  PrazoSolicitacao.php      # prazo de demanda: 1º dia útil após recebimento/documentação completa
  RegraPrazo.php            # interpreta o JSON de dp.servicos.regra_prazo
tests/Unit/Prazos/
  CalculadoraPrazoTest.php  # dataset com a tabela §8
```

Classes puras: recebem a lista de feriados (array de `Y-m-d`) no construtor. Nada de Eloquent, `now()` ou facades dentro delas; "hoje" entra por parâmetro.

## Algoritmo

1. Ler a regra do serviço (`regra_prazo`). Se tiver `por_tipo_folha`, escolher pela folha da empresa.
2. Calcular a **data base**:
   - `dia_fixo`: dia N do mês da competência ou do seguinte; se o mês não tem o dia N, usar o último dia do mês.
   - `dia_util`: n-ésimo dia útil do mês seguinte (já é útil, sem ajuste).
   - `data_anual`: dia/mês fixos, no ano da competência ou no seguinte.
3. **Ajuste:** se a base não for dia útil (sábado, domingo ou feriado), o efetivo é o **próximo dia útil**. Gravar os dois (`prazo_base` e `prazo`).
4. Serviço anual (`mes_competencia`) só existe na competência daquele mês.
5. Solicitação: base = `documentacao_completa_em` ou `recebida_em`; prazo = próximo dia útil **depois** da base; documentação incompleta sem data → sem prazo.
6. Em atraso = prazo < hoje e status fora de (`concluida`, `nao_aplicavel`, `suspensa`). Nunca gravar.

## Teste obrigatório

Implemente um dataset Pest com **todas** as linhas da tabela §8 de `docs/regras-negocio.md`, mais:
- mês sem dia 30 (fevereiro) para folha fixa;
- competência 11 e 12 (13º) e uma competência comum sem 13º;
- empresa `sem_folha` (nenhum serviço) e `prolabore` (sem FGTS, sem 13º);
- feriado móvel adicionado na tabela alterando o prazo.

```php
dataset('prazos_referencia', [
    ['2026-11', 'folha', 'variavel',  '2026-12-03'],
    ['2026-11', 'dctf',  'fixa',      '2026-12-21'],
    ['2027-01', 'fgts',  'fixa',      '2027-02-15'],
    // ... demais linhas da tabela §8
]);
```

Se um teste da tabela falhar depois de uma mudança, a mudança está errada — a menos que a regra tenha sido alterada formalmente em `docs/regras-negocio.md`.
