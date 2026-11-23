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
- ✔ Função `integracao.registrar_evento_onvio(jsonb)` (idempotência, ordem dos eventos, casamento de cliente que não sobrescreve confirmação) e papel `n8n_writer` só com EXECUTE.
- ✔ Sino de notificações, tela `/onvio` (pendências, conferido, cliente a confirmar), "criar solicitação a partir do aviso", `dp:importar-onvio` para as Data tables.
- Na fase 5 (deploy): trocar no fluxo n8n os nós de Data table pela função (passo a passo em `docs/integracao-onvio-n8n.md`) e importar o que já foi capturado.
- Mapear afastamento e rubricas quando chegarem os primeiros e-mails reais.

## Fase 5 — Produção
- Deploy em servidor próprio (separado do fiscal), HTTPS, backup diário do Postgres, usuários reais.
- Migração dos dados do protótipo (competência 11/2026) se a equipe já estiver usando.

## Pendências de negócio
- Folha fixa de fevereiro: base 28/02/2027 (domingo) → 01/03/2027 pela regra geral; confirmar.
- Confirmar se trâmites feitos pela Domínio geram e-mail do Onvio.
- Remover senhas da planilha antiga de controle e trocar as expostas.
