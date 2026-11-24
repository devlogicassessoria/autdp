---
name: bootstrap-projeto
description: Cria a base Laravel do Logic DP neste repositório (Laravel + Livewire + Pest + Postgres), as migrations a partir de database/schema.sql, os seeders e o primeiro login. Use uma única vez, no início, ou para recriar o ambiente do zero.
disable-model-invocation: true
---

# Bootstrap do projeto

Pré-requisitos: PHP 8.4+ com `pdo_pgsql`, `intl` e `zip`, Composer e Docker (para o Postgres).

1. **Laravel** — Criar o app num diretório temporário e trazer para a raiz sem sobrescrever `CLAUDE.md`, `README.md`, `docs/`, `database/schema.sql`, `database/seeds/`, `.claude/`, `.gitignore`, `.env.example` e `docker-compose.yml`:
   ```bash
   composer create-project laravel/laravel /tmp/logic-dp-app
   rsync -a --ignore-existing /tmp/logic-dp-app/ ./
   composer require livewire/livewire
   composer require --dev pestphp/pest pestphp/pest-plugin-laravel laravel/pint
   ./vendor/bin/pest --init
   ```
2. **Banco** — `cp .env.example .env` (banco `projetosdev` do Postgres da máquina); `php artisan key:generate`; `php artisan dp:criar-schema`. Em `config/database.php`, conexão `pgsql` com `'search_path' => env('DB_SCHEMA', 'logic_dp')` — um único schema, nomes sem qualificação.
3. **Migrations** — Gerar a partir de `database/schema.sql`, nesta ordem: enums → usuários → empresas → catálogo (serviços, etapas, exceções, feriados) → competências e registros → solicitações → histórico → integração → views. Seguir a skill `migracao-postgres`. O model `User` usa `usuarios` para autenticação.
4. **Seeders** — `ServicosSeeder` e `FeriadosSeeder` executando `database/seeds/servicos.sql` e `feriados.sql`; `UsuarioGerenteSeeder` lendo `DP_GERENTE_EMAIL` e `DP_GERENTE_SENHA` do `.env` (nunca senha fixa no código).
5. **Carteira** — Implementar e rodar a skill `importar-carteira`.
6. **Prazos** — Implementar a skill `regras-prazos-dp` com o dataset completo antes de qualquer tela.
7. **Verificação** — `php artisan migrate:fresh --seed`, `php artisan dp:importar-carteira database/seeds/private/clientes.csv`, `./vendor/bin/pest`. Esperado: 9 serviços, 43 etapas, 30 feriados, 175 empresas.
8. Commit: "Cria base Laravel do Logic DP".

Próxima fase: `docs/roadmap.md`.
