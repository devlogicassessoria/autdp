#!/usr/bin/env bash
# Sobe a stack de PRODUÇÃO na máquina local só com "docker" (sem o plugin docker compose), para validar antes do servidor.
# Usa o MESMO .env e o MESMO banco do desenvolvimento (projetosdev, schema logic_dp): não há Postgres em contêiner.
# As configurações de produção (debug desligado, https em localhost, sessão segura) são aplicadas por cima,
# num arquivo temporário apagado em seguida. Os contêineres usam a rede do host para falar com o Postgres local.
#
#   scripts/validar-local.sh subir             # build, sobe app/scheduler/queue/web/backup, cria o schema, migrations e cargas
#   scripts/validar-local.sh carteira database/seeds/private/clientes.csv
#   scripts/validar-local.sh artisan dp:usuario criar --nome="Gerente" --email=... --papel=gerente   (demais ações: --por=<e-mail>)
#   scripts/validar-local.sh backup            # roda um backup agora (só o schema do sistema)
#   scripts/validar-local.sh restaurar         # restaura o último backup num Postgres TEMPORÁRIO e mostra contagens
#   scripts/validar-local.sh descer            # para os contêineres
#   scripts/validar-local.sh apagar            # remove contêineres e volumes da stack (NÃO toca no banco projetosdev)
set -euo pipefail
cd "$(dirname "$0")/.."

ENV_FILE=.env
P=logic-dp-local
BACKUPS="$PWD/backups-local"
SEGREDOS="$PWD/secrets"

# Valor de uma chave do .env (sem aspas nem comentário); vazio se a chave não existir.
valor() { { grep -E "^$1=" "$ENV_FILE" || true; } | head -1 | cut -d= -f2- | sed 's/[[:space:]]#.*$//; s/^"//; s/"$//; s/^'"'"'//; s/'"'"'$//'; }

carregar() {
    [ -f "$ENV_FILE" ] || { echo "Falta o .env (copie de .env.example e rode php artisan key:generate)."; exit 1; }
    [ -n "$(valor APP_KEY)" ] || { echo "APP_KEY vazia no .env: rode php artisan key:generate."; exit 1; }
    DB_HOST=$(valor DB_HOST); DB_HOST=${DB_HOST:-127.0.0.1}
    DB_PORT=$(valor DB_PORT); DB_PORT=${DB_PORT:-5432}
    DB_DATABASE=$(valor DB_DATABASE); DB_USERNAME=$(valor DB_USERNAME); DB_PASSWORD=$(valor DB_PASSWORD)
    DB_SCHEMA=$(valor DB_SCHEMA); DB_SCHEMA=${DB_SCHEMA:-logic_dp}
    HTTPS_PORT=$(valor HTTPS_PORT); HTTPS_PORT=${HTTPS_PORT:-443}
    if [ "$HTTPS_PORT" = "443" ]; then URL=https://localhost; else URL="https://localhost:$HTTPS_PORT"; fi
}

