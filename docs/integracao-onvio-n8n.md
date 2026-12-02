# Integração Onvio → n8n → Logic DP

## Por que por e-mail
O Onvio não oferece API para as solicitações do Departamento Pessoal (a API publicada cobre dados de cliente, integração de documentos e notas). O próprio Onvio, porém, envia **notificações de escritório** por e-mail a cada nova solicitação, trâmite, conclusão e atribuição de responsável. A integração lê esses e-mails. Raspagem do portal está descartada, salvo aprovação expressa e confirmação de que os termos da Thomson Reuters permitem.

## Configuração no Onvio (feita em 20/11/2026)
- Usuário de escritório dedicado (agente), e-mail **agentelogicbot@gmail.com**, vinculado ao departamento **Pessoal**, com permissão no módulo Solicitações de Serviço.
- ONVIO Portal do Cliente > Configurações > Notificações do Escritório > agente: e-mail ligado para nova solicitação, trâmite realizado, trâmite concluído e atribuição de responsável, abrangência **"Todos os usuários"**.
- Limitação conhecida: o e-mail de trâmite **não informa o autor** (cliente ou analista). Trâmites feitos pela Domínio (ex. cálculo de férias) aparentemente não geram e-mail — confirmar em teste.

## Fluxo n8n
- Instância: n8n.logicassessoria.online — workflow **"DP - Notificações do Onvio"** (id `QqI1ukYVbsE3Um0S`), ativo desde 23/11/2026.
- Gatilho Gmail (OAuth, credencial do agente), a cada minuto, filtro `from:thomsonreuters.com onvio`, lidos e não lidos.
- Etapas: filtrar e-mails com link `service-requesting` → carregar carteira → interpretar (tipo, evento, cliente, título, responsável) → registrar evento → upsert da solicitação.
- **Hoje grava em Data tables do n8n** (`dp_clientes`, `dp_onvio_solicitacoes`, `dp_onvio_eventos`). Na troca (fase 5), o fluxo passa a enviar cada aviso ao endpoint HTTPS do Logic DP, que chama a função `logic_dp.registrar_evento_onvio` (ver abaixo).

## Gravação: função `logic_dp.registrar_evento_onvio(jsonb)` (fase 4)
O n8n **não grava tabelas**: o nó "Interpretar" (código em `integracao/n8n/interpretar-email-onvio.js`) monta o JSON abaixo e o envia ao endpoint `POST /api/integracao/onvio/eventos` (seção seguinte), que executa a função. (Alternativa só para n8n no mesmo servidor/rede Docker: nó Postgres com `SELECT logic_dp.registrar_evento_onvio($1::jsonb)` — nome qualificado, o papel do n8n não tem o schema no search_path.) As tabelas `onvio_solicitacoes` e `onvio_eventos` ficam no schema `logic_dp`, junto com o resto do sistema. A função (SECURITY DEFINER, migration `2026_11_23_130000`) garante:
- **Idempotência:** o mesmo e-mail (`message_id`) não gera dois eventos; sem `message_id`, usa uma chave derivada de `onvio_id + evento + recebido_em`. Retorna `registrado` ou `duplicado`.
- **Upsert por `onvio_id`;** `aberta_em` só no evento `cadastrada`, nunca sobrescrito.
- **Ordem:** evento mais antigo que chega atrasado não muda status nem conferência. Evento novo volta `lida = false`.
- **Cliente:** casado com `empresas` (ativas) por nome normalizado (`normalizar_nome`: sem acento, maiúsculas, sem LTDA/ME/EPP/EIRELI/S.A/MATRIZ/FILIAL); igual, senão prefixo. Um candidato → `cliente_ok`; vários → candidatos em `cod_cliente` separados por `|`. **Cliente já confirmado (pelo casamento ou pelo DP) nunca é sobrescrito.**
- **Responsável:** analista da empresa, para todos os tipos, inclusive rescisão (decisão do DP em 24/11/2026; migration `2026_11_24_110000`).
- Recusa `onvio_id` fora do padrão (32 hex), link fora de `https://onvio.com.br/br-portal-do-cliente/service-requesting/`, data inválida ou no futuro (> agora + 1 dia).
- Evento atrasado (mais antigo que o último) não muda status, conferência, tipo, título, cliente nem link — só preenche o que estiver vazio.
- Candidatos com mais de 80 caracteres: `cod_cliente` fica vazio (escolha pela carteira inteira).
- Casamento por prefixo com um único candidato confirma o cliente automaticamente (regra da skill). *A coordenação pode preferir exigir confirmação humana nesse caso.*

Entrada (JSON): `onvio_id`, `evento` (cadastrada · tramite · concluida · outro), `tipo`, `subtipo`, `titulo`, `cliente_onvio`, `recebido_em` (ISO 8601), `link`, `assunto`, `message_id`. Exemplos fictícios em `tests/Fixtures/onvio/`.

