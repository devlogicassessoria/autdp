# Regras de negócio do Departamento Pessoal

Fonte da verdade. Toda mudança aqui precisa de aprovação da coordenação de DP e deve ser refletida em `app/Domain/Prazos/` e nos testes.

Histórico de decisões:
- 18/11/2026 — estrutura inicial e carteira de 175 empresas (planilha de controle 11/2026).
- 19/11/2026 — domésticas não têm código na Domínio (processo no eSocial); produtor rural segue o processo da folha com variáveis; FGTS e INSS no dia 14; **DCTFWeb no dia 20**; prazo em dia não útil **passa para o próximo dia útil**.
- 23/11/2026 — competência só pode ser aberta **até o mês corrente** (sempre a seguinte à última); abertura **bloqueada** enquanto houver empresa elegível com tipo de folha vazio na importação.
- 23/11/2026 — solicitações: checklist mínimo de afastamento, rubricas e "outra" (proposta a validar); solicitação **nunca é excluída** (cancelamento = `suspensa` com motivo); concluir sem a etapa de entrega: **só gerente**, como nas rotinas; responsável: quem lança escolhe na criação, **depois só gerente** troca.
- 23/11/2026 — concluir sem a etapa de entrega marcada: **só gerente**, com segunda confirmação, em todos os serviços; marcar/desfazer `nao_aplicavel` e desfazer atividade concluída: **só gerente, com motivo**; trocar responsável da atividade: **só gerente**.
- 24/11/2026 — competência pode ser aberta **antes de o mês começar**: a do mês seguinte libera no **início da última semana do mês** (últimos 7 dias: em novembro, a partir de 24/11; em dezembro, a partir de 25/12), sempre a seguinte à última. Substitui o limite "até o mês corrente" de 23/11. A 2ª parcela do 13º (`d13b`, `i13b`, `f13b`) continua na competência 12.
- 30/11/2026 — **visibilidade nas Rotinas**: colaborador vê e abre só as atividades de que é responsável ou de empresa de que é o analista; gerente e visualizador veem tudo. **Alteração em massa nas Rotinas** para gerente e colaborador (só no que vê), por serviço, com as mesmas regras da edição individual. Detalhes no §3.
- 30/11/2026 — novo status **revisão interna** (`revisao_interna`), nas rotinas e nas solicitações: não é final, entrar nele exige a etapa de entrega marcada. **Filtro de situação com várias escolhas** nas Rotinas e nas Solicitações. Detalhes no §3.
- 02/12/2026 — **check "Revisado" e revisão antes do envio na folha**: na revisão interna (rotinas e solicitações), concluir a partir dela exige "Revisado" marcado (quem e quando), para todos; na **folha**, a revisão interna vem **antes** de "Enviada ao cliente" (entrar em revisão não exige a etapa de entrega e é recusado com ela marcada; marcar a entrega em revisão exige "Revisado"). Demais serviços como antes. Prazos não mudam. Detalhes no §3, "Revisão interna", e no §5.
- 02/12/2026 — **filtros avançados por condição** (igual, exceto, entre, em) e **ordenação por coluna** em Clientes, Solicitações, Pendências do Onvio e Rotinas. Detalhes no §3, "Filtros avançados e ordenação".
- 08/12/2026 — **auditoria**: novo cargo **auditor** e **auditor por empresa** (cadastro de clientes). Empresa com auditor: toda atividade (todos os serviços) e toda solicitação só conclui a partir da revisão interna com "Revisado" **e** "Auditado" — **sem exceção**, inclusive para a gerência. Novo campo **segmento** da empresa (ex.: produtor rural), separado do **grupo** de empresas. Prazos não mudam. Detalhes no §3, "Auditoria".
- 08/12/2026 — **troca do tipo de folha no cadastro do cliente**: com competência aberta em que a empresa já tem atividades, a gerência escolhe (pop-up) se a troca vale **agora** (também nas competências abertas) ou **a partir da próxima competência** (como antes). Detalhes no §6b.

## 1. Serviços recorrentes (por empresa e competência)

| Código | Serviço | Periodicidade | Regra de prazo (data base) |
|---|---|---|---|
| `folha` | Fechamento da folha | Mensal | Doméstica: 2º dia útil do mês seguinte · Variáveis: 3º dia útil do mês seguinte · Fixa e pró-labore: dia 30 da competência (último dia, se o mês não tiver 30) |
| `fgts` | Entrega do FGTS salário | Mensal | Dia 14 do mês seguinte |
| `inss` | Entrega do INSS salário | Mensal | Dia 14 do mês seguinte |
| `dctf` | Entrega da DCTFWeb | Mensal | Dia 20 do mês seguinte |
| `d13a` | 13º — 1ª parcela | Anual (competência 11) | 25/11 |
| `f13a` | FGTS do 13º — 1ª parcela | Anual (competência 11) | 14/12 |
| `d13b` | 13º — 2ª parcela | Anual (competência 12) | 14/12 |
| `i13b` | INSS do 13º — 2ª parcela | Anual (competência 12) | 14/01 do ano seguinte |
| `f13b` | FGTS do 13º — 2ª parcela | Anual (competência 12) | 14/01 do ano seguinte |

**Ajuste de dia não útil:** se a data base cair em sábado, domingo ou feriado cadastrado, o prazo é o **próximo dia útil**. Regras de "n-ésimo dia útil" já resultam em dia útil.

Pendente de confirmação: folha fixa de fevereiro (base 28/02/2027, domingo) vai para 01/03/2027 pela regra geral. Confirmar se é isso ou o último dia útil de fevereiro.

Os prazos acima são **internos de entrega ao cliente** informados pelo DP. Prazos legais de recolhimento são outra coisa e, se forem controlados, devem ser campos separados.

## 2. Aplicabilidade por tipo de folha

| Tipo de folha | folha | fgts | inss | dctf | 13º (d13a, f13a, d13b, i13b, f13b) |
|---|---|---|---|---|---|
| `variavel` (folha com variáveis, inclui produtor rural) | ✔ | ✔ | ✔ | ✔ | ✔ |
| `fixa` | ✔ | ✔ | ✔ | ✔ | ✔ |
| `domestica` (eSocial Doméstico, DAE) | ✔ | ✔ | ✔ | — | ✔ |
| `prolabore` | ✔ | — | ✔ | ✔ | — |
| `sem_folha` | — | — | — | — | — |

