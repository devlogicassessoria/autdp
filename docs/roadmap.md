# Roadmap

Decisões fixas: sistema **separado do painel fiscal**; PHP + Laravel + PostgreSQL; integração com Onvio por e-mail via n8n.

## Já existe (fora deste repositório)
- Protótipo publicado no claude.ai ("Fechamento DP — Logic") com competência 11/2026 e 175 empresas — serve de referência de telas e regras.
- Fluxo n8n "DP - Notificações do Onvio" ativo, gravando em Data tables do n8n.

## Fase 1 — Base (skill `bootstrap-projeto`)
- Laravel + Livewire + Pest + Postgres; migrations a partir de `database/schema.sql`; seeders de serviços, etapas e feriados; login e papéis.
- `dp:importar-carteira` com as 175 empresas.
- Domínio de prazos com o dataset de referência passando.

## Fase 2 — Rotinas mensais
- ✔ Abrir/fechar/reabrir competência (skill `abrir-fechar-competencia`): tela `/competencias` com prévia, Excel de segurança no fechamento (`storage/app/private/competencias/`), trigger de somente leitura, `dp:recalcular-prazos`, login com papéis. Empresa nova importada com competência aberta já ganha seus registros.
- ✔ Tela de Rotinas da competência (`/rotinas`): quadro empresa × serviço com totais e filtros (situação, incluindo em atraso e aguardando validação; serviço; responsável; tipo de folha; busca), painel da atividade com status, etapas, pendências, observações, responsável e histórico; trava contra edição simultânea.
- ✔ Painel (`/painel`): totais, andamento por obrigação e analista × obrigação da competência escolhida; listas de atenção (atrasos, vencimentos nos próximos 7 dias, aguardando documentação) de **todas as competências abertas**; filtro por responsável; links abrem a atividade nas Rotinas.
- ✔ Cronograma (`/cronograma`): calendário do mês da competência até o do último prazo, com concluídas/previstas por obrigação em cada prazo, feriados e dias não úteis; tabela equivalente. Exportação Excel (`/competencias/{id}/excel`, qualquer usuário ativo, registrada no histórico): abas Resumo, uma por obrigação e "Todas as atividades" (mesmo arquivo do backup de fechamento), sem CPF/CNPJ.

## Fase 3 — Solicitações por demanda
- ✔ Tela `/solicitacoes`: cadastro e acompanhamento de admissão, férias, rescisão, 13º avulso, afastamento, rubricas e outra, com etapas, prazo de 1º dia útil (documentação incompleta suspende o prazo), responsável padrão por tipo, histórico; bloco no Painel (em aberto, em atraso e aguardando documentação por tipo).
- Pendente: aba de solicitações no Excel; validar com a coordenação os checklists de afastamento e rubricas.

## Fase 4 — Integração Onvio
- ✔ Função `logic_dp.registrar_evento_onvio(jsonb)` (idempotência, ordem dos eventos, casamento de cliente que não sobrescreve confirmação) e papel `n8n_writer` só com EXECUTE.
- ✔ Sino de notificações, tela `/onvio` (pendências, conferido, cliente a confirmar), "criar solicitação a partir do aviso", `dp:importar-onvio` para as Data tables.
- ✔ Endpoint HTTPS `POST /api/integracao/onvio/eventos` (27/11/2026): o n8n de outro servidor envia cada aviso por HTTPS (token Bearer, só o SHA-256 no `.env`, `dp:token-onvio`), sem publicar a porta do Postgres; o endpoint só valida a forma e chama a função.
- Na fase 5 (deploy): trocar no fluxo n8n os nós de Data table por um nó HTTP Request para o endpoint (passo a passo em `docs/integracao-onvio-n8n.md`, "Troca para o endpoint") e importar o que já foi capturado.
- Mapear afastamento e rubricas quando chegarem os primeiros e-mails reais.

## Fase 5 — Produção
- ✔ Stack Docker (`docker-compose.yml`): Caddy atrás do Cloudflare Tunnel para `autdp.logicassessoria.online` (só em 127.0.0.1), PHP 8.4-FPM, Postgres externo (banco dos departamentos, schema `logic_dp`; contêiner `db` opcional), contêiner de backup (pg_dump diário criptografado, 30 dias, cópia externa via rclone, script de restauração). Validada localmente com `scripts/validar-local.sh` em 23/11/2026 (abertura de 11/2026 com a carteira real, telas, Excel, backup e restauração).
- ✔ Usuários reais: `dp:usuario` (criar, alterar, ativar/desativar, senha provisória), troca obrigatória no 1º acesso, tela "Minha senha", política de senha; `dp:verificar-instalacao --producao`.
- ✔ Migração do protótipo: não haverá (decisão de 23/11/2026 — começar do zero).
- Pendente (fora do repositório): validação local pela equipe, servidor, DNS, destino do backup externo, troca do fluxo n8n (`docs/implantacao.md` e `docs/integracao-onvio-n8n.md`).

## Pendências de negócio
- Folha fixa de fevereiro: base 28/02/2027 (domingo) → 01/03/2027 pela regra geral; confirmar.
- Confirmar se trâmites feitos pela Domínio geram e-mail do Onvio.
- Remover senhas da planilha antiga de controle e trocar as expostas.
- ✔ Tela `/clientes` (24/11/2026): cadastro e edição pela gerência, carteira por analista, repasse das atividades e solicitações em aberto ao trocar o analista, histórico do cadastro. Abertura da competência seguinte liberada nos últimos 7 dias do mês.