**Permissões:** papel `n8n_writer` com `USAGE` no schema `logic_dp` e `EXECUTE` só nessa função — não lê nem grava tabelas diretamente (teste em `tests/Feature/Onvio`). A migration cria o papel `NOLOGIN`; a senha é definida só no servidor: `ALTER ROLE n8n_writer LOGIN PASSWORD '...';` (se o usuário da aplicação não puder criar papéis, o DBA cria e repete os GRANTs de `database/schema.sql`).

## Gravação pelo endpoint (recomendado — decisão de 27/11/2026)
O n8n roda em outro servidor (n8n.logicassessoria.online) e o Postgres do Logic DP **não tem porta pública**. Por isso o n8n envia cada aviso por HTTPS ao Logic DP. O endpoint só autentica, valida a forma e repassa à função acima: idempotência, casamento de cliente, responsável, ordem dos eventos e validações continuam dentro dela (as regras do DP não mudam).

- **URL:** `POST https://autdp.logicassessoria.online/api/integracao/onvio/eventos` — **um aviso por requisição**.
- **Headers:** `Authorization: Bearer <token>` e `Content-Type: application/json`.
- **Corpo:** exatamente o JSON da função (`onvio_id`, `evento`, `tipo`, `subtipo`, `titulo`, `cliente_onvio`, `recebido_em`, `link`, `assunto`, `message_id`). Outras chaves são ignoradas. Máximo 32 KB.
- **Validação de forma** (antes da função): `onvio_id` 32 hex; `evento` em cadastrada · tramite · concluida · outro; `link` começando por `https://onvio.com.br/br-portal-do-cliente/service-requesting/`; `recebido_em` data válida; demais campos texto (ou nulos/ausentes) com tamanho máximo (tipo 100, subtipo 150, título 500, cliente 300, assunto 500, message_id 250, link 500).
- **Token:** gerado no servidor com `php artisan dp:token-onvio` (32 bytes aleatórios, base64url). O comando mostra o token **uma vez** (vai para a credencial do n8n) e a linha `ONVIO_API_TOKEN_SHA256=...` (vai para o `.env` do servidor). O servidor guarda só o hash. Gerar de novo invalida o anterior (trocar no `.env` e no n8n).

Exemplo (token fictício):

```http
POST /api/integracao/onvio/eventos HTTP/1.1
Host: autdp.logicassessoria.online
Authorization: Bearer Zm9vYmFyLXRva2VuLWZpY3RpY2lvLW5hby11c2FyLTAx
Content-Type: application/json

{"onvio_id":"7B4B073A38514C699F4DFDC30D13848C","evento":"cadastrada","tipo":"Férias","subtipo":"Aviso prévio de férias","titulo":"SOLICITAÇÃO DE TESTE","cliente_onvio":"ACME ASSESSORIA EMPRESARIAL LTDA","recebido_em":"2026-11-21T13:00:00.000Z","link":"https://onvio.com.br/br-portal-do-cliente/service-requesting/vacation/prior-notice?id=7B4B073A38514C699F4DFDC30D13848C","assunto":"Nova solicitação no Onvio","message_id":"<msg-1@exemplo.invalid>"}
```

Respostas (sempre JSON, sem cookie nem sessão):

| HTTP | Corpo | O que fazer no n8n |
|---|---|---|
| 200 | `{"resultado":"registrado"}` ou `{"resultado":"duplicado"}` | ok (duplicado = e-mail já recebido; não é erro) |
| 401 | `{"erro":"não autorizado"}` | token ausente ou errado: conferir a credencial (não repetir) |
| 413 | `{"erro":"corpo grande demais"}` (ou página do Caddy, acima de 32 KB) | não repetir; avisar |
| 422 | `{"erro":"aviso inválido","campos":[...]}` ou `{"erro":"aviso recusado pela função de registro","motivo":"..."}` | aviso fora do contrato: não repetir; avisar o gerente |
| 429 | `{"erro":"limite de requisições excedido"}` + `Retry-After` | repetir depois. Dois limites: pedidos com o token válido, 120/min contados pelo token (`ONVIO_API_LIMITE_POR_MINUTO`); tentativas sem token válido (401/503), 20/min por IP (`ONVIO_API_LIMITE_FALHAS_POR_MINUTO`) — essas não consomem o limite do n8n |
| 503 | `{"erro":"integração não configurada"}` | falta `ONVIO_API_TOKEN_SHA256` no servidor: repetir depois e avisar |
| 500 | `{"erro":"erro interno"}` | repetir depois; se persistir, avisar |

As respostas de erro nunca repetem o conteúdo do aviso. O log do Logic DP registra só status, resultado, `onvio_id` e `evento` (nunca cliente, título, assunto, link nem token).

