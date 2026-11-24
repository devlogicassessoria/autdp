#!/bin/sh
# Backup do Logic DP: banco (pg_dump -Fc) + storage/app/private (Excel de fechamento), criptografados com
# AES-256 (openssl, PBKDF2). O dump é VALIDADO (decifra + pg_restore --list) antes de valer como OK;
# só então a retenção apaga os antigos. Qualquer falha grava ERRO em ultimo-status (lido por dp:verificar-instalacao).
# Só o schema do sistema (PGSCHEMA, padrão logic_dp): o banco pode ser compartilhado com outros projetos.
# Variáveis: PGHOST PGPORT PGUSER PGPASSWORD PGDATABASE PGSCHEMA, BACKUP_SENHA_ARQUIVO, RETENCAO_DIAS (30),
#            RCLONE_DESTINO (ex. "drive:LogicDP/backups"), rclone.conf em /config/rclone/rclone.conf
set -euo pipefail

DIR=/backups
SENHA="${BACKUP_SENHA_ARQUIVO:-/run/secrets/backup_senha}"
RET="${RETENCAO_DIAS:-30}"
TS="$(date +%Y%m%d-%H%M%S)"
BANCO="$DIR/logic_dp-$TS.dump.enc"
ARQS="$DIR/logic_dp-storage-$TS.tar.gz.enc"
ETAPA="inicio"

log() { echo "[backup $(date '+%d/%m/%Y %H:%M:%S')] $*"; }
status() { printf '%s %s %s\n' "$1" "$TS" "$2" > "$DIR/ultimo-status.tmp" && chmod 644 "$DIR/ultimo-status.tmp" && mv "$DIR/ultimo-status.tmp" "$DIR/ultimo-status"; }
falhou() {
    rc=$?
    if [ "$rc" -ne 0 ]; then
        rm -f "$BANCO.tmp" "$ARQS.tmp"
        log "ERRO na etapa '$ETAPA' (código $rc). Backups anteriores preservados."
        status ERRO "$ETAPA" || true
    fi
}
trap falhou EXIT

mkdir -p "$DIR"
[ -s "$SENHA" ] || { ETAPA="senha-ausente"; log "arquivo da senha de criptografia ausente ($SENHA)"; exit 1; }

cifrar() { openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$SENHA" -out "$1"; }
decifrar() { openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$SENHA" -in "$1"; }

ETAPA="pg_dump"
(umask 077; pg_dump --format=custom --no-owner --no-privileges --schema="${PGSCHEMA:-logic_dp}" | cifrar "$BANCO.tmp")

ETAPA="validacao"
TABELAS=$(decifrar "$BANCO.tmp" | pg_restore --list | grep -c 'TABLE DATA' || true)
if [ "${TABELAS:-0}" -lt 10 ]; then
    log "dump inválido: só $TABELAS tabela(s) com dados"
    exit 1
fi
mv "$BANCO.tmp" "$BANCO"
( cd "$DIR" && sha256sum "$(basename "$BANCO")" > "$(basename "$BANCO").sha256" )

ETAPA="arquivos"
if [ -d /storage-private ]; then
    (umask 077; tar -C /storage-private -czf - . | cifrar "$ARQS.tmp")
    mv "$ARQS.tmp" "$ARQS"
    ( cd "$DIR" && sha256sum "$(basename "$ARQS")" > "$(basename "$ARQS").sha256" )
fi
log "OK banco $(du -h "$BANCO" | cut -f1), $TABELAS tabelas → $BANCO"

ETAPA="retencao"
find "$DIR" -maxdepth 1 -name 'logic_dp-*' -mtime +"$RET" -delete

if [ -n "${RCLONE_DESTINO:-}" ]; then
    ETAPA="copia-externa"
    # Sem --max-age: reenvia o que faltar se o destino ficou fora do ar por dias (copy pula o que já existe).
    rclone --config /config/rclone/rclone.conf copy "$DIR" "$RCLONE_DESTINO" --include 'logic_dp-*'
    log "OK cópia externa → $RCLONE_DESTINO"
    status OK "com-copia-externa"
else
    log "ATENÇÃO: RCLONE_DESTINO não definido — sem cópia externa."
    status OK "sem-copia-externa"
fi
