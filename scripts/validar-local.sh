#!/usr/bin/env bash
# Sobe a stack de PRODUÇÃO na máquina local só com "docker" (sem o plugin docker compose), para validar antes do servidor.
# Espelha docker-compose.prod.yml, sempre em https://localhost (certificado local do Caddy).
# Usa o MESMO .env do desenvolvimento: as configurações de produção (debug desligado, https, sessão segura,
# banco interno "db", domínio localhost) são aplicadas por cima, num arquivo temporário apagado em seguida.
# O banco da validação é separado do de desenvolvimento (volume próprio), com a mesma senha do .env.
#
#   scripts/validar-local.sh subir             # build, sobe db/app/web/backup, migrations e cargas
#   scripts/validar-local.sh carteira database/seeds/private/clientes.csv
#   scripts/validar-local.sh artisan dp:usuario criar --nome="Gerente" --email=... --papel=gerente   (demais ações: --por=<e-mail>)
#   scripts/validar-local.sh backup            # roda um backup agora
#   scripts/validar-local.sh restaurar         # restaura o último backup em banco separado e mostra contagens
#   scripts/validar-local.sh descer            # para os contêineres (dados ficam nos volumes)
#   scripts/validar-local.sh apagar            # remove contêineres, volumes e rede (APAGA o banco local de validação)
set -euo pipefail
cd "$(dirname "$0")/.."

ENV_FILE=.env
P=logic-dp-local
REDE=$P
BACKUPS="$PWD/backups-local"
SEGREDOS="${SEGREDOS:-$PWD/secrets}"

# Valor de uma chave do .env (sem aspas nem comentário); vazio se a chave não existir.
valor() { { grep -E "^$1=" "$ENV_FILE" || true; } | head -1 | cut -d= -f2- | sed 's/[[:space:]]#.*$//; s/^"//; s/"$//; s/^'"'"'//; s/'"'"'$//'; }

