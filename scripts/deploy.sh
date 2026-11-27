#!/usr/bin/env bash
# Deploy no servidor (com docker compose). Uso: scripts/deploy.sh
# Ordem: build → backup obrigatório (se já há banco) → migrations com a imagem NOVA (contêiner avulso)
#        → troca dos contêineres → caches → backup (garante o 1º) → verificação.
set -euo pipefail
trap 'echo "deploy.sh: falhou na linha $LINENO (comando: $BASH_COMMAND)" >&2' ERR
cd "$(dirname "$0")/.."
[ -f .env ] || { echo "Falta o .env (copie de .env.example e preencha com os valores de servidor)."; exit 1; }

# Os serviços do docker-compose.yml só sobem no perfil "producao" (evita subir a stack sem querer na máquina de dev).
# Banco externo (padrão): COMPOSE_PROFILES=producao. Postgres em contêiner: producao,banco-container (e DB_HOST=db).
PERFIS="$({ grep -E '^COMPOSE_PROFILES=' .env || true; } | tail -1 | cut -d= -f2- | tr -d '"'"'"' \r')"
case ",${PERFIS}," in *,producao,*) ;; *) PERFIS="producao${PERFIS:+,$PERFIS}" ;; esac
export COMPOSE_PROFILES="$PERFIS"
COMPOSE=(docker compose)
banco_container() { case ",${COMPOSE_PROFILES}," in *,banco-container,*) return 0 ;; *) return 1 ;; esac; }
grep -q '^APP_ENV=production' .env || { echo "O .env do servidor precisa de APP_ENV=production (veja os comentários \"servidor:\" no .env.example)."; exit 1; }
[ -s secrets/backup_senha ] || { echo "Falta secrets/backup_senha (senha de criptografia do backup)."; exit 1; }

git pull --ff-only
export VERSAO="$(git rev-parse --short HEAD)"
"${COMPOSE[@]}" build

if banco_container; then "${COMPOSE[@]}" up -d --wait db; fi

# Conexão com o Postgres (DB_HOST do .env) e se o schema do sistema já existe (decide o backup antes das migrations).
SITUACAO="$("${COMPOSE[@]}" run --rm --no-deps -T --entrypoint sh backup -c \
    'psql -Atqc "select count(*) from information_schema.tables where table_schema = '"'"'${PGSCHEMA:-logic_dp}'"'"' and table_name = '"'"'migrations'"'"'"' \
    2>/dev/null)" || { echo "Não conectou ao Postgres (DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD do .env; confira o pg_hba do servidor do banco para a rede do Docker)."; exit 1; }
if [ "$SITUACAO" = "1" ]; then
    echo "Backup antes das migrations..."
    "${COMPOSE[@]}" up -d backup
    "${COMPOSE[@]}" exec -T backup dp-backup    # falhou → o deploy para aqui (set -e)
else
    echo "Primeiro deploy: sem schema anterior para salvar."
fi

"${COMPOSE[@]}" run --rm --no-deps -T app php artisan dp:criar-schema
"${COMPOSE[@]}" run --rm --no-deps -T app php artisan migrate --force
"${COMPOSE[@]}" up -d
"${COMPOSE[@]}" exec -T app php artisan optimize
"${COMPOSE[@]}" exec -T backup dp-backup
"${COMPOSE[@]}" exec -T app php artisan dp:verificar-instalacao --producao
echo "Deploy da versão $VERSAO concluído."