### Nó HTTP Request no n8n
- **Method:** POST · **URL:** `https://autdp.logicassessoria.online/api/integracao/onvio/eventos`.
- **Authentication:** Generic Credential Type → **Header Auth**; credencial "Logic DP - avisos Onvio" com Name `Authorization` e Value `Bearer <token>` (o token do `dp:token-onvio`; só nessa credencial, nunca no fluxo).
- **Send Body:** JSON, "Using JSON" = `{{ JSON.stringify($json) }}` — a saída do nó "Interpretar e-mail do Onvio", um item por execução do nó (o HTTP Request já faz uma chamada por item; sem "Batching" agrupando itens num corpo só).
- **Options → Response:** formato JSON. **Timeout:** 30 s.
- **Settings:** "Retry On Fail" ligado (3 tentativas, 5 s entre elas) — para 429 e 5xx. O n8n repete qualquer erro, inclusive 401/422; é inofensivo (a função é idempotente pelo `message_id`), só atrasa o aviso de erro. **On Error:** "Continue (using error output)", com a saída de erro ligada ao nó Code "Falha no envio", que marca a execução como erro com só `onvio_id` e status HTTP (sem dados do e-mail). Aviso por e-mail ao gerente: opcional, por um fluxo de erro (Error Trigger) do n8n. Assim um aviso recusado não derruba os demais do lote (o gatilho do Gmail não relê).

## Troca para o endpoint (no deploy — fase 5)
Decisão de 23/11/2026: o fluxo ativo **continua gravando nas Data tables** até o Logic DP estar no ar. Decisão de 27/11/2026: a troca usa o **endpoint HTTPS** (acima), **sem publicar a porta do Postgres**. Na troca:
1. Servidor: deploy (`scripts/deploy.sh`, que aplica as migrations); `docker compose exec app php artisan dp:token-onvio`; colar a linha `ONVIO_API_TOKEN_SHA256=...` no `.env` e rodar `scripts/deploy.sh` de novo (ou `docker compose up -d app && docker compose exec app php artisan optimize`). Conferir com `curl` (exemplo acima, token real) que responde 200 — e que sem token responde 401.
2. n8n: exportar as Data tables `dp_onvio_eventos` e `dp_onvio_solicitacoes` (JSON) no mesmo momento e importar: `php artisan dp:importar-onvio --eventos=eventos.json --solicitacoes=solicitacoes.json --conferir-concluidas` (idempotente; mantém a conferência do export; os arquivos têm nomes de clientes — apagar depois).
3. n8n, fluxo `QqI1ukYVbsE3Um0S`: criar a credencial **Header Auth** com o token; remover o nó "Carregar carteira de clientes"; colar `integracao/n8n/interpretar-email-onvio.js` no nó "Interpretar e-mail do Onvio" (ligado direto ao filtro); trocar "Registrar evento", "É nova solicitação?", "Gravar nova solicitação" e "Atualizar solicitação" por **um** nó **HTTP Request** configurado como em "Nó HTTP Request no n8n" (retry, On Error com saída de erro para o aviso ao gerente).
4. Testar com um aviso real (pin data) antes de publicar. Conferir que `message_id` sai do mesmo campo que o fluxo antigo gravava (`messageId` do Gmail, ex. `<...@onvio.com>`), senão import e fluxo novo duplicam eventos. Rodar o import de novo com `--conferir-concluidas` para pegar o que chegou entre o export e a publicação (não duplica).
5. Depois de uma semana estável, arquivar as Data tables.

**Alternativa (só se o n8n estiver no mesmo servidor/rede Docker do Logic DP):** nó Postgres "Executar consulta" com `SELECT logic_dp.registrar_evento_onvio($1::jsonb) AS resultado`, parâmetro `{{ JSON.stringify($json) }}` (um único valor), credencial com o papel `n8n_writer` (`ALTER ROLE n8n_writer LOGIN PASSWORD '...'`), host `db` na rede `logic-dp_default`, "Query Batching" = Independently e "On Error" = Continue (using error output). Nunca publicar a porta 5432 para isso.

27/11/2026: fluxo trocado e publicado (nós de Data table e "Carregar carteira de clientes" removidos; "Enviar ao Logic DP" + "Falha no envio"). O código de `integracao/n8n/interpretar-email-onvio.js` é o que rodava em produção sem o casamento com a carteira; testado no n8n com um aviso real (mesma saída do fluxo antigo, mesmo `message_id`).

## Contrato — `onvio_solicitacoes`

