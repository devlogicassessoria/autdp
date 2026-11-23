#!/usr/bin/env bash
# Sobe a stack de PRODUÇÃO na máquina local só com "docker" (sem o plugin docker compose), para validar antes do servidor.
# Espelha docker-compose.prod.yml. Usa portas 8080/8443 e APP_DOMAIN=localhost (certificado local do Caddy).
#
#   ENV_FILE=.env.producao-local scripts/validar-local.sh subir      # build + sobe db, app, web, backup + migrations + cargas
#   scripts/validar-local.sh carteira database/seeds/private/clientes.csv
#   scripts/validar-local.sh artisan dp:usuario criar --nome="Gerente" --email=... --papel=gerente   (demais ações: --por=<e-mail>)
#   scripts/validar-local.sh backup            # roda um backup agora
#   scripts/validar-local.sh restaurar         # restaura o último backup em banco separado e mostra contagens
#   scripts/validar-local.sh descer            # para os contêineres (dados ficam nos volumes)
#   scripts/validar-local.sh apagar            # remove contêineres, volumes e rede (APAGA o banco local de validação)
set -euo pipefail
cd "$(dirname "$0")/.."

ENV_FILE="${ENV_FILE:-.env.producao-local}"
P=logic-dp-local
REDE=$P
BACKUPS="${BACKUPS:-$PWD/backups-local}"
SEGREDOS="${SEGREDOS:-$PWD/secrets}"

valor() { grep -E "^$1=" "$ENV_FILE" | head -1 | cut -d= -f2- | sed 's/[[:space:]]*#.*$//; s/^"//; s/"$//'; }

subir() {
    [ -f "$ENV_FILE" ] || { echo "Crie $ENV_FILE a partir de .env.production.example (APP_DOMAIN=localhost, APP_URL=https://localhost:8443)."; exit 1; }
    mkdir -p "$BACKUPS" "$SEGREDOS/rclone"
    if [ ! -s "$SEGREDOS/backup_senha" ]; then
        (umask 077; head -c 48 /dev/urandom | base64 > "$SEGREDOS/backup_senha")
        echo "Gerada $SEGREDOS/backup_senha (guarde-a: sem ela o backup não abre)."
    fi
    DB_DATABASE=$(valor DB_DATABASE); DB_USERNAME=$(valor DB_USERNAME); DB_PASSWORD=$(valor DB_PASSWORD)

    docker build -q -f docker/app/Dockerfile -t logic-dp-app:local . >/dev/null
    docker build -q -f docker/web/Dockerfile -t logic-dp-web:local . >/dev/null
    docker build -q -f docker/backup/Dockerfile -t logic-dp-backup:local . >/dev/null
    docker network inspect $REDE >/dev/null 2>&1 || docker network create $REDE >/dev/null

    docker rm -f $P-db $P-app $P-web $P-backup >/dev/null 2>&1 || true
    docker run -d --name $P-db --network $REDE --network-alias db --restart unless-stopped \
        -e POSTGRES_DB="$DB_DATABASE" -e POSTGRES_USER="$DB_USERNAME" -e POSTGRES_PASSWORD="$DB_PASSWORD" \
        -e TZ=America/Sao_Paulo -e PGTZ=America/Sao_Paulo -v $P-pgdata:/var/lib/postgresql/data postgres:16-alpine >/dev/null
    until docker exec $P-db pg_isready -U "$DB_USERNAME" -d "$DB_DATABASE" >/dev/null 2>&1; do sleep 1; done

    docker run -d --name $P-app --network $REDE --network-alias app --restart unless-stopped --env-file "$ENV_FILE" \
        -e DB_HOST=db -e DB_PORT=5432 -v $P-storage:/var/www/html/storage -v "$BACKUPS":/backups:ro logic-dp-app:local >/dev/null
    docker run -d --name $P-web --network $REDE --restart unless-stopped -e APP_DOMAIN="$(valor APP_DOMAIN)" \
        -p "$(valor HTTP_PORT):80" -p "$(valor HTTPS_PORT):443" -v $P-caddy-data:/data -v $P-caddy-config:/config logic-dp-web:local >/dev/null
    docker run -d --name $P-backup --network $REDE --restart unless-stopped \
        -e PGHOST=db -e PGUSER="$DB_USERNAME" -e PGPASSWORD="$DB_PASSWORD" -e PGDATABASE="$DB_DATABASE" \
        -e RETENCAO_DIAS="$(valor BACKUP_RETENCAO_DIAS)" -e RCLONE_DESTINO="$(valor BACKUP_RCLONE_DESTINO)" \
        -e BACKUP_SENHA_ARQUIVO=/run/secrets/backup_senha -v "$SEGREDOS/backup_senha":/run/secrets/backup_senha:ro \
        -v "$BACKUPS":/backups -v $P-storage:/storage-full:ro -v "$SEGREDOS/rclone":/config/rclone \
        --entrypoint /bin/sh logic-dp-backup:local -c "ln -sfn /storage-full/app/private /storage-private && exec crond -f -l 8" >/dev/null

    sleep 2
    docker exec $P-app php artisan migrate --force
    docker exec $P-app php artisan db:seed --force
    echo "No ar: $(valor APP_URL)  (certificado local do Caddy: o navegador avisa na 1ª vez)"
    [ "$(valor APP_DOMAIN)" = "localhost" ] || echo "ATENÇÃO: APP_DOMAIN=$(valor APP_DOMAIN) — na validação local use localhost (senão o Caddy tenta o Let's Encrypt)."
}

case "${1:-}" in
    subir) subir ;;
    carteira)
        CSV="${2:?informe o CSV da carteira}"
        docker cp "$CSV" $P-app:/tmp/carteira.csv
        docker exec -u root $P-app chown www-data /tmp/carteira.csv
        docker exec $P-app php artisan dp:importar-carteira /tmp/carteira.csv || true
        docker exec -u root $P-app rm -f /tmp/carteira.csv ;;
    artisan) shift; docker exec -it $P-app php artisan "$@" ;;
    backup) docker exec $P-backup dp-backup ;;
    restaurar)
        ULTIMO=$(ls -1t "$BACKUPS"/logic_dp-*.dump.enc | head -1)
        docker exec $P-backup dp-restaurar "/backups/$(basename "$ULTIMO")" ;;
    descer) docker stop $P-web $P-app $P-backup $P-db >/dev/null && echo "Parado." ;;
    apagar)
        read -r -p "Apagar contêineres, VOLUMES (banco de validação) e rede $REDE? [s/N] " r
        [ "$r" = "s" ] || exit 1
        docker rm -f $P-db $P-app $P-web $P-backup >/dev/null 2>&1 || true
        docker volume rm $P-pgdata $P-storage $P-caddy-data $P-caddy-config >/dev/null 2>&1 || true
        docker network rm $REDE >/dev/null 2>&1 || true ;;
    *) sed -n '2,13p' "$0"; exit 1 ;;
esac
