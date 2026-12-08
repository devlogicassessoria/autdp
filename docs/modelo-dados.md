# Modelo de dados

DDL completo: `database/schema.sql` (testado em PostgreSQL 16 e 18). **Um único schema** (`DB_SCHEMA`, padrão `logic_dp`) guarda tudo:
- as tabelas do sistema (escritas pela aplicação Laravel);
- as tabelas da integração com o Onvio (`onvio_solicitacoes`, `onvio_eventos`), escritas pelo n8n só por meio da função `registrar_evento_onvio`;
- as tabelas da conferência com o Acessórias (`acessorias_*`), fotografia somente leitura gravada pelo comando de sincronização do próprio sistema;
- a infraestrutura do Laravel (`migrations`, `sessions`, `cache`, `jobs`, `password_reset_tokens`). Não existe `users`: a autenticação usa `usuarios`.

Na máquina de desenvolvimento o schema fica no banco compartilhado `projetosdev` (que tem schemas de outros projetos — nunca tocar neles); os testes usam o schema `logic_dp_test` no mesmo banco. No servidor, o banco é o do contêiner `db`, com o mesmo schema `logic_dp`.

O código **não** qualifica nomes com schema: a conexão usa `search_path = <DB_SCHEMA>` (só ele — `migrate:fresh` apaga tudo o que estiver no search_path) e `timezone = America/Sao_Paulo` (o `current_date` da view de atraso depende disso). As funções fixam `search_path = <schema>, pg_temp`. O schema é criado por `php artisan dp:criar-schema` antes das migrations. Toda FK tem índice.

## Visão geral

```
usuarios ──< usuario_visibilidade >── servicos
usuarios ──< empresas (analista_id — o analista faz todas as obrigações, inclusive rescisões; desde 24/11/2026 não há responsável separado)
servicos ──< servico_etapas
empresas ──< empresa_servico_excecoes >── servicos
competencias ──< registros >── empresas, servicos
registros ──< registro_etapas >── servico_etapas
empresas ──< solicitacoes ──< solicitacao_etapas   (modelo: solicitacao_modelo_etapas)
solicitacoes.onvio_id ── onvio_solicitacoes.onvio_id ──< onvio_eventos
historico (auditoria de tudo)
acessorias_sincronizacoes ──< acessorias_consultas >── empresas
acessorias_sincronizacoes ──< acessorias_entregas >── empresas, servicos
acessorias_sincronizacoes ──< acessorias_entrega_eventos >── empresas   (linha do tempo, por ent_id)
acessorias_leituras >── empresas   (acompanhamento persistente da leitura, por ent_id)
   (competencia é data, não FK de competencias; nada aqui escreve em registros/historico)
feriados (calendário de dias úteis)
```

## Tabelas

