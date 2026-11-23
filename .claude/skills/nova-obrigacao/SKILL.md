---
name: nova-obrigacao
description: Passo a passo para incluir uma nova obrigação/serviço recorrente do DP (ex. eSocial, nova guia) em todas as camadas — regra, catálogo, etapas, aplicabilidade, telas e testes.
---

# Incluir nova obrigação do DP

Argumento esperado: nome da obrigação e regra de prazo (ex.: `/nova-obrigacao "Envio do eSocial S-1299" dia 15 do mês seguinte`).

1. **Regra** — Peça ao agente `especialista-dp` para validar: periodicidade, regra de prazo, tipos de folha aos quais se aplica, etapas e o que conta como "entregue". Registre a decisão (data e quem aprovou) em `docs/regras-negocio.md` §1, §2 e §4.
2. **Catálogo** — Nova migration que insere em `dp.servicos` (código ≤ 10 caracteres, `regra_prazo` em JSON, `ordem`, `tipos_aplicaveis`) e em `dp.servico_etapas` (marque `indica_entrega` na etapa de entrega/transmissão). Atualize `database/seeds/servicos.sql`.
3. **Prazo** — Se a regra couber nos tipos existentes (`dia_fixo`, `dia_util`, `data_anual`), não mexa no código. Se precisar de tipo novo, implemente em `app/Domain/Prazos/RegraPrazo.php` seguindo a skill `regras-prazos-dp` e acrescente casos ao dataset.
4. **Competências abertas** — Decida com a coordenação se a obrigação entra na competência atual. Se sim, crie um command idempotente que gere os registros faltantes só para competências abertas.
5. **Telas** — A coluna deve aparecer sozinha nas Rotinas, no Painel e no Cronograma (as telas leem `dp.servicos`). Confira se o `nome_curto` cabe na coluna.
6. **Exportação** — Confira se o Excel da competência ganhou a aba nova.
7. **Testes** — Prazo (dataset), aplicabilidade por tipo de folha, geração de registros na abertura de competência.
8. **Revisão** — Rode o agente `revisor-qualidade`.
