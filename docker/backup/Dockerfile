# Logic DP — backup diário do Postgres (criptografado) + cópia externa opcional (rclone).
# Cliente 18: o pg_dump copia servidores da mesma versão ou anteriores (servidor 16 do compose, 18 do projetosdev).
FROM postgres:18-alpine
RUN apk add --no-cache openssl rclone tzdata
ENV TZ=America/Sao_Paulo
COPY docker/backup/backup.sh /usr/local/bin/dp-backup
COPY docker/backup/restaurar.sh /usr/local/bin/dp-restaurar
COPY docker/backup/restaurar-arquivos.sh /usr/local/bin/dp-restaurar-arquivos
COPY docker/backup/crontab /etc/crontabs/root
RUN chmod +x /usr/local/bin/dp-backup /usr/local/bin/dp-restaurar /usr/local/bin/dp-restaurar-arquivos
# crond em primeiro plano; o horário está em docker/backup/crontab (02:30, America/Sao_Paulo).
CMD ["crond", "-f", "-l", "8"]