subir() {
    carregar
    # .env + configurações de produção por cima (sem aspas/comentários: formato do docker).
    ENV_APP=$(mktemp); chmod 600 "$ENV_APP"; trap 'rm -f "$ENV_APP"' EXIT
    python3 - "$ENV_FILE" "$ENV_APP" "$URL" <<'PY'
import re, sys
origem, destino, url = sys.argv[1:]
forcar = {
    'APP_ENV': 'production', 'APP_DEBUG': 'false', 'APP_URL': url, 'APP_DOMAIN': 'localhost',
    'LOG_CHANNEL': 'stderr', 'LOG_LEVEL': 'info', 'SESSION_DRIVER': 'database', 'SESSION_SECURE_COOKIE': 'true',
    'SESSION_ENCRYPT': 'true', 'SESSION_LIFETIME': '480', 'CACHE_STORE': 'database', 'QUEUE_CONNECTION': 'sync',
    'DP_BACKUP_DIR': '/backups', 'PHP_FPM_LISTEN': '127.0.0.1:9000',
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

    docker rm -f $P-app $P-scheduler $P-queue $P-web $P-backup >/dev/null 2>&1 || true
    docker run -d --name $P-app --network host --restart unless-stopped --env-file "$ENV_APP" \
        -v $P-storage:/var/www/html/storage -v "$BACKUPS":/backups:ro -e DB_QUEUE_RETRY_AFTER=3300 logic-dp-app:local >/dev/null
    # Agendador e worker da fila: mesma imagem do app (como no docker-compose.yml).
    docker run -d --name $P-scheduler --network host --restart unless-stopped --env-file "$ENV_APP" \
        -e DB_QUEUE_RETRY_AFTER=3300 -v $P-storage:/var/www/html/storage logic-dp-app:local \
        php artisan schedule:work >/dev/null
    docker run -d --name $P-queue --network host --restart unless-stopped --stop-timeout 300 --env-file "$ENV_APP" \
        -e DB_QUEUE_RETRY_AFTER=3300 -v $P-storage:/var/www/html/storage logic-dp-app:local \
        php artisan queue:work --sleep=5 --tries=1 --timeout=3100 --max-time=3600 --memory=256 >/dev/null
    docker run -d --name $P-web --network host --restart unless-stopped \
        -e CADDY_SITE=localhost -e PHP_SERVER_PORT="$HTTPS_PORT" -e PHP_FASTCGI=127.0.0.1:9000 \
        -v $P-caddy-data:/data -v $P-caddy-config:/config logic-dp-web:local >/dev/null
    docker run -d --name $P-backup --network host --restart unless-stopped \
        -e PGHOST="$DB_HOST" -e PGPORT="$DB_PORT" -e PGUSER="$DB_USERNAME" -e PGPASSWORD="$DB_PASSWORD" \
        -e PGDATABASE="$DB_DATABASE" -e PGSCHEMA="$DB_SCHEMA" \
        -e RETENCAO_DIAS="$(valor BACKUP_RETENCAO_DIAS)" -e RCLONE_DESTINO="$(valor BACKUP_RCLONE_DESTINO)" \
        -e BACKUP_SENHA_ARQUIVO=/run/secrets/backup_senha -v "$SEGREDOS/backup_senha":/run/secrets/backup_senha:ro \
        -v "$BACKUPS":/backups -v $P-storage:/storage-full:ro -v "$SEGREDOS/rclone":/config/rclone \
        --entrypoint /bin/sh logic-dp-backup:local -c "ln -sfn /storage-full/app/private /storage-private && exec crond -f -l 8" >/dev/null

    sleep 2
    docker exec $P-app php artisan dp:criar-schema
    docker exec $P-app php artisan migrate --force
    docker exec $P-app php artisan db:seed --force
    echo "No ar: $URL  (certificado local do Caddy: o navegador avisa na 1ª vez). Banco: $DB_DATABASE, schema $DB_SCHEMA."
}

restaurar() {
    carregar
    ULTIMO=$(ls -1t "$BACKUPS"/logic_dp-2*.dump.enc | head -1)
    # O usuário do banco compartilhado não cria bancos: restaura num Postgres descartável, que some no fim.
    TMP=$P-restauracao; SENHA_TMP=$(head -c 18 /dev/urandom | base64 | tr -d '/+=')
    docker rm -f $TMP >/dev/null 2>&1 || true
    docker run -d --rm --name $TMP -e POSTGRES_PASSWORD="$SENHA_TMP" -p 127.0.0.1:55432:5432 postgres:18-alpine >/dev/null
    trap 'docker rm -f '"$TMP"' >/dev/null 2>&1 || true' EXIT
    until docker exec $TMP pg_isready -U postgres >/dev/null 2>&1; do sleep 1; done
    sleep 1
    docker exec -e PGHOST=127.0.0.1 -e PGPORT=55432 -e PGUSER=postgres -e PGPASSWORD="$SENHA_TMP" -e PGDATABASE=postgres \
        -e PGSCHEMA="$DB_SCHEMA" $P-backup dp-restaurar "/backups/$(basename "$ULTIMO")"
    echo "(Postgres temporário removido.)"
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
    restaurar) restaurar ;;
    descer) docker stop $P-web $P-queue $P-scheduler $P-app $P-backup >/dev/null && echo "Parado." ;;
    apagar)
        read -r -p "Apagar contêineres e volumes da stack local (o banco projetosdev NÃO é tocado)? [s/N] " r
        [ "$r" = "s" ] || exit 1
        docker rm -f $P-app $P-scheduler $P-queue $P-web $P-backup >/dev/null 2>&1 || true
        docker volume rm $P-storage $P-caddy-data $P-caddy-config >/dev/null 2>&1 || true ;;
    *) sed -n '2,13p' "$0"; exit 1 ;;
esac