A gerência pode excluir um serviço de uma empresa específica (`empresa_servico_excecoes`). Serviço não aplicável aparece como `nao_aplicavel` e fica fora das contagens.

## 3. Status

| Status | Significado |
|---|---|
| `pendente` | Não iniciada |
| `aguardando_documentacao` | Depende de documento/informação do cliente — exige texto em "pendências" |
| `em_andamento` | Execução iniciada (grava data de início automaticamente) |
| `revisao_interna` | Revisão interna antes de concluir — exige a etapa de entrega marcada (na folha, ao contrário: é feita **antes** do envio ao cliente, 02/12/2026). Concluir a partir dela exige "Revisado" marcado (em empresa com auditor, também "Auditado" — 08/12/2026). **Não é final** (conta como aberta/não concluída) |
| `concluida` | **Entregue/transmitida** — exige confirmação e data de conclusão |
| `suspensa` | Interrompida por motivo registrado |
| `nao_aplicavel` | Serviço não se aplica à empresa |
| *Em atraso* | **Calculado**: prazo < hoje e status não final. Nunca gravado. |

Totais do topo das Rotinas e das Solicitações (30/11/2026): cada status conta pelo **status gravado**, incluindo os vencidos (o número bate com a lista ao clicar); *em atraso* é contado à parte e **pode se sobrepor** aos status não finais (uma atividade pendente vencida conta em "Pendente" e em "Em atraso"). Os indicadores ("aguardando validação" nas Rotinas; "em aberto" e "sem prazo" nas Solicitações) continuam como estão. O Painel não muda.

Edição da atividade (tela de Rotinas, decisões de 23/11/2026):
- Concluir exige confirmar a entrega/transmissão e informar a data (não futura, não anterior ao 1º dia da competência).
- Sem a etapa de entrega marcada ("Enviada ao cliente", "Transmitida" etc.), o colaborador não conclui; o **gerente** conclui com segunda confirmação, registrada no histórico. Vale para todos os serviços.
- `suspensa` exige motivo. Marcar ou desfazer `nao_aplicavel` e desfazer uma atividade `concluida`: só gerente, com motivo. Desfazer conclusão apaga a data de conclusão e a confirmação de entrega.
- Gerente que torna aplicável um serviço não aplicável: o prazo é calculado pelo tipo de folha congelado e as etapas são criadas; se o tipo de folha não prevê o serviço, é recusado.
- Etapas de atividade concluída: só gerente altera.
- Responsável da atividade: só gerente troca (para usuário ativo que pode editar).
- Pendências, observações e motivos não aceitam senhas, logins de portais nem CID (LGPD).

Revisão interna (decisão de 30/11/2026):
- Status `revisao_interna` ("Revisão interna"; no quadro, "Revisão"), nas atividades (Rotinas) e nas solicitações. Ordem: pendente, em andamento, aguardando documentação, revisão interna, concluída, suspensa, não aplicável.
- **Não é status final:** com prazo < hoje conta como *em atraso*; fica nas contagens de abertas/não concluídas.
- É opcional: concluir direto continua permitido — **exceto em empresa com auditor** (08/12/2026), que só conclui a partir da revisão com "Revisado" e "Auditado" (ver "Auditoria").
- Entrar em revisão **exige a etapa de entrega marcada** (`indica_entrega`) — para todos, inclusive gerente (não há segunda confirmação). Nas solicitações também exige a documentação completa. A mensagem diz o nome da etapa. **Exceção da folha** (02/12/2026, abaixo).
- Concluir a partir da revisão segue as regras de conclusão (data + confirmação de entrega) **e exige "Revisado" marcado** (02/12/2026, abaixo). Ao escolher "concluída" estando em revisão, a tela sugere como data de conclusão a data em que a etapa de entrega foi marcada (editável); nos outros casos, o padrão continua (hoje).
- Vale também na alteração em massa, com as mesmas regras por atividade (sem a etapa de entrega, depois das etapas do lote → atividade recusada).
- Nada mais muda: visibilidade, demais regras, sem bloqueio de mesmo usuário, sem motivo obrigatório ao devolver; no Excel só aparece o rótulo.

Check "Revisado" (decisão de 02/12/2026), nas atividades (Rotinas) e nas solicitações:
- Caixa "Revisado" no painel de edição, só quando o **status gravado** é revisão interna. Grava quem marcou e quando (`revisado_por_id`, `revisado_em`); desmarcar limpa. Marcar e desmarcar geram linha no histórico.
- Quem: quem pode editar a atividade/solicitação (gerente e colaborador; colaborador só na carteira dele nas Rotinas; visualizador não; competência fechada não). Sem restrição de "outra pessoa" (quem fez pode revisar).
- **Concluir a partir da revisão exige "Revisado" marcado** — todos os serviços e solicitações, inclusive a gerência (que pode ela mesma marcar). Mensagem: "Marque “Revisado” antes de concluir." Concluir direto de outro status (sem passar pela revisão) continua permitido, exceto em empresa com auditor (ver "Auditoria"). Auditor não marca "Revisado".
- Ao **entrar** em revisão (vindo de outro status) o "Revisado" começa desmarcado (revisão nova). Ao **sair** da revisão para outro status (devolver, suspender etc.) é limpo. Ao **concluir**, fica gravado (o painel da concluída mostra quem revisou e quando); desfazer a conclusão limpa.
- **Devolver** (revisão → outro status não final: pendente, em andamento, aguardando documentação) limpa o "Revisado" (o histórico guarda quem tinha revisado e quando). Depois de devolvida, a atividade/solicitação pode ser **concluída direto**, sem voltar à revisão (a revisão é opcional; não em empresa com auditor); se voltar à revisão, é uma revisão nova e precisa de "Revisado" de novo.
- Marcar/desmarcar "Revisado" não conta como edição concorrente: não invalida o formulário aberto por outra pessoa (como as etapas); a conclusão confere o "Revisado" gravado na hora de salvar.
- Alteração em massa com status "concluída": a confirmação lista as atividades em revisão sem "Revisado", que serão recusadas.
- Na tela: "Revisado por Fulano em dd/mm/aaaa hh:mm" ao lado da caixa; no quadro das Rotinas e na lista das Solicitações, marca discreta "✓" ("Revisão ✓" quando a célula mostra *em atraso*), com a dica "Revisão interna — revisado". Atualiza sem recarregar.
- Atividades e solicitações que já estavam em revisão em 02/12/2026 ficam sem "Revisado": é preciso marcar antes de concluir.
- Alteração em massa: não marca "Revisado"; concluir em massa uma atividade em revisão sem "Revisado" → atividade recusada.

