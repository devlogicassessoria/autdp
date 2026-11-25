# Regras de negócio do Departamento Pessoal

Fonte da verdade. Toda mudança aqui precisa de aprovação da coordenação de DP e deve ser refletida em `app/Domain/Prazos/` e nos testes.

Histórico de decisões:
- 18/11/2026 — estrutura inicial e carteira de 175 empresas (planilha de controle 11/2026).
- 19/11/2026 — domésticas não têm código na Domínio (processo no eSocial); produtor rural segue o processo da folha com variáveis; FGTS e INSS no dia 14; **DCTFWeb no dia 20**; prazo em dia não útil **passa para o próximo dia útil**.
- 23/11/2026 — competência só pode ser aberta **até o mês corrente** (sempre a seguinte à última); abertura **bloqueada** enquanto houver empresa elegível com tipo de folha vazio na importação.
- 23/11/2026 — solicitações: checklist mínimo de afastamento, rubricas e "outra" (proposta a validar); solicitação **nunca é excluída** (cancelamento = `suspensa` com motivo); concluir sem a etapa de entrega: **só gerente**, como nas rotinas; responsável: quem lança escolhe na criação, **depois só gerente** troca.
- 23/11/2026 — concluir sem a etapa de entrega marcada: **só gerente**, com segunda confirmação, em todos os serviços; marcar/desfazer `nao_aplicavel` e desfazer atividade concluída: **só gerente, com motivo**; trocar responsável da atividade: **só gerente**.
- 24/11/2026 — competência pode ser aberta **antes de o mês começar**: a do mês seguinte libera no **início da última semana do mês** (últimos 7 dias: em novembro, a partir de 24/11; em dezembro, a partir de 25/12), sempre a seguinte à última. Substitui o limite "até o mês corrente" de 23/11. A 2ª parcela do 13º (`d13b`, `i13b`, `f13b`) continua na competência 12.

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
| `concluida` | **Entregue/transmitida** — exige confirmação e data de conclusão |
| `suspensa` | Interrompida por motivo registrado |
| `nao_aplicavel` | Serviço não se aplica à empresa |
| *Em atraso* | **Calculado**: prazo < hoje e status não final. Nunca gravado. |

Edição da atividade (tela de Rotinas, decisões de 23/11/2026):
- Concluir exige confirmar a entrega/transmissão e informar a data (não futura, não anterior ao 1º dia da competência).
- Sem a etapa de entrega marcada ("Enviada ao cliente", "Transmitida" etc.), o colaborador não conclui; o **gerente** conclui com segunda confirmação, registrada no histórico. Vale para todos os serviços.
- `suspensa` exige motivo. Marcar ou desfazer `nao_aplicavel` e desfazer uma atividade `concluida`: só gerente, com motivo. Desfazer conclusão apaga a data de conclusão e a confirmação de entrega.
- Gerente que torna aplicável um serviço não aplicável: o prazo é calculado pelo tipo de folha congelado e as etapas são criadas; se o tipo de folha não prevê o serviço, é recusado.
- Etapas de atividade concluída: só gerente altera.
- Responsável da atividade: só gerente troca (para usuário ativo que pode editar).
- Pendências, observações e motivos não aceitam senhas, logins de portais nem CID (LGPD).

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
- Status como §3, sem `nao_aplicavel`. Concluir exige confirmar a entrega e a data (não antes do recebimento, não futura); sem a etapa de entrega marcada, só gerente conclui, com segunda confirmação. Desfazer conclusão: só gerente, com motivo.
- Nunca excluir: lançamento errado ou desistência do cliente → `suspensa` com motivo (sai das contagens de atraso).
- Documentação incompleta: sem prazo e `aguardando_documentacao` (com o que falta). Ao informar a data em que ficou completa, o prazo passa a ser o 1º dia útil seguinte. Não conclui com documentação incompleta.
- Responsável: o padrão acima, ou outro escolhido por quem lança; depois de criada, só gerente troca. Empresa e data de recebimento também só gerente altera depois de criada; o tipo não muda.
- Data de documentação completa: depois de gravada, só a gerência corrige ou apaga (ela define o prazo). Solicitação concluída não muda datas nem documentação sem antes desfazer a conclusão. Conclusão não antes da documentação completa.
- Histórico de toda mudança de status, responsável, etapa, documentação e cadastro — sem o nome do funcionário nem os textos livres (título, observações, pendências). **Exceção:** o motivo de suspensão/cancelamento ou de desfazer conclusão vai para o histórico (como nas rotinas); a tela avisa para não escrever nome de funcionário nem dado de saúde no motivo. *A confirmar pela coordenação.*

## 6. Competência

- Abrir (gerente): cria um registro por empresa ativa × serviço da competência (aplicável → `pendente` com prazo; senão `nao_aplicavel`). Empresas entram se `inicio_competencia <= competência` e (`saida_competencia` nula ou `>=` competência). O registro guarda o tipo de folha da empresa na abertura (prazo e etapas ficam congelados).
- Sequência: a primeira competência é o mês corrente; depois, sempre a seguinte à última, até o mês corrente e, **nos últimos 7 dias do mês, também a do mês seguinte** (decisão 24/11/2026; antes era só até o mês corrente).
- Bloqueio: não abre enquanto houver empresa elegível marcada "Tipo de folha vazio na importação" — sem o tipo, todos os serviços dela virariam `nao_aplicavel` (status final). Decisão 23/11/2026.
- Fechar: avisa quantas atividades não estão concluídas (tudo que não é `concluida` nem `nao_aplicavel`) e exige confirmação para fechar mesmo assim; salva um Excel da competência como cópia de segurança.
- Fechar (gerente): congela aplicabilidade e status; vira somente leitura. Reabrir só pela gerência, com registro em histórico.
- Empresa incluída com competência aberta ganha seus registros na hora.
- Exportação Excel (implementada em 23/11/2026, **a confirmar pela coordenação**): qualquer usuário ativo, inclusive visualizador, baixa a planilha da competência; cada exportação fica no histórico (quem e quando). Contém código, razão social, tipo de folha, situação, prazos, responsável, datas, etapas, **pendências e observações** (texto livre). Não contém CPF/CNPJ. O mesmo arquivo é a cópia de segurança do fechamento.

## 6b. Cadastro de clientes (tela /clientes, 24/11/2026)

- Todos os usuários ativos consultam; **só a gerência cadastra e altera**. CNPJ/CPF não aparece para o visualizador. Cliente nunca é excluído: sai por "inativo" ou pela última competência atendida.
- O **analista** do cliente define a carteira de cada pessoa: recebe as atividades na abertura da competência e todas as solicitações, inclusive rescisões (24/11/2026: deixou de existir o responsável de rescisões).
- Trocar o analista **repassa** (opção marcada por padrão) o que está em aberto nas competências abertas: atividades não concluídas e solicitações em aberto que ainda estavam com o responsável anterior. O que a gerência já tinha passado a outra pessoa e o que está concluído ficam como estão. Cada repasse vai para o histórico.
- Cliente novo ou reativado com competência aberta ganha as atividades na hora (§6). Trocar o tipo de folha vale a partir da próxima competência (o registro congela o tipo na abertura). Se o cliente deixa de ser atendido numa competência já aberta, a tela avisa — as atividades não são apagadas; a gerência marca "não aplicável" em Rotinas.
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
| Enviado no Acessórias, aberto no DP | enviado lá; no DP pendente, em andamento ou aguardando documentação → conferir em Rotinas |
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
