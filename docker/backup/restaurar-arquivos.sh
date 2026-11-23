#!/bin/sh
# Restaura os arquivos (storage/app/private: Excel de fechamento) de um backup para uma pasta de destino.
#   dp-restaurar-arquivos /backups/logic_dp-storage-AAAAMMDD-HHMMSS.tar.gz.enc /tmp/restauracao
set -euo pipefail
ARQ="${1:?informe o arquivo .tar.gz.enc}"
DEST="${2:?informe a pasta de destino}"
SENHA="${BACKUP_SENHA_ARQUIVO:-/run/secrets/backup_senha}"
[ -f "$ARQ.sha256" ] || { echo "Recusado: falta $ARQ.sha256." >&2; exit 1; }
( cd "$(dirname "$ARQ")" && sha256sum -c "$(basename "$ARQ").sha256" )
mkdir -p "$DEST"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$SENHA" -in "$ARQ" | tar -C "$DEST" -xzf -
echo "Arquivos restaurados em $DEST. Copie para o volume storage (app/private) com o contêiner app parado."