Folha — revisão antes do envio ao cliente (decisão de 02/12/2026; só o serviço `folha`, nas Rotinas):
- Entrar em revisão interna **não exige** a etapa de entrega ("Enviada ao cliente"); ao contrário, **é recusado se ela já estiver marcada**: "Na folha, a revisão interna é feita antes do envio ao cliente. Desmarque “Enviada ao cliente” ou conclua direto." Em empresa com auditor: "Na folha, a revisão interna é feita antes do envio ao cliente. Empresa com auditoria: desmarque “Enviada ao cliente” para pôr em revisão."
- Em revisão sem "Revisado", **marcar a etapa de entrega é recusado**: "Marque “Revisado” antes de “Enviada ao cliente”." Com "Revisado" marcado, marca a etapa e conclui (regras de conclusão normais: confirmação + data; sem a etapa de entrega, só a gerência, com segunda confirmação).
- Sugestão de data de conclusão vinda da revisão: igual (data em que a etapa de entrega foi marcada).
- Os demais serviços (FGTS, INSS, DCTFWeb, 13º…) continuam exigindo a etapa de entrega para entrar em revisão.
- Na alteração em massa, por atividade: folha entrando em revisão com a entrega marcada (depois das etapas do lote) → recusada; marcar a entrega em folha em revisão sem "Revisado" → recusada.

Auditoria (decisão de 08/12/2026), nas atividades (Rotinas) e nas solicitações:
- **Cargo `auditor`**: confere o trabalho já revisado. Marca e desmarca "Auditado" e **devolve** para correção (a única mudança de status que faz: revisão interna → em andamento); não altera etapas, pendências, observações nem responsável, não cria solicitação, não marca "Revisado" e não é responsável nem analista. Vê nas Rotinas as atividades das empresas de que é **auditor** (padrão do cargo "carteira"; a gerência pode mudar na tela Equipe, como para qualquer pessoa); nas Solicitações, vê todas, como os demais cargos.
- **Auditor da empresa** (`empresas.auditor_id`): definido pela gerência no cadastro do cliente; só usuário ativo com o cargo auditor; **um por empresa**, opcional (sem auditor = regra anterior), e vale para todos os serviços e solicitações da empresa. O sistema **não deduz** o auditor do grupo nem do segmento: grupo e segmento servem à gerência para filtrar e escolher (ex.: grupo Fast → auditora A; segmento produtor rural → auditora B; empresa que é das duas: a gerência escolhe uma). Vale o auditor **atual** da empresa (como a carteira, que usa o analista atual): trocar o auditor mantém o "Auditado" já marcado; retirar o auditor faz o que estava aguardando auditoria concluir só com "Revisado". Trocar ou retirar o auditor gera linha no histórico do cliente.
- **Empresa com auditor — auditoria obrigatória, sem exceção:** atividade (todos os serviços) e solicitação só concluem **a partir da revisão interna**, com "Revisado" **e** "Auditado" marcados — para todos, inclusive a gerência. Concluir direto de outro status é recusado: "Empresa com auditoria: ponha em revisão interna, marque “Revisado” e aguarde “Auditado” antes de concluir." Empresa sem auditor segue como antes (revisão opcional). O que já estava concluído não muda; desfeita a conclusão, a nova conclusão segue a auditoria. A segunda confirmação da gerência (concluir sem a etapa de entrega) **não dispensa** a auditoria. Suspender e "não aplicável" não exigem auditoria. Nas solicitações vale a empresa atual: trocar a empresa limpa "Revisado" e "Auditado" se a solicitação estiver em revisão, e não dá para trocar a empresa e concluir no mesmo salvar.
- **Check "Auditado"**: caixa no painel de edição, só em empresa com auditor, com o **status gravado** em revisão interna e "Revisado" marcado. Grava quem e quando (`auditado_por_id`, `auditado_em`); marcar e desmarcar geram linha no histórico. **Quem:** o auditor da empresa ou a gerência (que pode substituir o auditor); colaborador e visualizador não; competência fechada não. Como o "Revisado", marcar "Auditado" não invalida o formulário aberto por outra pessoa; a conclusão confere o "Auditado" gravado na hora de salvar.
- Desmarcar "Revisado" desmarca também "Auditado" (a auditoria foi sobre o que estava revisado), com histórico. Ao mudar de status vale o mesmo do "Revisado": só a conclusão mantém (o painel da concluída mostra quem revisou e quem auditou); entrar de novo em revisão, devolver ou sair por outro caminho limpa; desfazer a conclusão limpa.
- **Devolver pela auditoria:** o auditor da empresa (ou a gerência) devolve a atividade/solicitação em revisão interna para "em andamento", com **motivo obrigatório** (vai para o histórico; a tela avisa para não escrever nome de funcionário, dado de saúde, senha nem login; nas solicitações é mais uma exceção ao histórico sem textos livres do §5). Limpa "Revisado" e "Auditado"; depois da correção, volta à revisão, é revisada e auditada de novo. Colaborador e gerência continuam podendo devolver mudando o status, como antes.
- **Folha de empresa com auditor:** a etapa de entrega ("Enviada ao cliente") só é marcada em revisão interna com "Revisado" **e** "Auditado": "Marque “Revisado” e aguarde “Auditado” antes de “Enviada ao cliente”." Os demais serviços seguem como antes (entram em revisão com a entrega marcada). Folha que já tinha a entrega marcada quando a empresa ganhou auditor: desmarca-se a etapa (o histórico guarda), põe-se em revisão e segue Revisado → Auditado → entrega → concluir. Folha já concluída: a gerência mexe nas etapas como antes (a conclusão já passou pela auditoria).
- **"Aguardando auditoria"** (calculado, nunca gravado): em revisão interna, com "Revisado", sem "Auditado", de empresa com auditor. Nas Rotinas é um total do topo e uma opção do filtro de situação (a fila do auditor). No quadro das Rotinas e na lista das Solicitações, a marca da revisão passa a "✓✓" quando auditado (dica "Revisão interna — revisado e auditado").
- **Alteração em massa:** não marca "Auditado"; concluir em massa recusa a atividade de empresa com auditor que não esteja em revisão com "Revisado" e "Auditado" (a confirmação lista essas atividades antes de aplicar); folha de empresa com auditor: marcar a entrega pelo lote sem "Revisado" e "Auditado" → atividade recusada.
- Quem é auditor de alguma empresa não muda de cargo nem é inativado enquanto não for substituído no cadastro dos clientes. No sentido inverso, quem é analista de empresas ou responsável por atividade/solicitação em aberto só vira auditor depois do repasse. O auditor nunca fica marcado como analista (nem pela importação da carteira).
- Pendências *a confirmar pela coordenação*: fila "aguardando auditoria" também nas Solicitações; colunas de revisão/auditoria no Excel; aviso de "aguardando auditoria" ao fechar a competência; segmento como lista controlada (hoje texto livre com sugestões).