subir() {
    [ -f "$ENV_FILE" ] || { echo "Falta o .env (copie de .env.example e rode php artisan key:generate)."; exit 1; }
    [ -n "$(valor APP_KEY)" ] || { echo "APP_KEY vazia no .env: rode php artisan key:generate."; exit 1; }
    [ -n "$(valor DB_PASSWORD)" ] || { echo "DB_PASSWORD vazia no .env."; exit 1; }
    DB_DATABASE=$(valor DB_DATABASE); DB_USERNAME=$(valor DB_USERNAME); DB_PASSWORD=$(valor DB_PASSWORD)
    DB_DATABASE=${DB_DATABASE:-logic_dp}; DB_USERNAME=${DB_USERNAME:-logic_dp}
    HTTP_PORT=$(valor HTTP_PORT); HTTP_PORT=${HTTP_PORT:-80}
    HTTPS_PORT=$(valor HTTPS_PORT); HTTPS_PORT=${HTTPS_PORT:-443}
    if [ "$HTTPS_PORT" = "443" ]; then URL=https://localhost; else URL="https://localhost:$HTTPS_PORT"; fi

    # .env do desenvolvimento + configurações de produção por cima (sem aspas/comentários: formato do docker).
    ENV_APP=$(mktemp); chmod 600 "$ENV_APP"; trap 'rm -f "$ENV_APP"' EXIT
    python3 - "$ENV_FILE" "$ENV_APP" "$URL" <<'PY'
import re, sys
origem, destino, url = sys.argv[1:]
forcar = {
    'APP_ENV': 'production', 'APP_DEBUG': 'false', 'APP_URL': url, 'APP_DOMAIN': 'localhost',
    'LOG_CHANNEL': 'stderr', 'LOG_LEVEL': 'info', 'SESSION_DRIVER': 'database', 'SESSION_SECURE_COOKIE': 'true',
    'SESSION_ENCRYPT': 'true', 'SESSION_LIFETIME': '480', 'CACHE_STORE': 'database', 'QUEUE_CONNECTION': 'sync',
    'DB_HOST': 'db', 'DB_PORT': '5432', 'DP_BACKUP_DIR': '/backups',
}
linhas = []
for l in open(origem, encoding='utf-8'):
    m = re.match(r'^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$', l)
    if not m or m.group(1) in forcar:
        continue
    v = m.group(2)
    if len(v) >= 2 and v[0] == v[-1] and v[0] in '"\'':
        v = v[1:-1]
    else:
        v = re.sub(r'\s+#.*$', '', v)
    linhas.append(f'{m.group(1)}={v}')
linhas += [f'{k}={v}' for k, v in forcar.items()]
open(destino, 'w', encoding='utf-8').write('\n'.join(linhas) + '\n')
PY
    mkdir -p "$BACKUPS" "$SEGREDOS/rclone"
    if [ ! -s "$SEGREDOS/backup_senha" ]; then
        (umask 077; head -c 48 /dev/urandom | base64 > "$SEGREDOS/backup_senha")
        echo "Gerada $SEGREDOS/backup_senha (guarde-a: sem ela o backup não abre)."
    fi

    docker build -q -f docker/app/Dockerfile -t logic-dp-app:local . >/dev/null
    docker build -q -f docker/web/Dockerfile -t logic-dp-web:local . >/dev/null
    docker build -q -f docker/backup/Dockerfile -t logic-dp-backup:local . >/dev/null
    docker network inspect $REDE >/dev/null 2>&1 || docker network create $REDE >/dev/null

    docker rm -f $P-db $P-app $P-web $P-backup >/dev/null 2>&1 || true
    docker run -d --name $P-db --network $REDE --network-alias db --restart unless-stopped \
        -e POSTGRES_DB="$DB_DATABASE" -e POSTGRES_USER="$DB_USERNAME" -e POSTGRES_PASSWORD="$DB_PASSWORD" \
        -e TZ=America/Sao_Paulo -e PGTZ=America/Sao_Paulo -v $P-pgdata:/var/lib/postgresql/data postgres:16-alpine >/dev/null
    until docker exec $P-db pg_isready -U "$DB_USERNAME" -d "$DB_DATABASE" >/dev/null 2>&1; do sleep 1; done
    # Volume já existente (criado com outra senha): alinha a senha do usuário com a do .env, sem apagar dados.
    printf "ALTER USER \"%s\" PASSWORD :'senha';\n" "$DB_USERNAME" \
        | docker exec -i $P-db psql -q -v senha="$DB_PASSWORD" -U "$DB_USERNAME" -d "$DB_DATABASE" >/dev/null

    docker run -d --name $P-app --network $REDE --network-alias app --restart unless-stopped --env-file "$ENV_APP" \
        -v $P-storage:/var/www/html/storage -v "$BACKUPS":/backups:ro logic-dp-app:local >/dev/null
    docker run -d --name $P-web --network $REDE --restart unless-stopped -e APP_DOMAIN=localhost \
        -p "$HTTP_PORT:80" -p "$HTTPS_PORT:443" -v $P-caddy-data:/data -v $P-caddy-config:/config logic-dp-web:local >/dev/null
    docker run -d --name $P-backup --network $REDE --restart unless-stopped \
        -e PGHOST=db -e PGUSER="$DB_USERNAME" -e PGPASSWORD="$DB_PASSWORD" -e PGDATABASE="$DB_DATABASE" \
        -e RETENCAO_DIAS="$(valor BACKUP_RETENCAO_DIAS)" -e RCLONE_DESTINO="$(valor BACKUP_RCLONE_DESTINO)" \
        -e BACKUP_SENHA_ARQUIVO=/run/secrets/backup_senha -v "$SEGREDOS/backup_senha":/run/secrets/backup_senha:ro \
        -v "$BACKUPS":/backups -v $P-storage:/storage-full:ro -v "$SEGREDOS/rclone":/config/rclone \
        --entrypoint /bin/sh logic-dp-backup:local -c "ln -sfn /storage-full/app/private /storage-private && exec crond -f -l 8" >/dev/null

    sleep 2
    docker exec $P-app php artisan migrate --force
    docker exec $P-app php artisan db:seed --force
    echo "No ar: $URL  (certificado local do Caddy: o navegador avisa na 1ª vez)"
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
    *) sed -n '2,14p' "$0"; exit 1 ;;
esac
