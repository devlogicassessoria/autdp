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

## Do lado interno, também não grava sozinho
O resultado é **conferência**. Nada de mudar `registros` automaticamente:
- Regra 2 do CLAUDE.md: `concluida` exige confirmação explícita + `data_conclusao`. A data do Acessórias pode ser **sugerida**, mas quem confirma é a pessoa (colaborador/gerente) na tela, com linha em `historico`.
- Competência fechada é somente leitura: divergência em competência fechada vira apontamento, não correção.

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
| `fgts` | `GUIA FGTS` | a confirmar |
| `inss` | `GUIA DARF INSS-IRRF` | a confirmar |
| complementares (não contam como entrega) | `ExtratoMensal` (vai **junto com a folha**: nunca usar como a entrega da folha), `RELATORIO FGTS DIGITAL`, `EncargosdeINSS`, `EncargosdaEmpresa`, `RelatóriodeLíquidos` | informativo |

Prazos observados no Acessórias (competência M): `RecibodePagamento` dia 25 de M+1; `Recibo de Pagamento - Doméstica` ~04 de M+1; `ExtratoMensal` 06–08 de M+1; FGTS/INSS prazo técnico 19 e atraso 24 de M+1 (out/2026).
| fora do escopo | `Parcelamento INSS`, 13º, férias, admissão, provisões, `GUIA DAE`, `Obrigações DP` | ignorar nesta skill |

## Cruzamento com a rotina interna
Chave: **empresa** (`empresas.documento` = `Identificador` só com dígitos) × **serviço** (mapa acima) × **competência** (`EntCompetencia` = `competencias.referencia`).

Do lado interno, ler de `registros` (+ `empresas`, `competencias`, `usuarios`): `status`, `prazo`, `responsavel_id`, `data_conclusao`, `entrega_confirmada`, `tipo_folha`. "Em atraso" interno é **calculado** (prazo < hoje e status não final), nunca lido de coluna.

Classificação de cada linha:
1. **OK**: concluída nos dois lados (interno `concluida` e Acessórias `Ent.*`).
2. **Enviado no Acessórias, aberto no DP**: `EntDtEntrega` preenchida e registro não final → sugerir conclusão com essa data (confirmação humana).
3. **Concluído no DP, sem envio no Acessórias**: registro `concluida` e `EntDtEntrega = 0000-00-00` → verificar se o documento foi mesmo enviado ao cliente.
4. **Atrasada / em risco**: não enviada e `EntDtAtraso` ≤ hoje (atrasada) ou ≤ 2 dias úteis (risco). Dias úteis pela tabela `feriados` (skill `regras-prazos-dp`).
5. **Divergência de prazo**: `registros.prazo` ≠ `EntDtAtraso`/`EntDtPrazo` → apontar; não altere prazo interno (regra 5 do CLAUDE.md).
6. **Não aplicável**: `Dispensada` × `nao_aplicavel` (ou divergência entre eles).
7. **Sem par**: empresa/obrigação só existe de um lado (CNPJ não encontrado, obrigação não cadastrada no Acessórias, empresa inativa).
8. **Guia não lida**: enviada há mais de X dias e `EntGuiaLida` vazio → cobrar o cliente (X configurável).

## Saída
Tabela (tela, CSV ou relatório) com colunas separadas por origem:

`empresa | cnpj | serviço | competência | [DP] status | [DP] prazo | [DP] conclusão | [DP] responsável | [ACS] prazo técnico | [ACS] atraso a partir de | [ACS] enviado em | [ACS] guia lida | [ACS] status | situação do cruzamento`

- Deixe explícito em cada coluna se o dado veio do **DP** (interno) ou do **Acessórias**.
- No chat, siga as instruções do MCP: nada de JSON cru; use o `layout`/markdown ou tabela.
- CNPJ é dado de cliente: relatórios exportados ficam fora do git (ex.: `database/seeds/private/` ou scratchpad).

## Pontos em aberto
- Confirmar com o DP o mapa de FGTS e INSS (folha já confirmada).
- Confirmar o significado de `EntDtPrazo` × `EntDtAtraso` (técnico × legal) antes de comparar com `registros.prazo`.
- Data de leitura/resposta do cliente: não disponível na API hoje.
- Se for virar funcionalidade do sistema (comando `dp:conferir-acessorias` ou tela), seguir o fluxo `especialista-dp` → `dev-laravel` → `revisor-qualidade`, com cliente HTTP só de `GET` e teste garantindo que nenhuma chamada de escrita existe.