Filtro de situação (decisão de 30/11/2026), nas Rotinas e nas Solicitações:
- Várias escolhas: **OU** entre as situações marcadas, **E** com os outros filtros. Nenhuma marcada = todas (nas Solicitações o padrão continua "em aberto").
- *Em atraso* é calculado (prazo < hoje e status não final). Cada status gravado escolhido casa pelo status gravado, **incluindo os vencidos** — mesma regra nas duas telas. Os indicadores calculados ("aguardando validação do cliente" nas Rotinas; "em aberto" e "sem prazo" nas Solicitações) continuam como opções do OU.
- Totais do topo clicáveis acrescentam/retiram a situação da seleção e ficam marcados quando selecionados; os números dos totais não mudam com o filtro de situação e contam pelo status gravado (ver "Totais do topo" acima). "Limpar filtros" volta ao padrão. Nas Solicitações, com só o padrão "em aberto" marcado, clicar outro total troca a seleção (somar a "em aberto" não mudaria a lista).
- Na URL: `?situacao=em_atraso,revisao_interna` (vírgula); links antigos de uma situação (ex.: Painel → `?situacao=em_atraso`; `?situacao=todas` nas Solicitações) continuam valendo; valores inválidos ou repetidos são descartados.
- "Marcar todas do filtro" da alteração em massa respeita a seleção múltipla.

Filtros avançados e ordenação (02/12/2026), em Clientes, Solicitações, Pendências do Onvio e Rotinas:
- Painel "Filtros avançados": cada condição é campo + operador + valor(es); várias condições combinam com **E** entre si e com os filtros rápidos (busca, situação etc.). Até 10 condições; listas com até 200 itens. Só vale depois de "Aplicar"; condição incompleta ou inválida é ignorada (aparece "incompleta — não aplicada").
- Operadores: **texto** igual · exceto · em; **número e data** igual · exceto · entre · em; **lista fechada** (tipo de folha, status, tipo de solicitação, responsável/analista, serviço…) igual · exceto · em, com caixas; **sim/não** igual.
  - "em" e "exceto" aceitam lista (texto/número/data separados por vírgula ou ";"; em número, havendo ";", a vírgula é decimal: "1,5; 2"). **"Exceto" mostra também os vazios** (ex.: "grupo exceto Sol" traz quem não tem grupo). Listas com responsável/analista têm a opção "Sem …".
  - "entre" inclui as pontas; um lado vazio = sem limite; de/até trocados são invertidos.
  - Texto compara sem diferença de maiúsculas, acentos e espaços (nas pontas e repetidos no meio) (não usa `normalizar_nome`, que tira LTDA/ME e mudaria o "igual"). CNPJ/CPF compara só os dígitos.
  - Datas de eventos do Onvio (último evento, aberta em) comparam o **dia em Goiânia** (America/Sao_Paulo).
- Campos por tela: os visíveis na lista (Clientes: código, razão social, CNPJ/CPF, grupo, funcionários, tipo de folha, analista, terceirizado, canais, início/saída, ativo, revisar; Solicitações: nº, tipo, empresa, funcionário, título, canal, status, situação calculada, datas, documentação completa, responsável, etapas concluídas; Onvio: tipo, subtipo, título, cliente, código, cliente confirmado, responsável, status, último evento e data, aberta em, conferido, virou solicitação; Rotinas: abaixo).
- **CNPJ/CPF** só existe no filtro e na ordenação para quem vê o documento (§6b); para o visualizador o campo não é oferecido e, forjado na URL ou no formulário, é descartado.
- **LGPD — CNPJ/CPF nunca vai para a URL:** a condição sobre o documento vale só na tela aberta (não entra no endereço, no histórico do navegador nem em link compartilhado); se aparecer na URL, é descartada, inclusive para a gerência. A ordenação pela coluna CNPJ/CPF pode ficar na URL (não leva nenhum documento).
- **Rotinas:** campos da **empresa** (código, razão social, grupo, funcionários, analista) filtram a linha; campos da **atividade** (serviço, tipo de folha, status, situação, prazo, data de conclusão, responsável, etapas concluídas) valem como os filtros de célula: com o filtro de serviço escolhido, para aquele serviço; senão, a empresa aparece se **uma mesma atividade** atender a todas as condições de atividade, e as células que não atendem ficam esmaecidas. Tudo dentro da visibilidade do colaborador (o filtro nunca amplia a carteira; responsável ou analista de fora do que ele vê na competência nem é opção). "Marcar todas do filtro" da alteração em massa respeita os filtros avançados.
- **Ordenação:** clicar no título da coluna alterna maior→menor (▼), menor→maior (▲) e volta à ordem padrão da tela. Vazios sempre por último; desempate pelo id. Listas fechadas ordenam pelo rótulo da tela. Rotinas: código, razão social, tipo de folha (o da competência, só das atividades que o usuário vê), analista e, em cada coluna de serviço, o **prazo** daquela atividade (empresa sem a atividade visível ou sem prazo vai para o fim). Não há ordenação por situação da célula nas Rotinas.
- Na URL (voltar/compartilhar link): `?f[0][c]=prazo&f[0][o]=entre&f[0][v][]=2026-12-01&f[0][v][]=` e `?ordem=-prazo` (com "-" = maior→menor). Links antigos continuam valendo. Mudar filtro ou ordem (inclusive pelo voltar/avançar do navegador) volta à página 1. Remover uma condição (✕) tira só ela; o que estava digitado nas outras linhas e não foi aplicado continua sem valer. "Limpar filtros" limpa também os avançados (a ordem fica).

