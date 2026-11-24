---
name: controle-entregas-acessorias
description: Sincroniza as entregas de folha, FGTS e INSS do Acessórias com os registros internos do Logic DP e extrai datas de envio, prazos e sinais de resposta do cliente, em modo SOMENTE LEITURA (nunca insere, edita ou exclui nada no Acessórias). Use quando pedirem para configurar, rodar ou ajustar o controle/conferência de entregas do DP contra o Acessórias.
---

# Controle de entregas DP × Acessórias (somente leitura)

## Regra zero: Acessórias é só fonte de leitura
- Use **apenas** as ferramentas `consultar_*` do MCP `acessorias` (ou `GET` na API REST).
- **Proibido**: `cadastrar_companies`, `cadastrar_contacts`, `cadastrar_tags`, `cadastrar_company_groups`, `cadastrar_processes`, `cadastrar_requests` ou qualquer `POST/PUT/DELETE`. Já estão bloqueadas em `.claude/settings.json` (`permissions.deny`); não peça para liberar.
- Scripts ou código no sistema que leiam o Acessórias devem ter uma trava explícita (só aceitar ferramentas `consultar_*` / método `GET`).
- Token: nunca no repositório. No Claude Code fica no MCP em escopo local (`~/.claude.json`); no Laravel, se um dia houver, em `.env` (`ACESSORIAS_TOKEN`), só com `.env.example` sem valor.

## Do lado interno, só aponta (docs/regras-negocio.md §6c)
Regras aprovadas pelo DP em 24/11/2026 — o §6c é a fonte da verdade; esta skill só resume:
- A conferência **não altera nada** em `registros` (status, etapa, prazo, data de conclusão, aplicabilidade) e **não sugere conclusão**: o envio pode ter sido por outro canal. Quem corrige é a pessoa, na tela de Rotinas.
- Prazo de referência é o interno; prazo técnico/atraso do Acessórias são **colunas informativas**, sem marcar divergência por linha.
- Todos os usuários ativos veem; só gerente dispara atualização manual; a automática roda 1×/dia útil nas competências abertas.

## API REST (para código do sistema)
- `GET https://api.acessorias.com/deliveries/{cnpj só dígitos}/?DtInitial=YYYY-MM-DD&DtFinal=YYYY-MM-DD&department_id=3` com `Authorization: Bearer <token>` — mesmo conteúdo do MCP (`Entregas[]`). `GET /departments/ListAll` e `/companies/...` também respondem.
- Cliente HTTP do sistema **só com GET** e teste garantindo isso.

## Como consultar (contrato observado em 24/11/2026)
- Departamento Pessoal no Acessórias: `department_id = 3`. Sempre filtre por ele.
- Empresas: `consultar_companies` (50/página, `Pagina`), `ativa=S`. Campo `Identificador` = CNPJ/CPF com máscara.
- Entregas: `consultar_deliveries` **por empresa**: `cnpj` + `DtInitial` + `DtFinal` (janela **pelo prazo**, máx. 31 dias) + `department_id=3`. Para o escritório inteiro só existe `DtLastDH` (alteradas ontem/hoje): serve para sincronização incremental diária, não para fotografia da competência.
- `config=true` só quando precisar de `EntID`/responsáveis; `comments=true` só para o histórico de uma empresa (pesado).
- Uma chamada por empresa → para a carteira inteira, rode em lote **sequencial** (paralelo dá HTTP 429; espere e tente de novo) e respeite paginação (50 entregas/página).
- **Janela da competência M**: o filtro é pelo prazo do Acessórias, então a janela tem de cobrir o prazo de **todas** as obrigações mapeadas. Use do dia 1 ao último dia do mês M+1 (ex.: competência 10/2026 → 01/11 a 30/11) e depois filtre `EntCompetencia = M`. Janela menor perde entregas: o `RecibodePagamento` vence no dia 25 do mês seguinte.
- "Nenhum dado encontrado." numa consulta por CNPJ = a empresa não tem entrega do DP no período (não é erro de chamada).

### Campos da entrega e o que significam
| Campo Acessórias | Marco no controle | Observação |
|---|---|---|
| `EntCompetencia` | competência (1º dia do mês) | casa com `competencias.referencia` |
| `EntDtPrazo` | **prazo técnico/interno** do Acessórias | não é necessariamente o prazo legal |
| `EntDtAtraso` | data em que passa a contar **atraso** (limite) | em FGTS observado 2 dias após `EntDtPrazo` |
| `EntDtEntrega` | **data de envio** do documento ao cliente | `0000-00-00` = não enviado |
| `EntDtFinalizacao` | data/hora em que a entrega foi finalizada | timestamp; vazio se aberta |
| `EntGuiaLida` | **sinal de resposta**: cliente abriu a guia | texto ("Guia já acessada/lida"), **sem data** |
| `Status` | situação no Acessórias | ver tabela abaixo |
| `Comentarios[].Data` | histórico (mudanças de status, anexos, comentários) | só com `comments=true` |

