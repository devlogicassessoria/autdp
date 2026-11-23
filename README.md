# Logic DP

Sistema de gestão das rotinas do Departamento Pessoal da Logic Assessoria Empresarial — controle por empresa e competência de folha, guias, DCTFWeb, 13º e solicitações por demanda, com os avisos do Onvio integrados via n8n.

**Stack:** PHP 8.4+ · Laravel · Livewire · PostgreSQL 16 · Pest · n8n · Docker (produção: Caddy + PHP-FPM + Postgres)

## Começando com o Claude Code

1. Instale PHP 8.4+ (com `pdo_pgsql`, `intl` e `zip`), Composer, Docker e o Claude Code.
2. Copie a carteira real para `database/seeds/private/clientes.csv` (já vem no pacote; fica fora do git).
3. Abra o Claude Code na pasta do projeto e rode `/bootstrap-projeto`.
4. Depois siga as fases de `docs/roadmap.md`, pedindo uma de cada vez. Exemplo: *"Implemente a fase 2: abrir e fechar competência"*.

O Claude Code lê `CLAUDE.md` automaticamente. Agentes em `.claude/agents/` e skills em `.claude/skills/` (digite `/` para ver as skills).

| Agente | Quando usar |
|---|---|
| `especialista-dp` | Validar regra de negócio antes de implementar |
| `dev-laravel` | Implementar telas, serviços e testes |
| `dba-postgres` | Tabelas, migrations, views, desempenho |
| `integrador-n8n` | Fluxo do Onvio e schema `integracao` |
| `revisor-qualidade` | Revisão antes do commit |

| Skill | Para quê |
|---|---|
| `/bootstrap-projeto` | Criar a base Laravel (uma vez) |
| `/regras-prazos-dp` | Cálculo de prazos e dias úteis |
| `/nova-obrigacao` | Incluir nova obrigação do DP |
| `/migracao-postgres` | Mudanças de banco |
| `/importar-carteira` | Carga/atualização das empresas |
| `/abrir-fechar-competencia` | Ciclo mensal |
| `/integracao-onvio` | Avisos do Onvio |

## Comandos do dia a dia
- `php artisan dp:importar-carteira <csv> [--simular]` — carga/atualização da carteira.
- `php artisan dp:recalcular-prazos` — depois de mudar feriados; só mexe em competências abertas.
- `php artisan dp:usuario listar|criar|alterar|senha` — equipe (senha provisória com troca obrigatória no 1º acesso).
- `php artisan dp:verificar-instalacao [--producao]` — confere banco, cargas, gerente, feriados, permissões e configuração.
- `php artisan dp:importar-onvio --eventos= --solicitacoes=` — avisos já capturados pelo n8n (na troca do fluxo).

## Produção
Guia completo em `docs/implantacao.md`: validação local com `scripts/validar-local.sh` (só docker), servidor com `scripts/deploy.sh` (docker compose), HTTPS automático em https://autdp.logicassessoria.online, backup diário criptografado com cópia externa e teste de restauração.

## Observações
- O hook de formatação em `.claude/settings.json` usa `sh` e `jq`. No Windows, rode o Claude Code pelo WSL ou Git Bash, ou remova o bloco `hooks`.
- Nunca versionar `.env` nem `database/seeds/private/`.
- Se a porta 5432 já estiver ocupada por outro Postgres na máquina, defina `DB_PORT=5433` (ou outra) no `.env`; o `docker-compose.yml` usa a mesma variável.
- Os testes usam o banco `logic_dp_test` no mesmo Postgres (crie uma vez: `CREATE DATABASE logic_dp_test`).
