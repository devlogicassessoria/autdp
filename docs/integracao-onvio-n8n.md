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
- **Hoje grava em Data tables do n8n** (`dp_clientes`, `dp_onvio_solicitacoes`, `dp_onvio_eventos`). Na fase de integração, trocar por nós Postgres apontando para `integracao.*` e ler a carteira de `dp.empresas`.

## Contrato — `integracao.onvio_solicitacoes`

| Coluna | Conteúdo |
|---|---|
| `onvio_id` | ID da solicitação no Onvio (32 hex, maiúsculo) — chave |
| `tipo` / `subtipo` | Férias / Aviso prévio de férias; Rescisão / Cálculo; Admissão / Cadastro / Cadastro de empregado; Afastamento; Lançamento de rubricas; `Outros (<caminho>)` |
| `titulo` | Título informado no Onvio |
| `cliente_onvio` | Nome do cliente como veio no e-mail |
| `cod_cliente` / `cliente_ok` | Código da empresa se identificada; senão candidatos separados por `|` e `cliente_ok = false` |
| `responsavel` | Analista (ou responsável de rescisões, para rescisão) |
| `status` | Aguardando escritório · Nova movimentação · Concluída · Verificar |
| `ultimo_evento` / `ultimo_evento_em` | cadastrada · tramite · concluida · outro |
| `aberta_em` | Data do evento "cadastrada" (não é sobrescrita) |
| `link` | Link direto para a solicitação no Onvio |
| `lida`, `lida_por`, `lida_em` | Conferência pelo DP (escrito pelo sistema, não pelo n8n). Novo evento volta `lida = false` |

`integracao.onvio_eventos`: uma linha por e-mail (`message_id` único), com os mesmos campos descritivos e `recebido_em`.

## Telas no Logic DP
- **Sino de notificações**: contador de `lida = false`; lista dos últimos eventos.
- **Pendências do Onvio**: não concluídas, ordenadas pelo tempo parado, com filtro por analista e destaque para o que passou do 1º dia útil; ação "Conferido" e "Criar solicitação no DP".
- **Cliente a confirmar**: escolher entre os candidatos e gravar o vínculo.

## Segurança
- Usuário de banco `n8n_writer` com acesso só ao schema `integracao` (e SELECT restrito em `dp.empresas`).
- Não guardar corpo de e-mail nem anexos.
- Credencial Google (OAuth) do agente fica só no n8n.
