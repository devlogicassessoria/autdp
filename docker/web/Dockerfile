# Logic DP — servidor web (Caddy). No servidor só HTTP atrás do Cloudflare Tunnel; na validação local, HTTPS com certificado local.
FROM caddy:2.8-alpine
COPY docker/web/Caddyfile /etc/caddy/Caddyfile
COPY public /var/www/html/public
