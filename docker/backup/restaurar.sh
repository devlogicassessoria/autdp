#!/bin/sh
# Restaura um backup do Logic DP num banco SEPARADO (padrão: logic_dp_restauracao) e mostra contagens.
# Use para o teste mensal. Restaurar sobre o banco em uso é recusado (ver docs/implantacao.md, desastre).
#   dp-restaurar /backups/logic_dp-AAAAMMDD-HHMMSS.dump.enc [banco_destino]
#   dp-restaurar-arquivos /backups/logic_dp-storage-AAAAMMDD-HHMMSS.tar.gz.enc /destino   (Excel de fechamento)
# Destino já existente e diferente do padrão: exige CONFIRMAR_APAGAR=<nome do banco>.
set -euo pipefail
ARQ="${1:?informe o arquivo .dump.enc}"
DESTINO="${2:-logic_dp_restauracao}"
SENHA="${BACKUP_SENHA_ARQUIVO:-/run/secrets/backup_senha}"

if [ "$DESTINO" = "${PGDATABASE:-logic_dp}" ]; then
    echo "Recusado: destino igual ao banco em uso ($DESTINO). Restaure em outro banco e troque com cuidado." >&2
    exit 1
fi
if [ ! -f "$ARQ.sha256" ]; then
    echo "Recusado: falta $ARQ.sha256 (integridade não verificável)." >&2
    exit 1
fi
( cd "$(dirname "$ARQ")" && sha256sum -c "$(basename "$ARQ").sha256" )

EXISTE=$(psql -d postgres -Atc "SELECT 1 FROM pg_database WHERE datname = '$(printf %s "$DESTINO" | sed "s/'/''/g")'")
if [ "$EXISTE" = "1" ] && [ "$DESTINO" != "logic_dp_restauracao" ] && [ "${CONFIRMAR_APAGAR:-}" != "$DESTINO" ]; then
    echo "Recusado: o banco $DESTINO já existe e seria APAGADO. Para confirmar: CONFIRMAR_APAGAR=$DESTINO dp-restaurar ..." >&2
    exit 1
fi

psql -v ON_ERROR_STOP=1 -d postgres -qc "DROP DATABASE IF EXISTS \"$DESTINO\"" -c "CREATE DATABASE \"$DESTINO\""
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$SENHA" -in "$ARQ" \
    | pg_restore --no-owner --no-privileges --exit-on-error -d "$DESTINO"

SC="${PGSCHEMA:-logic_dp}"
psql -d "$DESTINO" -At -c "SET search_path = \"$SC\";
    SELECT 'empresas=' || count(*) FROM empresas
    UNION ALL SELECT 'competencias=' || count(*) FROM competencias
    UNION ALL SELECT 'registros=' || count(*) FROM registros
    UNION ALL SELECT 'solicitacoes=' || count(*) FROM solicitacoes
    UNION ALL SELECT 'historico=' || count(*) FROM historico
    UNION ALL SELECT 'avisos_onvio=' || count(*) FROM onvio_solicitacoes"
echo "Restaurado em $DESTINO. Se for teste, apague: DROP DATABASE \"$DESTINO\";"
echo "Banco restaurado sem GRANTs: reaplique o bloco 'acesso do n8n' de database/schema.sql se for usá-lo."