Visibilidade nas Rotinas (decisão de 30/11/2026):
- **Colaborador** vê e abre nas Rotinas só as atividades em que é o **responsável** (`registros.responsavel_id`) ou cuja empresa tem ele como **analista** (`empresas.analista_id`). **Gerente e visualizador** veem tudo.
- Vale no servidor: abrir, salvar e marcar etapa de atividade fora da carteira dão "acesso negado", inclusive pelo link direto (`?atividade=`). A mesma condição filtra o quadro, a paginação de empresas, os totais do topo e o filtro de responsáveis.
- Totais do topo do colaborador contam só o que ele vê. *A confirmar pela coordenação.*
- Atividade sem responsável de empresa sem analista: só a gerência vê (o visualizador também, só leitura). *A confirmar pela coordenação.*
- Em competência fechada, a visibilidade usa o **analista atual** da empresa (não o da época). *A confirmar pela coordenação.*
- Painel, Cronograma e Conferência com o Acessórias continuam mostrando tudo; o link "abrir em Rotinas" de atividade fora da carteira do colaborador aparece como texto, sem link, com a dica "fora da sua carteira". *A confirmar pela coordenação.*
- Exportação Excel do colaborador continua com a competência inteira (§6). *A confirmar pela coordenação.*

Visibilidade por usuário e serviço (decisão de 07/12/2026, pedida pela coordenação):
- A gerência define, na tela **Equipe**, o que cada pessoa vê de **cada serviço** nas Rotinas, **independente do cargo**: **Todas as rotinas**, **Só as da carteira dele** (a regra de 30/11 acima: responsável ou analista da empresa) ou **Não vê** (a coluna do serviço some do quadro). Os serviços aparecem agrupados (Folha; Guias: FGTS, INSS, DCTFWeb; 13º salário), com atalho para aplicar a mesma opção ao grupo inteiro.
- Sem configuração vale o **padrão do cargo**: colaborador "carteira"; visualizador "todas". O **gerente vê sempre tudo** e não pode ser restringido.
- Ver não dá permissão de alterar: quem edita continua sendo definido pelo cargo (visualizador só lê, mesmo vendo todas).
- A mesma condição vale no servidor nas Rotinas: abrir, salvar, marcar etapa, alteração em massa, totais e filtros; e nos links "abrir em Rotinas" das outras telas. Painel, Cronograma, Conferência com o Acessórias e exportação Excel continuam mostrando tudo, inclusive o serviço marcado como "Não vê". *A confirmar pela coordenação.*
- No quadro, célula de atividade que existe mas a pessoa não vê aparece como "Fora da carteira"; "Não aplicável" só quando não há atividade daquele serviço na competência (ou o status gravado é não aplicável).
- Cada alteração gera linha no histórico (entidade `usuario`, ação `visibilidade`), com o antes e o depois por serviço.

Alteração em massa nas Rotinas (decisão de 30/11/2026):
- **Quem:** gerente e colaborador, só nas atividades que vê; visualizador não. Só em competência aberta (o botão nem aparece em competência fechada).
- **Fluxo:** modo "Alterar em massa" → escolher o **serviço** (obrigatório) → marcar as empresas (atividades visíveis daquele serviço, respeitando os filtros da tela; "marcar todas do filtro") → formulário: status (opcional), etapas a marcar/desmarcar (opcional; agrupadas por tipo de folha quando o serviço tem etapas específicas por tipo, §4), pendências e observações (cada uma: **não alterar** [padrão], **acrescentar** ou **substituir**) e, se o status for concluída, uma data de conclusão e um "confirmo a entrega" únicos para o lote. Antes de aplicar, tela de confirmação com código e razão social das empresas e a quantidade. *Opções acrescentar/substituir: a confirmar pela coordenação.*
- **Fora da massa** (só na edição individual): responsável; marcar ou desfazer `nao_aplicavel`; desfazer conclusão. *Não aplicável e desfazer conclusão fora da massa: a confirmar pela coordenação.*
- **Regras por atividade**, as mesmas da edição individual: concluída e não aplicável travadas para o colaborador; `suspensa` exige motivo (um motivo único para o lote, sem senha/login/CID); `aguardando_documentacao` exige pendências (a atividade que ficaria sem pendências é recusada); data de conclusão não futura e não anterior ao 1º dia da competência; etapas de atividade concluída só a gerência; não aplicável não tem etapas; cada atividade recebe só as etapas do seu tipo de folha — se o lote escolheu etapas e nenhuma é do tipo dela (ou uma do tipo dela não está no checklist), a atividade é recusada com o motivo.
- **Ordem em cada atividade:** etapas primeiro, depois status. Sem a etapa de entrega marcada: colaborador → atividade recusada, com o nome da etapa; gerente → segunda confirmação para o lote ("concluir mesmo sem a etapa de entrega"), gravada no histórico de cada atividade (sem ela, essas atividades são recusadas).
- **Aplicação parcial:** cada atividade em sua transação (tudo ou nada naquela atividade); as demais seguem. O resultado mostra aplicadas, sem alteração e recusadas com o motivo.
- **Lote inteiro recusado, nada gravado,** se: competência fechada, sem permissão, nenhuma empresa selecionada, data de conclusão ausente/inválida/futura/anterior à competência, motivo ausente quando exigido, texto inválido (LGPD), conclusão sem confirmação da entrega.
- O servidor refaz a seleção: cada atividade tem de ser da competência e do serviço escolhido e passar na permissão de edição (inclui a carteira do colaborador); senão é recusada.
- **Concorrência:** a versão de cada atividade é guardada ao montar a seleção; se mudou até a aplicação, a atividade é recusada ("alterada por outra pessoa; recarregue").
- **Histórico:** uma linha por atividade e ação, como na edição individual (anotações só com o nome do campo, nunca o texto), marcadas como alteração em massa com o identificador do lote.
- A massa **nunca altera prazo**.
- **Tamanho do lote:** no máximo **100 atividades por vez**; acima disso o lote inteiro é recusado ("marcar todas" marca as primeiras 100 do filtro). *A confirmar pela coordenação.*
- O que é aplicado é exatamente o que foi mostrado na confirmação: se o formulário ou a seleção mudarem depois da revisão, nada é gravado. A segunda confirmação da gerência vale só para as atividades listadas nela. "Substituir" com o campo vazio apaga o texto atual, e a confirmação avisa ("apagar as pendências/observações atuais").
- Atividade de outra carteira, de outro serviço ou de outra competência que chegue na seleção não tem nome nem etapas mostrados: aparece só como "Atividade #id", recusada.