**Data de resposta**: a API não devolve a data em que o cliente leu a guia. O que existe: o sinal `EntGuiaLida` (sem data) e as datas do histórico (`comments=true`), que hoje mostram mudanças de status/anexos. Não invente essa data: mostre "lida (sem data)" e deixe o campo configurável caso apareça outra fonte.

Nunca misture os três marcos: **envio** (`EntDtEntrega`) ≠ **prazo** (`EntDtPrazo`/`EntDtAtraso`) ≠ **resposta** (`EntGuiaLida`/comentário).

### Status do Acessórias (valores vistos)
| Status | Leitura |
|---|---|
| `Ent. antecipada` | enviada antes do prazo técnico |
| `Ent. PzTéc` | enviada dentro do prazo técnico |
| `Ent. atrasada` | enviada depois do prazo |
| `Pendente` | não enviada, prazo ainda não chegou |
| `Prazo técnico` | não enviada, dentro da janela técnica |
| `Atrasada!` | não enviada e já atrasada |
| `Dispensada` | não se aplica nesta competência |
| outro | mostrar como "verificar" e incluir nesta tabela |

## Mapa obrigação Acessórias → serviço interno
Nomes **reais** vistos no DP (dept. 3). A correspondência é proposta e precisa ser **confirmada pelo DP** (`especialista-dp`) antes de virar código; mantenha o mapa configurável (arquivo/tabela), não fixo no meio da lógica.

| Serviço interno (`servicos.codigo`) | Nome no Acessórias | Status do mapa |
|---|---|---|
| `folha` | `RecibodePagamento`; `Recibo de Pagamento - Doméstica` (domésticas) | **confirmado pelo DP em 24/11/2026** |
| `fgts` | `GUIA FGTS`; domésticas: `GUIA DAE` | **confirmado em 24/11/2026** |
| `inss` | `GUIA DARF INSS-IRRF`; domésticas: `GUIA DAE` (mesma guia conta para fgts e inss) | **confirmado em 24/11/2026** |
| complementares (não contam como entrega) | `ExtratoMensal` (vai **junto com a folha**: nunca usar como a entrega da folha), `RELATORIO FGTS DIGITAL`, `EncargosdeINSS`, `EncargosdaEmpresa`, `RelatóriodeLíquidos` | informativo |

Prazos observados no Acessórias (competência M): `RecibodePagamento` dia 25 de M+1; `Recibo de Pagamento - Doméstica` ~04 de M+1; `ExtratoMensal` 06–08 de M+1; FGTS/INSS prazo técnico 19 e atraso 24 de M+1 (out/2026).
| fora do escopo | `Parcelamento INSS`, 13º (inclusive `DAE - Doméstico 13º`), férias, admissão, provisões, `Obrigações DP` | ignorar nesta skill |

## Cruzamento com a rotina interna
Chave: **empresa** (`empresas.documento` = `Identificador` só com dígitos) × **serviço** (mapa acima) × **competência** (`EntCompetencia` = `competencias.referencia`).

Do lado interno, ler de `registros` (+ `empresas`, `competencias`, `usuarios`): `status`, `prazo`, `responsavel_id`, `data_conclusao`, `entrega_confirmada`, `tipo_folha`. "Em atraso" interno é **calculado** (prazo < hoje e status não final), nunca lido de coluna.

Classificação de cada linha: **use a tabela de situações do §6c de `docs/regras-negocio.md`** (em dia; enviado no Acessórias e aberto no DP; concluído no DP sem envio; aberto nos dois; aplicabilidade diferente; sem a obrigação no Acessórias; fora da carteira; verificar; guia não lida). Prazo do Acessórias não gera situação. Mais de uma entrega para a mesma chave → "verificar", nunca escolher uma sozinho.

## Saída
Tabela (tela, CSV ou relatório) com colunas separadas por origem:

`empresa | cnpj | serviço | competência | [DP] status | [DP] prazo | [DP] conclusão | [DP] responsável | [ACS] prazo técnico | [ACS] atraso a partir de | [ACS] enviado em | [ACS] guia lida | [ACS] status | situação do cruzamento`

- Deixe explícito em cada coluna se o dado veio do **DP** (interno) ou do **Acessórias**.
- No chat, siga as instruções do MCP: nada de JSON cru; use o `layout`/markdown ou tabela.
- CNPJ é dado de cliente: relatórios exportados ficam fora do git (ex.: `database/seeds/private/` ou scratchpad).

## Pontos em aberto
- Significado de `EntDtPrazo` × `EntDtAtraso` (técnico × legal); prazo para cobrar guia não lida; horário da atualização automática (§6c).
- Data de leitura/resposta do cliente: não disponível na API hoje.
- Se for virar funcionalidade do sistema (comando `dp:conferir-acessorias` ou tela), seguir o fluxo `especialista-dp` → `dev-laravel` → `revisor-qualidade`, com cliente HTTP só de `GET` e teste garantindo que nenhuma chamada de escrita existe.
