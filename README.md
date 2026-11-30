# Logic DP

Sistema de gestão das rotinas do Departamento Pessoal da Logic Assessoria Empresarial — controle por empresa e competência de folha, guias, DCTFWeb, 13º e solicitações por demanda, com os avisos do Onvio integrados via n8n.

**Stack:** PHP 8.4+ · Laravel · Livewire · PostgreSQL 16 · Pest · n8n · Docker (produção: Caddy + PHP-FPM + Postgres)

## Começando com o Claude Code

1. Instale PHP 8.4+ (com `pdo_pgsql`, `intl` e `zip`), Composer, Docker (só para validar a produção) e o Claude Code; o banco é o Postgres da máquina (`projetosdev`).
2. Copie a carteira real para `database/seeds/private/clientes.csv` (já vem no pacote; fica fora do git).
3. Abra o Claude Code na pasta do projeto e rode `/bootstrap-projeto`.
4. Depois siga as fases de `docs/roadmap.md`, pedindo uma de cada vez. Exemplo: *"Implemente a fase 2: abrir e fechar competência"*.

### Rodar em Docker na máquina de desenvolvimento

Em vez do `php artisan serve`, dá para subir o sistema em contêiner (perfil `local` do `docker-compose.yml`), com o código da pasta e o Postgres da máquina:

```bash
composer install                              # o vendor/ da pasta é usado pelo contêiner
docker compose --profile local up -d --build  # http://localhost:8000 (porta: DEV_PORT)
docker compose --profile local logs -f        # logs do app, da fila e do agendador
docker compose --profile local exec dev-app php artisan migrate
docker compose --profile local down
```

Mudanças no código valem na hora, sem rebuild. Rebuild só quando mudar `docker/app/` ou as extensões do PHP.

O Claude Code lê `CLAUDE.md` automaticamente. Agentes em `.claude/agents/` e skills em `.claude/skills/` (digite `/` para ver as skills).

| Agente | Quando usar |
|---|---|
| `especialista-dp` | Validar regra de negócio antes de implementar |
| `dev-laravel` | Implementar telas, serviços e testes |
| `dba-postgres` | Tabelas, migrations, views, desempenho |
| `integrador-n8n` | Fluxo do Onvio e tabelas da integração |
| `revisor-qualidade` | Revisão antes do commit |
| `corretor-ux-livewire` | Tela que não mostra o que foi marcado ou só atualiza com F5 |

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
- Banco: o Postgres da máquina, banco compartilhado `projetosdev`, schema `logic_dp` (`DB_SCHEMA`); crie com `php artisan dp:criar-schema` antes do `migrate`. Os outros schemas do `projetosdev` são de outros projetos: o Logic DP nunca os toca.
- Testes: schema `logic_dp_test` no mesmo banco (criado sozinho; `tests/TestCase.php` aborta se a conexão não estiver presa nele).