## 4. Etapas (checklists dos fluxogramas do DP)

**Folha (variáveis, fixa, pró-labore):** Informações recebidas · Lançado/importado na Domínio · Cálculo conferido · Enviada para validação · Validada pelo cliente · Relatórios salvos · eSocial transmitido (S-1200/1210/1299) · Enviada ao cliente.
Indicador "aguardando validação do cliente" = "Enviada para validação" marcada e "Validada pelo cliente" não.

**Folha doméstica:** Informações recebidas · Folha lançada no eSocial Doméstico · Cálculo conferido · Enviada para validação · Validada pelo cliente · Recibos salvos na pasta · Folha encerrada no eSocial · Enviada ao cliente.

**FGTS:** Guia emitida (FGTS Digital) · Salva na pasta · Enviada ao cliente. Doméstica: DAE emitido (eSocial Doméstico) · Salvo na pasta · Enviado ao cliente.
**INSS:** DARF emitido (DCTFWeb) · Salvo na pasta · Enviado ao cliente. Doméstica: DAE.
**DCTFWeb:** Valores conferidos · Transmitida.
**13º 1ª/2ª parcela:** Cálculo conferido · Recibos e extrato salvos · (2ª: eSocial 13º transmitido) · Enviado ao cliente.
**Guias do 13º:** Guia/DARF emitida · Enviada ao cliente.

## 5. Solicitações por demanda

Tipos: admissão, férias, rescisão, 13º avulso, afastamento, lançamento de rubricas.
**Prazo:** 1º dia útil **após** o recebimento da solicitação; se a documentação estiver incompleta, 1º dia útil após a data em que ficou completa (enquanto incompleta: sem prazo, status `aguardando_documentacao`).
**Responsável padrão:** o analista da empresa, para todos os tipos (inclusive rescisão). Não existe mais responsável de rescisões separado (decisão do DP em 24/11/2026): o analista faz todas as obrigações da empresa.

Etapas:
- **Admissão:** Documentos salvos na pasta · Cadastro na Domínio · Relatórios admissionais gerados · Enviado ao cliente.
- **Férias:** Cálculo na Domínio · Recibo conferido · Enviado ao cliente · Recibo salvo na pasta.
- **Rescisão:** Extrato FGTS p/ fins rescisórios solicitado · Extrato recebido (24h) · Cálculo/TRCT conferido · Enviado para validação · Validado pelo cliente · eSocial enviado · Guia rescisória FGTS (se aplicável) · Seguro-desemprego (se aplicável) · Documentos enviados ao cliente.
- **13º avulso:** Cálculo conferido · Recibos e extrato salvos · Enviado ao cliente.
- **Afastamento** (proposta 23/11/2026, a validar): Lançado na Domínio · eSocial enviado (S-2230) · Enviado ao cliente. Guarda só tipo e datas — nada de atestado ou CID.
- **Lançamento de rubricas** (proposta 23/11/2026, a validar): Lançadas na Domínio · Conferidas · Enviado ao cliente.
- **Outra:** Enviado ao cliente.

A etapa de entrega de cada tipo é a que tem "enviado(s) ao cliente" (`indica_entrega` em `solicitacao_modelo_etapas`).

Acompanhamento (decisões de 23/11/2026):
- Status como §3, sem `nao_aplicavel`; revisão interna exige a etapa de entrega marcada e a documentação completa (30/11/2026); concluir a partir da revisão exige "Revisado" marcado (02/12/2026, §3). Concluir exige confirmar a entrega e a data (não antes do recebimento, não futura); sem a etapa de entrega marcada, só gerente conclui, com segunda confirmação. Desfazer conclusão: só gerente, com motivo.
- Nunca excluir: lançamento errado ou desistência do cliente → `suspensa` com motivo (sai das contagens de atraso).
- Documentação incompleta: sem prazo e `aguardando_documentacao` (com o que falta). Ao informar a data em que ficou completa, o prazo passa a ser o 1º dia útil seguinte. Não conclui com documentação incompleta.
- Responsável: o padrão acima, ou outro escolhido por quem lança; depois de criada, só gerente troca. Empresa e data de recebimento também só gerente altera depois de criada; o tipo não muda.
- Data de documentação completa: depois de gravada, só a gerência corrige ou apaga (ela define o prazo). Solicitação concluída não muda datas nem documentação sem antes desfazer a conclusão. Conclusão não antes da documentação completa.
- Histórico de toda mudança de status, responsável, etapa, documentação e cadastro — sem o nome do funcionário nem os textos livres (título, observações, pendências). **Exceção:** o motivo de suspensão/cancelamento ou de desfazer conclusão vai para o histórico (como nas rotinas); a tela avisa para não escrever nome de funcionário nem dado de saúde no motivo. *A confirmar pela coordenação.*

## 6. Competência

