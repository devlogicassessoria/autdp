# Modelo de dados

DDL completo: `database/schema.sql` (testado em PostgreSQL 16). Dois schemas:
- `dp` — o sistema em si (escrito pela aplicação Laravel).
- `integracao` — dados vindos de fora (escrito pelo n8n com o usuário `n8n_writer`).
- `public` — só infraestrutura do Laravel (`migrations`, `sessions`, `cache`, `jobs`, `password_reset_tokens`). Não existe `public.users`: a autenticação usa `dp.usuarios`.

A conexão usa `search_path = dp,integracao,public` e `timezone = America/Sao_Paulo` (o `current_date` da view de atraso depende disso). Toda FK tem índice.

## Visão geral

```
dp.usuarios ──< dp.empresas (analista_id, resp_rescisao_id)
dp.servicos ──< dp.servico_etapas
dp.empresas ──< dp.empresa_servico_excecoes >── dp.servicos
dp.competencias ──< dp.registros >── dp.empresas, dp.servicos
dp.registros ──< dp.registro_etapas >── dp.servico_etapas
dp.empresas ──< dp.solicitacoes ──< dp.solicitacao_etapas   (modelo: dp.solicitacao_modelo_etapas)
dp.solicitacoes.onvio_id ── integracao.onvio_solicitacoes.onvio_id ──< integracao.onvio_eventos
dp.historico (auditoria de tudo)
dp.feriados (calendário de dias úteis)
```

## Tabelas

| Tabela | Para que serve | Pontos de atenção |
|---|---|---|
| `dp.usuarios` | Login, papel (gerente/colaborador/visualizador) e quem aparece como analista | Autenticação do Laravel aponta para cá |
| `dp.empresas` | Carteira do DP | `codigo` = código Domínio, ou D01..Dnn para domésticas (`codigo_dominio = false`). `tipo_folha` define prazos e serviços. `revisar` vazio = cadastro conferido |
| `dp.servicos` | Catálogo de obrigações | `regra_prazo` em JSON; `mes_competencia` preenchido = anual; `tipos_aplicaveis` |
| `dp.servico_etapas` | Checklist de cada serviço | `tipo_folha` preenchido = etapa específica (ex. doméstica no eSocial); `indica_entrega` marca a etapa de entrega |
| `dp.empresa_servico_excecoes` | Serviço que não se aplica a uma empresa específica | Decisão da gerência, com motivo |
| `dp.feriados` | Dias não úteis | Mantida pela gerência; base de todo cálculo de prazo |
| `dp.competencias` | Mês de trabalho, aberta/fechada | `referencia` sempre dia 1 |
| `dp.registros` | **Coração do sistema**: 1 linha por empresa × serviço × competência | Único por (competência, empresa, serviço). CHECK: concluída exige entrega confirmada e data; aguardando documentação exige pendência |
| `dp.registro_etapas` | Etapas marcadas de cada registro | |
| `dp.solicitacoes` | Demandas avulsas (admissão, férias, rescisão, 13º avulso, afastamento, rubricas) | Prazo nulo enquanto a documentação está incompleta; `onvio_id` liga ao aviso do Onvio |
| `dp.solicitacao_etapas` | Checklist da solicitação | Copiado do modelo do tipo na criação; `indica_entrega` marca a etapa de entrega |
| `dp.solicitacao_modelo_etapas` | Modelo de checklist por tipo de solicitação | Carga em `database/seeds/solicitacao_etapas.sql` |
| `dp.historico` | Auditoria | Toda mudança de status, responsável, etapa, cadastro e competência |
| `integracao.onvio_solicitacoes` | Situação atual de cada solicitação no Onvio | Upsert por `onvio_id` pelo n8n; `lida*` preenchidos pelo DP |
| `integracao.onvio_eventos` | Cada aviso recebido | `message_id` único (idempotência) |

## Trigger
- `dp.bloquear_competencia_fechada` (em `dp.registros` e `dp.registro_etapas`): recusa INSERT/UPDATE/DELETE quando a competência está fechada. É a segunda barreira, além da `RegistroPolicy`. Para corrigir algo, a gerência reabre a competência (com justificativa no histórico).

## Funções
- `integracao.registrar_evento_onvio(jsonb)` — única porta de escrita do n8n (SECURITY DEFINER; papel `n8n_writer` só executa). Ver `docs/integracao-onvio-n8n.md`.
- `integracao.normalizar_nome(text)` — nome sem acento, maiúsculo, sem LTDA/ME/EPP/EIRELI/S.A/MATRIZ/FILIAL (casamento de cliente).

## Visões
- `dp.v_registros_situacao` — acrescenta `situacao` com `em_atraso` calculado.
- `dp.v_pendencias_onvio` — avisos do Onvio não concluídos, com a empresa vinculada quando o cliente foi identificado.

## Volume esperado
~175 empresas × 9 serviços × 12 competências ≈ 19 mil registros/ano, mais algumas centenas de solicitações e milhares de eventos do Onvio. Postgres com os índices definidos atende com folga.
