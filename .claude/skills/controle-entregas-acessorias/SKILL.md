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
- Todos os usuários ativos veem; só gerente dispara atualização manual; a automática roda nos dias úteis às 07:00, 12:00 e 17:00 (`ACESSORIAS_HORARIOS`) na competência em entrega (mês anterior, `CompetenciaEmEntrega`) e nas abertas; a tela abre na em entrega quando ela já foi consultada.

## API REST (para código do sistema)
- `GET https://api.acessorias.com/deliveries/{cnpj só dígitos}/?DtInitial=YYYY-MM-DD&DtFinal=YYYY-MM-DD&department_id=3&Pagina=N&comments&config` com `Authorization: Bearer <token>` — mesmo conteúdo do MCP (`Entregas[]`). `comments` e `config` vão **sem valor** (verificado em 25/11/2026); o `ClienteAcessorias` sempre os pede. `GET /departments/ListAll` e `/companies/...` também respondem.
- Cliente HTTP do sistema **só com GET** e teste garantindo isso.

## Como consultar (contrato observado em 24/11/2026)
- Departamento Pessoal no Acessórias: `department_id = 3`. Sempre filtre por ele.
- Empresas: `consultar_companies` (50/página, `Pagina`), `ativa=S`. Campo `Identificador` = CNPJ/CPF com máscara.
- Entregas: `consultar_deliveries` **por empresa**: `cnpj` + `DtInitial` + `DtFinal` (janela **pelo prazo**, máx. 31 dias) + `department_id=3`. Para o escritório inteiro só existe `DtLastDH` (alteradas ontem/hoje): serve para sincronização incremental diária, não para fotografia da competência.
- No MCP: `config=true` só quando precisar de `EntID`/responsáveis; `comments=true` só para o histórico de uma empresa (pesado). No sistema (consulta por empresa, sequencial) os dois vão sempre.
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
| `Comentarios[]` (`Nome`, `Email`, `Data`, `Texto`) | histórico: mudança de status, anexo, "Guia enviada" (canal), "acessou o arquivo" | só com `comments`; **texto lido só em memória** pelo `InterpretadorHistorico` |
| `Config.EntID` | id único e estável da entrega | só com `config`; chave da linha do tempo e de `acessorias_leituras` |
| `Config.RespEntrega` / `RespEntrega` | funcionário do escritório que entregou | dado interno, pode guardar (`responsavel_entrega`); e-mails dos responsáveis **não** |

**Data de visualização (§6c, 25/11/2026)**: a API não tem campo de data de leitura. Fontes, nesta ordem:
1. **Exata**: linhas "• dd/mm/aaaa hh:mm:ss … acessou o arquivo (via link do e-mail) …" do histórico → `primeira_`/`ultima_visualizacao_em`, `visualizacoes`. Só existe no acesso pelo link do e-mail (na amostra, 31 de 61 guias lidas).
2. **Detectada**: `acessorias_leituras` (persistente, não é apagada com a fotografia): `nao_lida_visto_em` = última sincronização em que estava não lida; `lida_detectada_em` = primeira em que apareceu lida → "Lida entre … e … (detectado pelo sistema)". Depois de lida, a linha não muda mais.
3. Já lida na 1ª consulta → "Lida (antes do acompanhamento)". Lida sem EntID/sem nada → "Lida — data não informada". Senão "Não visualizada".

**Linha do tempo** (`acessorias_entrega_eventos`, substituída com a fotografia): tipos `status` (de → para, só situações conhecidas; `com_anexo`), `envio` (canal `agendamento`, `email`, `whatsapp`, `email_whatsapp`; linha sem data usa o `Data` do comentário), `visualizacao` (`link_email`), `anexo`, `outro` (linha não reconhecida, só a data). Evento sem data válida é descartado. `enviada_em`/`canal_envio` = último envio do histórico (não substitui `EntDtEntrega`: o alerta "guia não lida" continua contando de `enviado_em`).

**LGPD (regra dura):** do histórico só saem datas/horas, tipo, situação, canal e se houve anexo. **Nunca** nome, e-mail, telefone/WhatsApp, IP, nome de arquivo ou texto livre — nem no banco, nem em log, nem em exceção, nem na tela. O `InterpretadorHistorico` é puro e nunca lança; `EntregaAcessorias` não guarda o texto cru. Testes usam só dados fictícios e verificam que a saída serializada, o banco e o HTML não contêm '@', telefone, IP nem o nome fictício.

Nunca misture os três marcos: **envio** (`EntDtEntrega`; histórico: "Guia enviada") ≠ **prazo** (`EntDtPrazo`/`EntDtAtraso`) ≠ **resposta** (`EntGuiaLida`/"acessou o arquivo"/detecção).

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

`empresa | cnpj | serviço | competência | [DP] status | [DP] prazo | [DP] conclusão | [DP] responsável | [ACS] prazo técnico | [ACS] atraso a partir de | [ACS] enviado em (+ enviada em/canal, entregue por) | [ACS] guia lida | [ACS] visualização (+ linha do tempo) | [ACS] status | situação do cruzamento`

- Deixe explícito em cada coluna se o dado veio do **DP** (interno) ou do **Acessórias**.
- No chat, siga as instruções do MCP: nada de JSON cru; use o `layout`/markdown ou tabela.
- CNPJ é dado de cliente: relatórios exportados ficam fora do git (ex.: `database/seeds/private/` ou scratchpad).

## Pontos em aberto
- Significado de `EntDtPrazo` × `EntDtAtraso` (técnico × legal); prazo para cobrar guia não lida (§6c).
- Data de leitura do cliente: a API não tem campo próprio; usamos o histórico ("acessou o arquivo") e a detecção entre sincronizações (ver acima). Leitura por outro meio (app, portal) não tem data no Acessórias.
- Se for virar funcionalidade do sistema (comando `dp:conferir-acessorias` ou tela), seguir o fluxo `especialista-dp` → `dev-laravel` → `revisor-qualidade`, com cliente HTTP só de `GET` e teste garantindo que nenhuma chamada de escrita existe.
