# Logic DP — Sistema de gestão do Departamento Pessoal

Sistema interno da Logic Assessoria Empresarial (Goiânia/GO) para controlar, **empresa por empresa e competência por competência**, as rotinas do Departamento Pessoal: fechamento de folha, guias (FGTS, INSS), DCTFWeb, 13º salário e as solicitações por demanda (admissão, férias, rescisão), incluindo os avisos que chegam do Onvio.

Este projeto é **independente do painel fiscal**. Não compartilha banco, código nem autenticação com ele.

## Stack

- PHP 8.4+ + Laravel (versão estável atual) — Blade + Livewire para as telas, Alpine.js para interações pequenas
- PostgreSQL 16+ — banco compartilhado `projetosdev`, **schema próprio `logic_dp`** (tudo do sistema fica nele; testes no schema `logic_dp_test`). Nunca tocar nos schemas de outros projetos
- Testes: Pest. Estilo: Laravel Pint (PSR-12)
- Ambiente local: Postgres da máquina (banco `projetosdev`) + `php artisan serve`; validação da produção com `scripts/validar-local.sh`
- Integração: n8n self-hosted em `n8n.logicassessoria.online` envia os avisos do Onvio pelo endpoint HTTPS `POST /api/integracao/onvio/eventos` (token Bearer; só o SHA-256 no `.env`), que chama a função `logic_dp.registrar_evento_onvio`. O Postgres não tem porta pública

## Comandos

```bash
composer install
php artisan dp:criar-schema      # cria o schema logic_dp no projetosdev (uma vez)
php artisan migrate --seed       # cria tabelas e carrega serviços, etapas e feriados
php artisan dp:importar-carteira database/seeds/private/clientes.csv
php artisan serve
./vendor/bin/pest                # testes (só no schema logic_dp_test; trava em tests/TestCase.php)
./vendor/bin/pint                # formatação
```

## Onde está cada coisa

- `docs/regras-negocio.md` — **fonte da verdade** das regras do DP (prazos, status, aplicabilidade). Leia antes de mexer em prazos ou status.
- `docs/modelo-dados.md` e `database/schema.sql` — modelo de dados de referência. As migrations Laravel são a forma executável; mantenha os dois em sincronia.
- `docs/integracao-onvio-n8n.md` — contrato com o n8n (tabelas, campos, regras de leitura dos e-mails do Onvio).
- `docs/roadmap.md` — fases e o que já está decidido.
- `docs/manual-usuario.md` — instruções de uso de cada tela. **As telas não têm legendas fixas** (08/12/2026): instrução vai para o botão "?" (`<x-ajuda>`) e para este manual; na tela só ficam avisos que respondem ao que a pessoa fez ou ao estado do item.
- `database/seeds/private/` — carteira real de clientes. **Fora do git** (contém CNPJ/CPF).

## Regras que nunca podem ser quebradas

1. Controle é **individual por empresa × serviço × competência** (tabela `registros`). Concluir uma empresa nunca altera outra.
2. Nunca marcar `concluida` sem confirmação explícita de entrega/transmissão e data de conclusão.
3. "Em atraso" **não é gravado**: é calculado (prazo < hoje e status não final). Status finais: `concluida`, `nao_aplicavel`, `suspensa`.
4. Prazo em fim de semana/feriado **passa para o próximo dia útil** (decisão do DP em 19/11/2026). Feriados vêm da tabela `feriados`, nunca fixos no código.
5. Não alterar prazos legais/operacionais sem registro em `docs/regras-negocio.md` e aprovação da coordenação.
6. Nunca apagar histórico de competências; competência fechada é somente leitura (só gerente reabre).
7. Toda alteração de status, responsável ou etapa gera linha em `historico`.
8. LGPD: nada de senhas, logins de portais ou dados de saúde (atestados) no banco ou no repositório. Afastamentos guardam só tipo e datas.

## Papéis

- **gerente** (coordenação de DP): abre/fecha/reabre competência, edita cadastro, feriados e equipe, confirma entregas sem etapa.
- **colaborador** (analistas): preenche status, etapas e solicitações.
- **auditor** (08/12/2026): vê as empresas de que é auditor; marca "Auditado" e devolve com motivo. Empresa com auditor só conclui pela revisão interna com "Revisado" e "Auditado" (`docs/regras-negocio.md` §3, "Auditoria").
- **visualizador**: somente leitura.
Permissões verificadas no servidor (Policies/Gates), não só escondendo botões.

## Convenções

- Código, tabelas e colunas em português sem acento (`competencia`, `responsavel_id`). Textos de tela em português do Brasil.
- Datas em `date` (sem hora) para prazos; `timestamptz` para eventos. Fuso `America/Sao_Paulo`.
- Regras de prazo ficam em `app/Domain/Prazos/` como classes puras, com testes de tabela (ver skill `regras-prazos-dp`).
- Mudança de schema: sempre por migration nova, nunca editando migration já aplicada (ver skill `migracao-postgres`).
- Commits pequenos, mensagem em português no imperativo.

## Agentes e skills deste projeto

Agentes (`.claude/agents/`): `especialista-dp`, `dev-laravel`, `dba-postgres`, `integrador-n8n`, `revisor-qualidade`.
Skills (`.claude/skills/`): `bootstrap-projeto`, `regras-prazos-dp`, `nova-obrigacao`, `migracao-postgres`, `importar-carteira`, `integracao-onvio`, `abrir-fechar-competencia`, `controle-entregas-acessorias`.

Fluxo recomendado para qualquer funcionalidade: `especialista-dp` valida a regra → `dev-laravel`/`dba-postgres` implementam com testes → `revisor-qualidade` revisa antes do commit.