- Abrir (gerente): cria um registro por empresa ativa × serviço da competência (aplicável → `pendente` com prazo; senão `nao_aplicavel`). Empresas entram se `inicio_competencia <= competência` e (`saida_competencia` nula ou `>=` competência). O registro guarda o tipo de folha da empresa na abertura (prazo e etapas ficam congelados).
- Sequência: a primeira competência é o mês corrente; depois, sempre a seguinte à última, até o mês corrente e, **nos últimos 7 dias do mês, também a do mês seguinte** (decisão 24/11/2026; antes era só até o mês corrente).
- Bloqueio: não abre enquanto houver empresa elegível marcada "Tipo de folha vazio na importação" — sem o tipo, todos os serviços dela virariam `nao_aplicavel` (status final). Decisão 23/11/2026.
- Fechar: avisa quantas atividades não estão concluídas (tudo que não é `concluida` nem `nao_aplicavel`, inclusive as em revisão interna) e exige confirmação para fechar mesmo assim; salva um Excel da competência como cópia de segurança.
- Fechar (gerente): congela aplicabilidade e status; vira somente leitura. Reabrir só pela gerência, com registro em histórico.
- Empresa incluída com competência aberta ganha seus registros na hora.
- Exportação Excel (implementada em 23/11/2026, **a confirmar pela coordenação**): qualquer usuário ativo, inclusive visualizador, baixa a planilha da competência; cada exportação fica no histórico (quem e quando). Contém código, razão social, tipo de folha, situação, prazos, responsável, datas, etapas, **pendências e observações** (texto livre). Não contém CPF/CNPJ. O mesmo arquivo é a cópia de segurança do fechamento.

## 6b. Cadastro de clientes (tela /clientes, 24/11/2026)

- Todos os usuários ativos consultam; **só a gerência cadastra e altera**. CNPJ/CPF não aparece para o visualizador. Cliente nunca é excluído: sai por "inativo" ou pela última competência atendida.
- O **analista** do cliente define a carteira de cada pessoa: recebe as atividades na abertura da competência e todas as solicitações, inclusive rescisões (24/11/2026: deixou de existir o responsável de rescisões).
- Trocar o analista **repassa** (opção marcada por padrão) o que está em aberto nas competências abertas: atividades não concluídas e solicitações em aberto que ainda estavam com o responsável anterior. O que a gerência já tinha passado a outra pessoa e o que está concluído ficam como estão. Cada repasse vai para o histórico.
- Cliente novo ou reativado com competência aberta ganha as atividades na hora (§6). Trocar o tipo de folha: o registro congela o tipo na abertura. Se a empresa já tem atividades em competência aberta, a tela pergunta (só gerência) se a troca vale **a partir da próxima competência** (as abertas ficam como estão) ou **agora** (08/12/2026). "Agora", em cada competência **aberta** (fechada nunca muda):
  - atividade **concluída** não muda (entrega já feita; mantém o tipo anterior) — a tela avisa quantas;
  - nas demais, o tipo congelado passa a ser o novo e o prazo é recalculado por ele;
  - o novo tipo não prevê o serviço (§2) ou há exceção da empresa → `nao_aplicavel`, sem prazo ("Revisado"/"Auditado" são desmarcados e ficam no histórico); atividade `suspensa` continua suspensa (só perde o prazo);
  - estava `nao_aplicavel` porque o tipo anterior não previa o serviço e o novo prevê → volta a `pendente`, com prazo e etapas. "Não aplicável" marcado pela gerência (o tipo anterior previa o serviço) continua não aplicável;
  - as etapas passam a ser as do novo tipo (§4); etapa com a mesma descrição leva a marcação, e a etapa de entrega marcada passa para a entrega do novo tipo (os nomes variam, ex.: "Enviada"/"Enviado ao cliente"); as outras saem (as marcadas que saíram ficam no histórico);
  - atividade em revisão interna (fora da folha) que ficar sem a entrega marcada volta a `em_andamento`, com "Revisado"/"Auditado" desmarcados;
  - cada atividade alterada gera histórico (tipo de folha e, se mudou, status, com o motivo "tipo de folha alterado no cadastro do cliente"); a competência registra o resumo.

  Se o cliente deixa de ser atendido numa competência já aberta, a tela avisa — as atividades não são apagadas; a gerência marca "não aplicável" em Rotinas.
- **Grupo** (grupo de empresas, ex.: Fast) e **segmento** (atividade da empresa, ex.: produtor rural) são campos **separados**: uma empresa pode estar num grupo e ser de um segmento ao mesmo tempo. Segmento é texto livre editado pela gerência; a importação da carteira grava "Produtor rural" quando o tipo da planilha é PRODUTOR RURAL e o segmento está vazio (decisão de 08/12/2026).
- **Auditor** do cliente (08/12/2026): só a gerência define; ver §3, "Auditoria".
- Marcações automáticas de revisão: escolher o tipo de folha resolve "Tipo de folha vazio na importação"; cliente com folha e sem analista fica marcado "Empresa com folha sem analista".

## 6a. Avisos do Onvio (fase 4, 23/11/2026)

- O aviso de trâmite não diz se quem mexeu foi o cliente ou o analista: todo evento novo volta o aviso para "não conferido" até alguém da equipe conferir.
- **Destaque na tela de pendências:** aviso não concluído no Onvio cujo último evento já passou do 1º dia útil seguinte (mesma régua das solicitações por demanda, §5). Regra operacional, sem prazo legal. *A confirmar pela coordenação.*
- Conferir, confirmar cliente e criar solicitação a partir do aviso: gerente e colaborador. Trocar um cliente já confirmado: só gerente.

## 6c. Conferência com o Acessórias (decisões do DP em 24/11/2026)

O Acessórias é o sistema em que o escritório envia documentos e guias aos clientes. A conferência compara o que está lá com os registros do DP.

- **Somente leitura nos dois lados.** O sistema só consulta o Acessórias (nunca inclui, altera ou exclui nada lá) e **a conferência não altera** status, etapa, prazo, data de conclusão nem aplicabilidade de nenhum registro. Ela só aponta; quem corrige é a pessoa, pela tela de Rotinas e com as regras do §3.
- **Envio pelo Acessórias não conclui nem sugere conclusão.** O envio pode ter sido por outro canal (Onvio, e-mail, Digisac); a conferência mostra a diferença e a pessoa conclui em Rotinas, se for o caso.
- **Prazo de referência é sempre o interno** (§1). Prazo técnico e data de atraso do Acessórias aparecem só como colunas informativas, sem marcar a linha como divergência. O "atrasada" do Acessórias tem rótulo próprio e não muda o "em atraso" interno.
- **Mapa obrigação do Acessórias → serviço** (departamento Pessoal):

