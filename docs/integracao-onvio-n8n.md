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
- **Hoje grava em Data tables do n8n** (`dp_clientes`, `dp_onvio_solicitacoes`, `dp_onvio_eventos`). Na troca (fase 5), o fluxo passa a chamar a função `logic_dp.registrar_evento_onvio` (ver abaixo).

## Gravação: função `logic_dp.registrar_evento_onvio(jsonb)` (fase 4)
O n8n **não grava tabelas**: o nó "Interpretar" (código em `integracao/n8n/interpretar-email-onvio.js`) monta o JSON abaixo e um nó Postgres executa `SELECT logic_dp.registrar_evento_onvio($1::jsonb)` (nome qualificado: o papel do n8n não tem o schema no search_path). As tabelas `onvio_solicitacoes` e `onvio_eventos` ficam no schema `logic_dp`, junto com o resto do sistema. A função (SECURITY DEFINER, migration `2026_11_23_130000`) garante:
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

## Troca para o Postgres (no deploy — fase 5)
Decisão de 23/11/2026: o fluxo ativo **continua gravando nas Data tables** até o Postgres do Logic DP estar acessível pelo n8n. Na troca:
1. Servidor: `php artisan migrate`; `ALTER ROLE n8n_writer LOGIN PASSWORD '...'`; liberar o acesso do IP do n8n ao Postgres (TLS).
2. n8n: exportar as Data tables `dp_onvio_eventos` e `dp_onvio_solicitacoes` (JSON) no mesmo momento e importar: `php artisan dp:importar-onvio --eventos=eventos.json --solicitacoes=solicitacoes.json --conferir-concluidas` (idempotente; mantém a conferência do export; os arquivos têm nomes de clientes — apagar depois).
3. n8n, fluxo `QqI1ukYVbsE3Um0S`: criar credencial Postgres com `n8n_writer`; remover o nó "Carregar carteira de clientes"; colar `integracao/n8n/interpretar-email-onvio.js` no nó "Interpretar e-mail do Onvio" (ligado direto ao filtro); trocar "Registrar evento", "É nova solicitação?", "Gravar nova solicitação" e "Atualizar solicitação" por **um** nó Postgres "Executar consulta": `SELECT logic_dp.registrar_evento_onvio($1::jsonb) AS resultado` com parâmetro `{{ JSON.stringify($json) }}`.
   No nó Postgres: "Query Batching" = **Independently** e "On Error" = **Continue (using error output)**, ligando a saída de erro a um aviso (ex. e-mail ao gerente) — um aviso inválido não pode derrubar os demais do lote (o gatilho do Gmail não relê). Conferir que o parâmetro vai inteiro (um único valor, não separado por vírgulas).
4. Testar com um aviso real (pin data) antes de publicar. Conferir que `message_id` sai do mesmo campo que o fluxo antigo gravava (`metadata['message-id']`), senão import e fluxo novo duplicam eventos. Rodar o import de novo com `--conferir-concluidas` para pegar o que chegou entre o export e a publicação (não duplica).
5. Depois de uma semana estável, arquivar as Data tables.

O código do nó não foi executado neste ambiente (sem Node.js): validar no n8n no passo 4.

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
- **Sino** (topo, atualiza a cada minuto): contador de `lida = false` e os últimos avisos.
- **Pendências do Onvio** (`/onvio`): não concluídas no Onvio, ordenadas pelo tempo parado; filtros (não conferidas, cliente a confirmar, todas; responsável; busca); destaque quando passou do 1º dia útil após o último evento sem conclusão; ações "Conferido" (grava `lida`, `lida_por`, `lida_em`), "Abrir no Onvio" e "Criar solicitação no DP".
- **Cliente a confirmar**: escolher entre os candidatos (ou qualquer empresa da carteira) e gravar o vínculo (histórico na empresa, `vinculo_onvio`). Trocar vínculo já confirmado: só gerente.
- **Criar solicitação no DP** (`/solicitacoes?onvio=ID`): tipo (Férias→férias, Rescisão→rescisão, Admissão/Cadastro→admissão, Afastamento, Lançamento de rubricas; outros→outra), empresa (se confirmada), título, canal Onvio e `recebida_em` = data de abertura (ou do último evento) pré-preenchidos; grava `solicitacoes.onvio_id` e marca o aviso como conferido. Um aviso vira no máximo uma solicitação.
- Gerente e colaborador agem; visualizador só consulta.

## Segurança
- Usuário de banco `n8n_writer`: só `USAGE` no schema `logic_dp` e `EXECUTE` em `logic_dp.registrar_evento_onvio(jsonb)`. **Não** conceder SELECT/INSERT/UPDATE em tabelas (nem em `empresas`): a função faz o casamento de cliente.
- Não guardar corpo de e-mail nem anexos.
- Credencial Google (OAuth) do agente fica só no n8n.
