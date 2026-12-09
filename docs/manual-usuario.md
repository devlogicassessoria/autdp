# Manual do usuário — Logic DP

Instruções de uso de cada tela. As telas não mostram legendas fixas (decisão de 08/12/2026): o essencial está no botão **?** ao lado do título de cada tela, e o texto completo fica aqui. As regras de negócio (prazos, status, permissões) estão em `docs/regras-negocio.md`, que é a fonte da verdade.

O que continua aparecendo na tela: avisos que são **resposta ao que a pessoa fez** ou ao estado do item (ex.: "Marque “Revisado” antes de concluir", "Somente leitura", competência fechada, prazo calculado de uma solicitação nova).

## Regras gerais de texto (LGPD)

- Não registre senhas, logins de portais nem dados de saúde (CID, atestado) em pendências, observações, motivos ou cadastro.
- Afastamento: só tipo e datas.
- Motivos (suspensão, desfazer conclusão, não aplicável, devolução pela auditoria, reabertura de competência) ficam no histórico: não escreva nome de funcionário nem dado de saúde.
- Das pendências e observações, o histórico guarda só que o campo mudou, nunca o texto.

## Painel

- Analista × obrigação: **concluídas / aplicáveis**; em vermelho, as em atraso.
- Listas de atenção (atrasos, vencimentos nos próximos 7 dias, aguardando documentação) cobrem todas as competências abertas.
- Competência fechada: números congelados no fechamento; atrasos calculados para hoje.
- Atividade fora da sua carteira aparece sem link ("fora da sua carteira").

## Rotinas da competência

- Cada célula é uma atividade (empresa × serviço). "Em atraso" é calculado: prazo vencido e status não final. A célula mostra o status gravado e o selo "Atrasada".
- Filtro de situação: mostra o que estiver em qualquer uma das situações marcadas. Os totais do topo também filtram (clique de novo para tirar).
- Filtros avançados: todas as condições precisam ser atendidas (E) e se somam aos filtros rápidos. "Exceto" aceita lista e mostra os vazios; "entre" inclui as pontas e um lado vazio fica sem limite; texto sem diferença de maiúsculas e acentos. Até 10 condições. Condição incompleta não é aplicada.
- Revisão interna: entrar exige a etapa de entrega marcada. **Na folha é ao contrário**: a revisão vem antes de "Enviada ao cliente" (marque "Revisado" antes da entrega). Concluir a partir da revisão exige "Revisado".
- **Auditoria**: empresa com auditor só conclui pela revisão interna, com "Revisado" e "Auditado". Na folha, "Enviada ao cliente" só depois dos dois. O total "Aguardando auditoria" é a fila do auditor. O auditor marca "Auditado" ou devolve com motivo (volta para "em andamento" e as duas marcações são apagadas).
- Colaborador não altera atividade concluída nem não aplicável (só a gerência). Sem a etapa de entrega marcada, só a gerência conclui, com segunda confirmação.
- A 2ª parcela do 13º (e o INSS e o FGTS dela) fica na competência 12, aberta em Competências a partir de 24/11.

### Alteração em massa

- Passos: 1. Seleção (serviço, empresas e o que alterar) → 2. Confirmação → 3. Resultado. Máximo de 100 atividades por lote.
- Cada atividade segue as mesmas regras da edição individual; a recusa de uma não desfaz as outras. As etapas são aplicadas primeiro, depois o status.
- "Não aplicável", desfazer conclusão e troca de responsável: só na edição individual.
- Concluir: atividade em revisão interna sem "Revisado", ou de empresa com auditor sem "Auditado", é recusada (a confirmação lista antes de aplicar).
- Revisão interna: na folha, atividade com a etapa de entrega marcada (depois das etapas do lote) é recusada; nos demais serviços, a sem a etapa de entrega.
- Aguardando documentação: atividade que ficar sem pendências é recusada.
- Serviço com etapas por tipo de folha: cada atividade recebe só as do seu tipo; se nenhuma etapa escolhida for do tipo dela, é recusada.
- O motivo da suspensão vale para o lote todo.

## Solicitações por demanda