| Serviço | Obrigação no Acessórias |
|---|---|
| folha | `RecibodePagamento`; domésticas: `Recibo de Pagamento - Doméstica` |
| fgts | `GUIA FGTS`; domésticas: `GUIA DAE` |
| inss | `GUIA DARF INSS-IRRF`; domésticas: `GUIA DAE` (a mesma guia vale para fgts e inss) |

  `ExtratoMensal` vai junto com a folha e é complementar (não é a entrega da folha), assim como relatórios de FGTS Digital, encargos e líquidos. 13º, DCTFWeb, férias, admissão e parcelamentos ficam fora desta conferência.
- **Chave do cruzamento:** CNPJ/CPF do cliente (`empresas.documento`; domésticas pelo CPF) × serviço × competência. Cliente sem documento ou com documento repetido fica em "verificar cadastro".
- **Situações apontadas** (por empresa × serviço × competência):

| Situação | Quando |
|---|---|
| Em dia | concluída no DP e enviada no Acessórias (data diferente da conclusão: só aviso) |
| Enviado no Acessórias, aberto no DP | enviado lá; no DP pendente, em andamento, aguardando documentação ou em revisão interna → conferir em Rotinas |
| Concluído no DP sem envio no Acessórias | concluída no DP; lá não enviada ou sem a obrigação → verificar o envio (concluída no DP e "Dispensada" lá = aplicabilidade diferente) |
| Aberto nos dois | não enviado lá e não concluído no DP (o atraso interno segue o §3) |
| Aplicabilidade diferente | não aplicável/suspensa no DP e a obrigação ativa lá, ou aplicável no DP e "Dispensada" lá → gerência avalia (marcar/desfazer "não aplicável" e trocar tipo de folha seguem §3 e §6b) |
| Sem a obrigação no Acessórias | aplicável no DP e a obrigação não existe lá |
| Fora da carteira | obrigação lá e cliente sem registro no DP na competência |
| Verificar | mais de uma entrega para a mesma chave; situação desconhecida do Acessórias; data de envio com situação de não enviada ou "Dispensada"; cadastro sem documento, com documento inválido ou repetido entre clientes; consulta com erro, ainda não feita ou incoerente (sem dados, mas com entregas) |
| Guia não lida | enviada há mais de 5 dias corridos e o cliente não abriu (*prazo a confirmar*) |

  Não aplicável nos dois lados = em dia. Competência fechada também é conferida (só leitura, como todo o resto).
- **Quem usa:** todos os usuários ativos veem a conferência (CNPJ/CPF oculto para o visualizador, como no §6b); só a gerência dispara a atualização manual. A atualização automática roda nos dias úteis às 07:00, 12:00 e 17:00 (`ACESSORIAS_HORARIOS`) para a **competência em entrega** — a do mês anterior, porque folha e guias da competência M são entregues no mês M+1, mesmo que ela não exista no sistema — e para as competências abertas. A tela abre na competência em entrega quando ela já foi consultada; senão, na aberta mais antiga (decisões de 25/11/2026).
- **Visualização e linha do tempo da entrega (25/11/2026).** A API não tem campo de data de visualização; o histórico da entrega no Acessórias traz, em texto, o envio da guia (com canal: agendamento, e-mail, WhatsApp), as mudanças de situação e o acesso do cliente ao arquivo. Regras:
  - **Visualização exata:** a primeira e a última linha "acessou o arquivo" do histórico dão data/hora da 1ª e da última visualização (e quantas houve). O Acessórias só registra assim o acesso pelo link do e-mail.
  - **Visualização detectada (reserva):** se a guia está "lida" sem linha de acesso no histórico, a tela mostra o intervalo entre a última atualização em que estava "não lida" e a primeira em que apareceu "lida" (precisão = frequência das atualizações). Guia que já estava lida na primeira consulta: "lida antes do acompanhamento".
  - **Linha do tempo:** data/hora de cada envio (com canal), mudança de situação (de → para), anexo enviado (sim/não) e visualizações, e quem fez a entrega no escritório.
- **LGPD:** o texto do histórico é lido só em memória. Gravamos apenas datas/horas, situação, canal e se houve anexo — **nunca** nome, e-mail, telefone/WhatsApp ou IP do cliente, nome de arquivo nem texto livre (pode ter dados de funcionários). O token de acesso fica só no `.env` do servidor.
- *Em aberto:* significado exato de prazo técnico × data de atraso do Acessórias; prazo para cobrar guia não lida.

## 7. Feriados

Tabela `feriados` (nacionais, Carnaval segunda e terça, Sexta-feira Santa, Corpus Christi, Consciência Negra 20/11 e os municipais de Goiânia 24/05 e 24/10). Gerência mantém pela tela. Carga inicial 2026–2027 em `database/seeds/feriados.sql`.

## 8. Casos de teste de referência (feriados 2026–2027 carregados)

| Competência | Serviço / tipo | Prazo esperado |
|---|---|---|
| 2026-11 | folha / variável | 2026-12-03 |
| 2026-11 | folha / doméstica | 2026-12-02 |
| 2026-11 | folha / fixa | 2026-11-30 |
| 2026-12 | folha / variável | 2027-01-06 |
| 2026-12 | folha / doméstica | 2027-01-05 |
| 2026-12 | folha / fixa | 2026-12-30 |
| 2027-01 | folha / fixa | 2027-02-01 (30/01 é sábado) |
| 2027-02 | folha / fixa | 2027-03-01 (base 28/02, domingo — ver pendência) |
| 2026-11 | fgts | 2026-12-14 |
| 2026-11 | dctf | 2026-12-21 (20/12 é domingo) |
| 2026-12 | dctf | 2027-01-20 |
| 2027-01 | fgts | 2027-02-15 (14/02 é domingo) |
| 2027-01 | dctf | 2027-02-22 (20/02 é sábado) |
| 2027-02 | fgts | 2027-03-15 |
| 2027-02 | dctf | 2027-03-22 |
| 2026-11 | d13a | 2026-11-25 |
| 2026-11 | f13a | 2026-12-14 |
| 2026-12 | d13b | 2026-12-14 |
| 2026-12 | i13b / f13b | 2027-01-14 |
| Solicitação recebida 2026-11-19 | — | 2026-11-23 (20/11 feriado + fim de semana) |
| Solicitação recebida 2026-11-20 | — | 2026-11-23 |
| Solicitação recebida 2026-12-24 | — | 2026-12-28 |