| Tabela | Para que serve | Pontos de atenção |
|---|---|---|
| `usuarios` | Login, papel (gerente/colaborador/visualizador) e quem aparece como analista | Autenticação do Laravel aponta para cá. `onvio_visto_em` (30/11/2026): até que evento do Onvio a pessoa já viu (abrir a tela do Onvio ou clicar no sino); o número do sino conta só `onvio_solicitacoes.ultimo_evento_em` depois disso. Por usuário, independente da conferência (`lida`). Null = começa no 1º acesso |
| `empresas` | Carteira do DP | `codigo` = código Domínio, ou D01..Dnn para domésticas (`codigo_dominio = false`). `tipo_folha` define prazos e serviços. `revisar` vazio = cadastro conferido. `grupo` = grupo de empresas (ex.: Fast) e `segmento` = atividade (ex.: Produtor rural) são independentes (08/12/2026). `auditor_id` (08/12/2026): usuário com cargo auditor; preenchido = auditoria obrigatória antes de concluir |
| `servicos` | Catálogo de obrigações | `regra_prazo` em JSON; `mes_competencia` preenchido = anual; `tipos_aplicaveis`; `grupo` (07/12/2026): Folha, Guias ou 13º salário, para agrupar a tela de visibilidade |
| `usuario_visibilidade` | O que cada usuário vê de cada serviço nas Rotinas (07/12/2026) | `escopo`: `todas`, `carteira` (responsável ou analista da empresa) ou `nenhuma`. Sem linha = padrão do papel (gerente e visualizador: todas; colaborador: carteira). Gerente sempre vê tudo. Definido pela gerência na tela Equipe; cada alteração gera linha em `historico` (entidade `usuario`, ação `visibilidade`) |
| `servico_etapas` | Checklist de cada serviço | `tipo_folha` preenchido = etapa específica (ex. doméstica no eSocial); `indica_entrega` marca a etapa de entrega |
| `empresa_servico_excecoes` | Serviço que não se aplica a uma empresa específica | Decisão da gerência, com motivo |
| `feriados` | Dias não úteis | Mantida pela gerência; base de todo cálculo de prazo |
| `competencias` | Mês de trabalho, aberta/fechada | `referencia` sempre dia 1 |
| `registros` | **Coração do sistema**: 1 linha por empresa × serviço × competência | Único por (competência, empresa, serviço). CHECK: concluída exige entrega confirmada e data; aguardando documentação exige pendência. `status` (enum `status_atividade`, compartilhado com `solicitacoes`): pendente, aguardando_documentacao, em_andamento, revisao_interna (30/11/2026; não final), concluida, suspensa, nao_aplicavel. `revisado_em`/`revisado_por_id` (02/12/2026): check "Revisado" da revisão interna — quem marcou e quando; os dois juntos, só em `revisao_interna` ou `concluida` (CHECK); limpos ao entrar de novo em revisão ou sair dela sem concluir. `auditado_em`/`auditado_por_id` (08/12/2026): check "Auditado", mesmas regras e nunca sem "Revisado" (CHECK) |
| `registro_etapas` | Etapas marcadas de cada registro | |
| `solicitacoes` | Demandas avulsas (admissão, férias, rescisão, 13º avulso, afastamento, rubricas) | Prazo nulo enquanto a documentação está incompleta; `onvio_id` liga ao aviso do Onvio; `status` usa o mesmo enum dos registros (inclui `revisao_interna`; `nao_aplicavel` barrado por CHECK). `revisado_em`/`revisado_por_id` (02/12/2026) e `auditado_em`/`auditado_por_id` (08/12/2026) como em `registros` |
| `solicitacao_etapas` | Checklist da solicitação | Copiado do modelo do tipo na criação; `indica_entrega` marca a etapa de entrega |
| `solicitacao_modelo_etapas` | Modelo de checklist por tipo de solicitação | Carga em `database/seeds/solicitacao_etapas.sql` |
| `historico` | Auditoria | Toda mudança de status, responsável, etapa, cadastro e competência. Alteração em massa nas Rotinas: `valor_novo` leva `em_massa: true` e `lote` (uuid do lote) em cada linha |
| `onvio_solicitacoes` | Situação atual de cada solicitação no Onvio | Upsert por `onvio_id` pelo n8n; `lida*` preenchidos pelo DP. Índice em `ultimo_evento_em` (02/12/2026) para o sino (não vistos e `max` ao marcar como visto) |
| `onvio_eventos` | Cada aviso recebido | `message_id` único (idempotência) |
| `acessorias_sincronizacoes` | Cada execução da leitura do Acessórias (agendada ou manual) | `competencia` dia 1, sem FK (pode conferir mês que não existe no sistema). Manual exige `disparada_por`; `concluida`/`falhou` exigem `concluida_em`. No máximo uma `em_andamento` por competência (índice único parcial). `mensagem_erro` só técnica |
| `acessorias_consultas` | Resultado da consulta de cada empresa na competência: `ok`, `sem_dados` ou `erro` | Único por (competência, empresa), upsert a cada sincronização. Sem linha = não consultada. `documento` só CPF/CNPJ sem máscara |
| `acessorias_entregas` | Fotografia das entregas do Acessórias mapeadas para folha/fgts/inss (§6c) | **Sem** único por competência × empresa × serviço: mais de uma linha = "verificar". Substituída a cada consulta (DELETE + INSERT da competência × empresa na mesma transação). `GUIA DAE` vira uma linha para fgts e outra para inss. Sem comentários do Acessórias (LGPD). Desde 25/11/2026: `ent_id` (Config.EntID), `responsavel_entrega` (funcionário do escritório), e o resumo do histórico interpretado: `enviada_em`/`canal_envio` (último "Guia enviada") e `primeira_`/`ultima_visualizacao_em`/`visualizacoes` (linhas "acessou o arquivo") |
| `acessorias_entrega_eventos` | Linha do tempo de cada entrega (§6c): status de → para, envio (canal), visualização, anexo, outro | Substituída junto com a fotografia da competência × empresa. Chave lógica (competência, empresa, `ent_id`); entrega sem EntID não tem linha do tempo. LGPD: só data/hora, tipo, situação conhecida, canal e `com_anexo` — nunca nome, e-mail, telefone, IP, arquivo ou texto |
| `acessorias_leituras` | Acompanhamento **persistente** da leitura da guia: última vez vista não lida (`nao_lida_visto_em`) e primeira vez vista lida (`lida_detectada_em`); `lida_no_primeiro_acompanhamento` quando já estava lida na 1ª consulta | **Não** é apagada na substituição da fotografia. Único por (competência, empresa, `ent_id`) — não só `ent_id`, porque documento repetido entre empresas traz o mesmo EntID. Depois de lida, não muda mais |

### Conferência Acessórias (só leitura)
As tabelas `acessorias_*` são só um retrato do Acessórias para a tela de conferência: não alteram `registros` nem geram `historico`, não têm o trigger de competência fechada (competência fechada também é conferida) e o papel `n8n_writer` não tem acesso a elas. Prazo técnico e data de atraso do Acessórias são informativos; o "em atraso" interno continua vindo de `v_registros_situacao`.

O histórico da entrega (`comments` da API) é lido só em memória por `App\Domain\Acessorias\InterpretadorHistorico`; o banco guarda apenas o resultado normalizado (datas, tipo, situação, canal, se houve anexo). A coluna "Visualização" da tela usa, nesta ordem: visualização exata do histórico → intervalo detectado por `acessorias_leituras` → "lida antes do acompanhamento" → "lida, data não informada" → "não visualizada".

## Trigger
- `bloquear_competencia_fechada` (em `registros` e `registro_etapas`): recusa INSERT/UPDATE/DELETE quando a competência está fechada. É a segunda barreira, além da `RegistroPolicy`. Para corrigir algo, a gerência reabre a competência (com justificativa no histórico).

## Funções
- `logic_dp.registrar_evento_onvio(jsonb)` — única porta de escrita do n8n (SECURITY DEFINER; papel `n8n_writer` só executa). Ver `docs/integracao-onvio-n8n.md`.
- `normalizar_nome(text)` — nome sem acento, maiúsculo, sem LTDA/ME/EPP/EIRELI/S.A/MATRIZ/FILIAL (casamento de cliente).

## Visões
- `v_registros_situacao` — acrescenta `situacao` com `em_atraso` calculado.
- `v_pendencias_onvio` — avisos do Onvio não concluídos, com a empresa vinculada quando o cliente foi identificado.

## Volume esperado
~175 empresas × 9 serviços × 12 competências ≈ 19 mil registros/ano, mais algumas centenas de solicitações e milhares de eventos do Onvio. Postgres com os índices definidos atende com folga.
