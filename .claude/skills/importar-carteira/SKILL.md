---
name: importar-carteira
description: Importa ou atualiza a carteira de empresas do DP a partir de CSV (database/seeds/private/clientes.csv ou planilha de controle exportada), criando analistas, empresas e marcações de revisão. Use na carga inicial ou quando o DP mandar planilha nova.
---

# Importar carteira de empresas

Arquivo padrão: `database/seeds/private/clientes.csv` (separador `;`, UTF-8). **Fora do git** — contém CNPJ/CPF.

Colunas: `codigo; codigo_dominio (S/N); razao_social; documento; grupo; qtd_funcionarios; tipo_folha; analista; terceirizado; canal_recebimento; canal_envio; observacao_fixa; inicio_competencia`

A coluna antiga `resp_rescisao` (arquivos anteriores a 24/11/2026) é aceita e **ignorada**, com aviso no relatório: não existe mais responsável separado para rescisões — o analista faz todas as obrigações da empresa.

`tipo_folha`: `variavel | fixa | domestica | prolabore | sem_folha`. Domésticas usam código `D01..Dnn` e `codigo_dominio = N` (processo no eSocial, sem código na Domínio).

## Command

Implemente `php artisan dp:importar-carteira {arquivo} {--simular}`:
1. Ler o CSV e normalizar: trim, nomes de analista em maiúsculas, documento só dígitos com zeros à esquerda (14 para CNPJ, 11 para CPF).
2. Criar analistas que não existirem em `usuarios` (papel `colaborador`, `ativo = false` até o gerente ativar e definir acesso).
3. **Upsert por `codigo`**: atualiza cadastro e nunca apaga empresa. Empresa que sumiu do arquivo só aparece no relatório; a gerência decide a saída.
4. Marcar `revisar` quando faltar analista em empresa com folha ou o tipo de folha estiver vazio.
5. Gravar em `historico` (entidade `empresa`, ação `importacao`).
6. `--simular`: não grava; mostra novas, alteradas (diff de campos), ausentes e com revisão.

Resultado esperado na carga inicial: 175 empresas (91 variáveis, 35 fixas, 20 domésticas, 13 pró-labore, 16 sem folha) e 4 analistas (EDUARDA, GISELE, JOÃO, KELEN).

## Empresas que faltam na carteira, sem obrigações

`php artisan dp:importar-empresas-sem-folha {arquivo} --por=<e-mail do gerente ativo> [--inicio=AAAA-MM] [--simular]`

Use quando o DP mandar uma lista de empresas que faltam cadastrar e que **não têm folha**. Não use o `dp:importar-carteira` para isso: ele faz upsert e sobrescreveria cadastros existentes com os campos vazios do arquivo.
- CSV `;` UTF-8, cabeçalho `codigo;razao_social;documento` (documento só dígitos, zeros à esquerda completados; vazio é aceito).
- **Só cria.** Código já cadastrado (sem diferença de maiúsculas, inclusive empresa inativa) é **pulado** e listado — o cadastro existente nunca é alterado.
- CNPJ/CPF repetido (com empresa já cadastrada ou dentro do arquivo) **não** impede o cadastro: produtor rural/pessoa física pode ter vários códigos. Só aparece como informação ("compartilham CNPJ/CPF com outra"). O relatório nunca mostra o número.
- Empresa nova: `tipo_folha = sem_folha`, sem analista (sem marcação de revisão), ativa, `codigo_dominio` S (N quando o código é `D01..Dnn`), início = `--inicio` ou a competência aberta mais antiga (sem competência aberta, `--inicio` é obrigatório).
- Grava por `SalvarCliente::criar` (mesma validação da tela, histórico `criacao` com o autor do `--por`) e gera os registros das competências abertas a partir do início — todos `nao_aplicavel` (o comando desfaz tudo se algum vier aplicável).
- Uma transação: qualquer linha com erro (código inválido/repetido, razão social vazia, CNPJ/CPF inválido) → nada é gravado; o relatório lista linha e motivo.
- `--simular`: não grava; mostra novas, puladas por código, as que compartilham CNPJ/CPF (informação) e erros.

## Nunca importar
Senhas, logins de portais (gov.br, Conectividade Social, Empregador Web) ou observações com credenciais. Se a origem tiver essas colunas, ignore e avise no relatório. A planilha antiga do DP tinha senhas em texto aberto — elas não podem entrar no sistema.

## Planilha mensal de controle (.xls) do DP
Aba da competência (ex. "10 2026"). Colunas: `CÓDIGO, RAZÃO SOCIAL, CNPJ/CPF, GRUPO, FUNCIONÁRIOS, RESPONSAVEL FOLHA, RESPONSÁVEL RESCISÕES, TERCEIRIZAÇÃO, CLASSIFICAÇÃO, MEIO DE RECEBIMENTO INFORMAÇÕES, MEIO DE ENVIO FOLHA`. `RESPONSAVEL FOLHA` → `analista`; `RESPONSÁVEL RESCISÕES` é descartada (24/11/2026: o analista faz também as rescisões).
Mapeamento de `CLASSIFICAÇÃO`: FOLHA VARIÁVEL e PRODUTOR RURAL → `variavel`; FIXAS → `fixa`; DOMESTICA → `domestica`; PRÓ -LABORE → `prolabore`; SEM FOLHA, SEM FUNCIONÁRIO, SEM MOVIMENTO, FOLHA COM OUTRA CONTABILIDADE → `sem_folha`. Corrigir grafias (ACESSSÓRIAS → ACESSÓRIAS). "NÃO APLICÁVEL"/"SEM MOVIMENTO" no responsável = sem analista.