| Coluna | Conteúdo |
|---|---|
| `onvio_id` | ID da solicitação no Onvio (32 hex, maiúsculo) — chave |
| `tipo` / `subtipo` | Férias / Aviso prévio de férias; Rescisão / Cálculo; Admissão / Cadastro / Cadastro de empregado; Afastamento; Lançamento de rubricas; `Outros (<caminho>)` |
| `titulo` | Título informado no Onvio |
| `cliente_onvio` | Nome do cliente como veio no e-mail |
| `cod_cliente` / `cliente_ok` | Código da empresa se identificada; senão candidatos separados por `|` e `cliente_ok = false` |
| `responsavel` | Analista da empresa (todos os tipos, inclusive rescisão) |
| `status` | Aguardando escritório · Nova movimentação · Concluída · Verificar |
| `ultimo_evento` / `ultimo_evento_em` | cadastrada · tramite · concluida · outro |
| `aberta_em` | Data do evento "cadastrada" (não é sobrescrita) |
| `link` | Link direto para a solicitação no Onvio |
| `lida`, `lida_por`, `lida_em` | Conferência pelo DP (escrito pelo sistema, não pelo n8n). Novo evento volta `lida = false` |

`onvio_eventos`: uma linha por e-mail (`message_id` único), com os mesmos campos descritivos e `recebido_em`.

## Telas no Logic DP (implementadas em 23/11/2026)
- **Sino** (topo, atualiza a cada 30s): o número mostra os avisos **não vistos por aquele usuário** — `ultimo_evento_em` depois de `usuarios.onvio_visto_em`. Visualizar = abrir a tela `/onvio` (e cada atualização automática dela, enquanto a pessoa está lá) ou clicar no sino; grava o evento mais novo já registrado (não o relógio, por causa do atraso de leitura do n8n) e zera só para quem visualizou. A conferência ("Conferido", `lida`) não muda: o menu do sino e a tela continuam com o total "Não conferidas". (30/11/2026)
- **Pop-up de alerta** (canto inferior direito, todas as telas): aviso novo detectado no poll do sino, ou na primeira tela da sessão se houver não vistos. Mostra quantos e até 3 (tipo, cliente, evento e horário — sem o título, que pode ter nome de empregado), "Ver no Onvio" e "Fechar"; fica aberto até a pessoa agir. Nunca move o foco (anunciado por `role="alert"`); Esc fecha só com o foco dentro dele. Na tela `/onvio` não aparece. (ajustes de 02/12/2026) Não repete os mesmos avisos: a sessão guarda o `ultimo_evento_em` mais novo já alertado (`onvio_alerta_em`). Opcional: alerta do navegador (Notification API) com a aba em segundo plano, se a pessoa permitir no botão do pop-up; o texto leva só a quantidade e os tipos.
- **Pendências do Onvio** (`/onvio`): não concluídas no Onvio, ordenadas pelo tempo parado; filtros (não conferidas, cliente a confirmar, todas; responsável; busca); destaque quando passou do 1º dia útil após o último evento sem conclusão; ações "Conferido" (grava `lida`, `lida_por`, `lida_em`), "Abrir no Onvio" e "Criar solicitação no DP".
- **Cliente a confirmar**: escolher entre os candidatos (ou qualquer empresa da carteira) e gravar o vínculo (histórico na empresa, `vinculo_onvio`). Trocar vínculo já confirmado: só gerente.
- **Criar solicitação no DP** (`/solicitacoes?onvio=ID`): tipo (Férias→férias, Rescisão→rescisão, Admissão/Cadastro→admissão, Afastamento, Lançamento de rubricas; outros→outra), empresa (se confirmada), título, canal Onvio e `recebida_em` = data de abertura (ou do último evento) pré-preenchidos; grava `solicitacoes.onvio_id` e marca o aviso como conferido. Um aviso vira no máximo uma solicitação.
- Gerente e colaborador agem; visualizador só consulta.

## Segurança
- Endpoint: token só no n8n (credencial Header Auth); no servidor fica só o SHA-256 (`ONVIO_API_TOKEN_SHA256`), comparado em tempo constante. Sem o hash configurado o endpoint responde 503 (fail closed). Limites separados: falhas de autenticação por IP (20/min; estourou, 429) e pedidos autenticados pelo token (120/min), para quem erra o token não travar o n8n; corpo até 32 KB (Caddy barra antes do PHP; o PHP confere também o `Content-Length`); sem CORS (chamada servidor a servidor); rota no grupo `api` (sem sessão, cookie nem CSRF). Logs só com status, resultado, `onvio_id` e `evento`.
- O banco não publica porta: o n8n de outro servidor só usa o endpoint.
- Usuário de banco `n8n_writer`: só `USAGE` no schema `logic_dp` e `EXECUTE` em `logic_dp.registrar_evento_onvio(jsonb)`. **Não** conceder SELECT/INSERT/UPDATE em tabelas (nem em `empresas`): a função faz o casamento de cliente.
- Não guardar corpo de e-mail nem anexos.
- Credencial Google (OAuth) do agente fica só no n8n.
