#!/usr/bin/env bash
# Deploy no servidor (com docker compose). Uso: scripts/deploy.sh
# Ordem: build → backup obrigatório (se já há banco) → migrations com a imagem NOVA (contêiner avulso)
#        → troca dos contêineres → caches → backup (garante o 1º) → verificação.
set -euo pipefail
cd "$(dirname "$0")/.."
# Os serviços do docker-compose.yml só sobem no perfil "producao" (evita subir a stack sem querer na máquina de dev).
export COMPOSE_PROFILES=producao
COMPOSE=(docker compose)

[ -f .env ] || { echo "Falta o .env (copie de .env.example e preencha com os valores de servidor)."; exit 1; }
grep -q '^APP_ENV=production' .env || { echo "O .env do servidor precisa de APP_ENV=production (veja os comentários \"servidor:\" no .env.example)."; exit 1; }
[ -s secrets/backup_senha ] || { echo "Falta secrets/backup_senha (senha de criptografia do backup)."; exit 1; }

git pull --ff-only
export VERSAO="$(git rev-parse --short HEAD)"
"${COMPOSE[@]}" build

if [ -n "$("${COMPOSE[@]}" ps -q db 2>/dev/null)" ]; then
    echo "Backup antes das migrations..."
    "${COMPOSE[@]}" up -d backup
    "${COMPOSE[@]}" exec -T backup dp-backup    # falhou → o deploy para aqui (set -e)
else
    echo "Primeiro deploy: sem banco anterior para salvar."
fi

"${COMPOSE[@]}" up -d db
"${COMPOSE[@]}" run --rm --no-deps -T app php artisan dp:criar-schema
"${COMPOSE[@]}" run --rm --no-deps -T app php artisan migrate --force
"${COMPOSE[@]}" up -d
"${COMPOSE[@]}" exec -T app php artisan optimize
"${COMPOSE[@]}" exec -T backup dp-backup
"${COMPOSE[@]}" exec -T app php artisan dp:verificar-instalacao --producao
echo "Deploy da versão $VERSAO concluído."
