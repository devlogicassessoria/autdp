---
name: integracao-onvio
description: Como os avisos do Onvio (e-mails da Thomson Reuters) viram pendências no Logic DP — leitura do e-mail, mapeamento de tipos, eventos, cliente, idempotência e tela de notificações. Use ao mexer no fluxo n8n, nas tabelas da integração (onvio_*) ou na aba de notificações.
---

# Integração Onvio → n8n → Logic DP

Contrato completo: `docs/integracao-onvio-n8n.md`. Exemplos reais (anonimizar antes de usar em teste): `exemplos-emails.md` nesta pasta.

## Leitura do e-mail
- Remetente: `brasil@thomsonreuters.com`. Filtro Gmail do fluxo: `from:thomsonreuters.com onvio`.
- Link: `https://onvio.com.br/br-portal-do-cliente/service-requesting/<tipo>/<subtipo>?id=<ID>` → `onvio_id` (32 hex, maiúsculo), tipo e subtipo.
- Evento pelo texto: "foi cadastrada" → `cadastrada`; "um trâmite" → `tramite`; "foi concluída" → `concluida`; outro → `outro`.
- Cliente: texto entre "para o cliente"/"para a empresa" e o ponto antes de "Clique".
- Título: entre "solicitação de" e "foi …", sem os prefixos "serviço", "aviso prévio de férias", "cálculo de férias".

## Mapeamento de tipos (caminho do link)
| Caminho | Tipo |
|---|---|
| `vacation` | Férias (`prior-notice` = aviso prévio de férias) |
| `termination` | Rescisão (`calculation` = cálculo) |
| `payroll-registration` | Admissão / Cadastro (`employee` = cadastro de empregado) |
| `leave`, `absence`, `removal` | Afastamento — **não confirmado**, ajustar com o 1º e-mail real |
| `payroll-entries` | Lançamento de rubricas — **não confirmado** |
| outro | `Outros (<caminho>)` → revisar e incluir no mapa |

## Status gravado
`cadastrada` → "Aguardando escritório" · `tramite` → "Nova movimentação" · `concluida` → "Concluída" · `outro` → "Verificar".
O aviso de trâmite não diz se foi o cliente ou o analista: "Nova movimentação" exige conferência humana (botão "Conferido" grava `lida`, `lida_por`, `lida_em`).

## Cliente
Normalizar (sem acento, maiúsculas, sem LTDA/ME/EPP/EIRELI/S.A/MATRIZ/FILIAL) e comparar com `empresas.razao_social` normalizada: igual → ok; senão prefixo em qualquer direção. Um candidato → `cliente_ok = true`; vários → `cod_cliente` com candidatos separados por `|` e `cliente_ok = false` ("cliente a confirmar" na tela, a pessoa escolhe e o sistema grava o vínculo).

## Idempotência
- `onvio_eventos.message_id` único.
- `onvio_solicitacoes` upsert por `onvio_id`; `aberta_em` só no evento `cadastrada`.

## Ligação com as solicitações do DP
Ao conferir uma pendência de férias, rescisão ou admissão, o sistema oferece "Criar solicitação" com tipo, empresa, `recebida_em = aberta_em` (ou data do evento) e `onvio_id` preenchidos — o prazo é calculado pela skill `regras-prazos-dp`.

## Estado atual (27/11/2026)
- No Logic DP: função `logic_dp.registrar_evento_onvio(jsonb)` (idempotência, casamento de cliente e upsert), papel `n8n_writer` só com EXECUTE, telas `/onvio`, sino e "Criar solicitação no DP", comando `dp:importar-onvio` para as Data tables. Testes em `tests/Feature/Onvio` com `tests/Fixtures/onvio/`.
- Gravação pelo **endpoint HTTPS** `POST /api/integracao/onvio/eventos` (decisão de 27/11/2026: o n8n está em outro servidor e o banco não tem porta pública). Um aviso por chamada; header `Authorization: Bearer <token>`; no `.env` só `ONVIO_API_TOKEN_SHA256` (gerado com `php artisan dp:token-onvio`); 503 sem hash, 401, 413 (> 32 KB; Caddy barra antes do PHP), 422 (forma ou recusa da função), 429 (falhas de auth: 20/min por IP; autenticados: 120/min pelo token), 500 genérico. O endpoint só valida a forma e chama a função — regras do aviso continuam nela. Logs só com status, resultado, `onvio_id` e `evento`. Código: `routes/api.php`, `app/Http/Middleware/AutenticarIntegracaoOnvio.php`, `app/Http/Controllers/Integracao/RegistrarEventoOnvioController.php`; testes em `tests/Feature/Onvio/EndpointOnvioTest.php`.
- No n8n: o fluxo `QqI1ukYVbsE3Um0S` **continua gravando nas Data tables** até o deploy. Passo a passo da troca (nó HTTP Request com credencial Header Auth) em `docs/integracao-onvio-n8n.md` ("Troca para o endpoint"); código novo do nó em `integracao/n8n/interpretar-email-onvio.js`. Nó Postgres direto só se o n8n estiver no mesmo servidor/rede Docker.