- Prazo: 1º dia útil após o recebimento ou, se a documentação veio incompleta, após ela ficar completa. Enquanto incompleta, fica sem prazo.
- Depois de registrada, só a gerência troca o responsável, a empresa e a data de recebimento. Solicitação concluída: só a gerência altera.
- Revisão interna exige a etapa de entrega marcada e a documentação completa. Concluir a partir da revisão exige "Revisado".
- Empresa com auditor: só conclui pela revisão interna, com "Revisado" e "Auditado".
- "Documentação completa em": deixe vazio enquanto falta algo.

## Cronograma de prazos

- Cada prazo mostra as atividades **concluídas / previstas**: verde = tudo concluído; azul = em aberto; vermelho = vencido com pendências. Dias em cinza não são úteis.
- Fechamento da folha por tipo: doméstica no 2º dia útil; com variáveis no 3º dia útil; fixa e pró-labore no dia 30. Prazo em dia não útil passa para o próximo dia útil.

## Competências

- Abrir uma competência gera as atividades de todas as empresas ativas.
- A do mês seguinte pode ser aberta a partir do início da última semana do mês (últimos 7 dias).
- A abertura fica bloqueada enquanto houver empresa sem tipo de folha (todos os serviços dela ficariam "não aplicável"): corrija o cadastro ou reimporte a carteira.
- Fechada, a competência fica somente leitura e uma planilha Excel é salva como cópia de segurança. Só a gerência reabre, com justificativa.

## Clientes

- O **analista** de cada cliente recebe as atividades das competências e todas as solicitações, inclusive rescisões. Só a gerência cadastra e altera.
- **Grupo** (grupo de empresas, ex.: Fast) e **segmento** (ex.: Produtor rural) são independentes.
- **Auditor**: com ele, toda atividade e solicitação do cliente só conclui pela revisão interna, com "Revisado" e "Auditado".
- Domésticas não têm código na Domínio: use D01, D02…
- **Revisar**: motivos separados por ";"; vazio = cadastro conferido.
- "Repassar ao novo analista o que está em aberto": ao trocar o analista, leva as atividades e solicitações em aberto nas competências abertas; o que a gerência já tinha passado a outra pessoa fica como está.
- Trocar o **tipo de folha** de um cliente que já tem atividades numa competência aberta abre uma janela de confirmação:
  - **Agora** — as atividades não concluídas da(s) competência(s) aberta(s) passam a seguir o novo tipo: prazo recalculado, serviços que deixam de existir viram "não aplicável", os que passam a existir voltam a "pendente" e as etapas mudam para as do novo tipo (as marcações com o mesmo nome e a da entrega são mantidas). Atividades concluídas não mudam; suspensas continuam suspensas.
  - **A partir da próxima competência** — o cadastro muda, mas as atividades já abertas mantêm o tipo e os prazos da abertura.
  - **Cancelar** — nada é gravado.
- Carteira por analista: clientes ativos; clique numa linha para filtrar a lista.

## Pendências do Onvio

- Avisos lidos pelo n8n na caixa do agente.
- O aviso de trâmite não diz se foi o cliente ou o analista: "Nova movimentação" precisa ser conferida.
- Em destaque: passou do 1º dia útil após o último evento sem conclusão.
- A lista se atualiza sozinha.

## Conferência com o Acessórias

- Compara o que está no Acessórias com as rotinas do DP (folha, FGTS e INSS).
- Somente leitura nos dois lados: a conferência não conclui nem altera nada. Quem corrige é a pessoa, em Rotinas.
- O prazo de referência é sempre o interno; o do Acessórias aparece só como informação.
- Durante a atualização, a tela se atualiza sozinha.

## Equipe

- Define o que cada pessoa vê de cada serviço nas Rotinas, independente do cargo: **Todas**; **Carteira** (atividades de que é responsável ou de empresas em que é a analista ou a auditora); **Não vê** (o serviço some do quadro).
- Sem configuração vale o padrão do cargo (colaborador e auditor: carteira; visualizador: todas). O gerente vê sempre tudo.
- Ver não dá permissão de alterar: isso continua com o cargo.

## Minha senha

- Nova senha: pelo menos 12 caracteres, com letras e números.
