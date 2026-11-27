# Implantação (fase 5)

Sistema separado do painel fiscal: servidor, banco e domínio próprios. Endereço: **https://autdp.logicassessoria.online**.

Stack de produção (`docker-compose.yml`), seis contêineres:

| Contêiner | O que faz |
|---|---|
| Banco | **Postgres externo** do `.env` (`DB_HOST`/`DB_PORT`, banco `DB_DATABASE`, ex. `logic_departaments`, compartilhado com outros departamentos): o sistema só usa o schema `DB_SCHEMA` (`logic_dp`). O contêiner `db` (PostgreSQL 16, volume `pgdata`) só sobe com o perfil `banco-container`. |
| `app` | PHP 8.4-FPM com a aplicação (imagem `docker/app/Dockerfile`, sem dependências de desenvolvimento, sem testes, sem `database/seeds/private/`). |
| `scheduler` | Mesma imagem do `app`, rodando `php artisan schedule:work`: tarefas de `routes/console.php` (conferência com o Acessórias nos dias úteis às 07:00, 12:00 e 17:00 — `ACESSORIAS_HORARIOS`). |
| `queue` | Mesma imagem do `app`, rodando `php artisan queue:work` (fila no banco): executa o "Atualizar agora" da conferência com o Acessórias. `DB_QUEUE_RETRY_AFTER=3300` (maior que o tempo máximo do job, 3000 s). No deploy espera até 5 min o job em curso terminar. |
| `web` | Caddy: só HTTP em `127.0.0.1:${HTTP_PORT}` (o HTTPS é do Cloudflare Tunnel), cabeçalhos de segurança, IP real pelo `CF-Connecting-IP`, bloqueia `/.env`, `/storage`, `/vendor`. Na validação local, HTTPS com certificado local. |
| `backup` | `pg_dump` diário às 02:30, criptografado (AES-256), retenção de 30 dias e cópia externa via rclone. |

> PHP **8.4** ou mais novo: a biblioteca do Excel (`openspout/openspout`) do `composer.lock` exige. (O CLAUDE.md cita 8.3; vale a imagem.)

## 1. Validação local (antes do servidor)

Na máquina de quem vai validar, só com `docker` (sem o plugin `docker compose`):

```bash
scripts/validar-local.sh subir                      # prepara o .env local sozinho, build, sobe tudo, migrations e cargas
scripts/validar-local.sh carteira database/seeds/private/clientes.csv
scripts/validar-local.sh artisan dp:usuario criar --nome="Seu Nome" --email=voce@logicassessoria.com.br --papel=gerente
# (o 1º gerente dispensa --por; nas demais ações: --por=<seu e-mail>, que vai como autor no histórico)
```

Há um único `.env` (copiado do `.env.example`) e um único banco: o `projetosdev` do Postgres da máquina, schema `logic_dp` — o mesmo do desenvolvimento (não há Postgres em contêiner na validação). O `subir` cria o schema se faltar, aplica migrations e cargas, e roda a aplicação com as configurações de produção por cima (debug desligado, https, sessão segura, `localhost`), sem alterar o `.env`. Os contêineres usam a rede do host para alcançar o Postgres local; o PHP-FPM escuta só em `127.0.0.1:9000`.

Abra https://localhost (o navegador avisa do certificado local na 1ª vez), entre com a senha provisória mostrada, troque a senha e percorra o roteiro:

1. Competências → abrir 11/2026 (prévia: 175 empresas; 1050 registros).
2. Rotinas: marcar etapas, mudar status, concluir com e sem a etapa de entrega (gerente × colaborador).
3. Painel, Cronograma, Excel (botão "Exportar Excel").
4. Solicitações: criar férias/rescisão, documentação incompleta → completa, concluir.
5. Equipe: `scripts/validar-local.sh artisan dp:usuario listar`; ativar os analistas importados com e-mail real (`dp:usuario alterar <id> --email=... --ativar --por=<seu e-mail>`) e gerar senha provisória (`dp:usuario senha <id> --por=<seu e-mail>`).
6. Backup: `scripts/validar-local.sh backup` e `scripts/validar-local.sh restaurar` (restaura num Postgres temporário em contêiner — o usuário do `projetosdev` não cria bancos — mostra as contagens e descarta).
7. `scripts/validar-local.sh artisan dp:verificar-instalacao --producao` → "Instalação OK".

Parar: `scripts/validar-local.sh descer`. `scripts/validar-local.sh apagar` remove contêineres e volumes da stack; **não** toca no banco `projetosdev`.

Os arquivos de `backups-local/` ficam com dono `root` (gerados pelo contêiner): para apagar, `sudo rm -r backups-local`.

## 2. Servidor

Pré-requisitos: VPS Linux (2 vCPU, 2 GB RAM, 20 GB disco bastam para anos de uso), Docker com o plugin compose, `cloudflared` (Cloudflare Tunnel) já em uso no servidor. Nenhuma porta nova é aberta no firewall: o sistema só escuta em `127.0.0.1`.

1. **Cloudflare Tunnel** (o servidor já tem Traefik, n8n e outros serviços nas portas 80/443; este sistema não disputa essas portas):
   - No `.env`, `HTTP_PORT` = uma porta livre do servidor (padrão `8095`). O Caddy é publicado só em `127.0.0.1:<porta>`.
   - No tunnel, crie a rota (public hostname) `autdp.logicassessoria.online` → `http://localhost:8095` (a mesma porta do `HTTP_PORT`). Se o tunnel for configurado por arquivo, a regra de ingress em `/etc/cloudflared/config.yml` é `hostname: autdp.logicassessoria.online` / `service: http://localhost:8095`.
   - O HTTPS (certificado) é do Cloudflare; o Caddy responde em HTTP e informa ao Laravel que o acesso é HTTPS (links `https://` e cookie de sessão seguro). O IP real do visitante vem do cabeçalho `CF-Connecting-IP`, aceito só de conexões internas — por isso a porta não pode ser publicada em `0.0.0.0`.
   - No 1º deploy, confira no log do Caddy (`docker compose logs web`) que `client_ip` das chamadas a `/api/integracao/onvio/eventos` é um IP real (não `172.x`), senão o limite de tentativas por IP vale para todos juntos (o n8n não é travado, pois o limite dele é pelo token).
2. **Código:** `git clone` em `/srv/logic-dp` (usuário sem privilégios, membro do grupo `docker`).
3. **Segredos** (nunca no git):
   - `.env` a partir do `.env.example`, trocando cada valor pelo indicado em "servidor:" (APP_ENV=production, APP_DEBUG=false, APP_KEY nova, DB_PASSWORD longa, `APP_URL`/`APP_DOMAIN` com autdp.logicassessoria.online, sessão segura, `BACKUP_DIR=/srv/logic-dp/backups`).
   - **Banco externo** no `.env`: `DB_HOST` (ex. IP do servidor de banco), `DB_PORT`, `DB_DATABASE` (ex. `logic_departaments`), `DB_USERNAME`/`DB_PASSWORD`, `DB_SCHEMA=logic_dp`. O usuário precisa de `CREATE` no banco (o deploy roda `dp:criar-schema`, que cria o schema se faltar) e de tudo dentro do schema; não precisa de nada nos schemas dos outros departamentos. No servidor do banco, o `pg_hba.conf` precisa aceitar a rede do Docker (os contêineres saem pela sub-rede 172.x do compose) e o firewall, a porta 5432 vinda deste servidor. O deploy testa a conexão antes das migrations e para com uma mensagem clara se falhar. O backup (`dp-backup`) copia só o schema `logic_dp` desse banco; o cliente do backup é o PostgreSQL 18 (copia servidores até a versão 18).
   - `COMPOSE_PROFILES=producao` no `.env` do servidor: todos os serviços do `docker-compose.yml` estão no perfil `producao`, então sem essa linha um `docker compose up` não sobe nada (proteção para a máquina de desenvolvimento, onde o sistema roda com `php artisan serve` e o Postgres local). O `scripts/deploy.sh` já define o perfil sozinho.
   - `ACESSORIAS_TOKEN` no `.env`: token da API do Acessórias (o sistema só consulta; nunca grava lá — `docs/regras-negocio.md` §6c). Sem ele a conferência diária fica registrada como "falhou" na tela `/acessorias`. Horários opcionais: `ACESSORIAS_HORARIOS` (padrão `07:00,12:00,17:00`).
   - `ONVIO_API_TOKEN_SHA256` no `.env`: SHA-256 (hex) do token que o n8n usa no endpoint dos avisos do Onvio. Gere com `docker compose exec app php artisan dp:token-onvio`: o comando mostra o token **uma vez** (vai só para a credencial "Header Auth" do n8n) e a linha `ONVIO_API_TOKEN_SHA256=...` para o `.env`; não grava nada em arquivo. Vazio = endpoint desligado (responde 503). Opcionais: `ONVIO_API_LIMITE_POR_MINUTO` (pedidos autenticados por minuto, contados pelo token; padrão 120) e `ONVIO_API_LIMITE_FALHAS_POR_MINUTO` (tentativas 401/503 por minuto e por IP antes do 429; padrão 20).
   - `secrets/backup_senha`: `umask 077; head -c 48 /dev/urandom | base64 > secrets/backup_senha`. **Guarde uma cópia fora do servidor** (cofre de senhas da coordenação): sem ela nenhum backup abre.
   - `secrets/rclone/rclone.conf`: `rclone config` na sua máquina para o destino externo (Google Drive da Logic, S3 etc.) e copie o arquivo; no `.env`, `BACKUP_RCLONE_DESTINO=<remoto>:LogicDP/backups`.
4. **Subir:** `scripts/deploy.sh`: build → backup obrigatório (se já existe banco; falhou, para) → `dp:criar-schema` → migrations com a imagem nova num contêiner avulso → troca dos contêineres → `optimize` → backup → `dp:verificar-instalacao --producao`.
5. **Cargas iniciais:** `docker compose exec app php artisan db:seed --force` e a carteira (`docker cp` do CSV para `/tmp` no contêiner `app`, `dp:importar-carteira`, apagar o CSV).
6. **Equipe:** `exec app php artisan dp:usuario criar ... --papel=gerente` (o 1º dispensa `--por`) e os demais com `--por=<e-mail do gerente>` (autor no histórico). Senhas provisórias são entregues pessoalmente; troca obrigatória no 1º acesso.
7. **Verificar:** `exec app php artisan dp:verificar-instalacao --producao` → "Instalação OK".

Atualizações: `scripts/deploy.sh` (faz backup antes das migrations).

## 3. Acesso do n8n (avisos do Onvio)

O n8n roda em outro servidor (n8n.logicassessoria.online) e envia cada aviso por HTTPS para `POST https://autdp.logicassessoria.online/api/integracao/onvio/eventos` (header `Authorization: Bearer <token>`), que executa a função `logic_dp.registrar_evento_onvio` com o usuário da aplicação. **Não é preciso publicar a porta 5432** nem abrir firewall: o banco continua sem porta pública e o tráfego passa pelo Caddy (443).

- Token: `ONVIO_API_TOKEN_SHA256` no `.env` (seção 2, item 3), gerado com `dp:token-onvio`. Para trocar o token, gere outro, atualize o `.env` (`scripts/deploy.sh` ou `up -d app` + `optimize`) e a credencial do n8n.
- Conferir: `curl -i -X POST https://autdp.logicassessoria.online/api/integracao/onvio/eventos -H 'Authorization: Bearer <token>' -H 'Content-Type: application/json' -d '{}'` → 422 (autenticado, corpo inválido); sem o header → 401; sem o hash no `.env` → 503.
- Alternativa só se o n8n estiver no mesmo servidor: ligar o contêiner do n8n à rede `logic-dp_default` e usar o nó Postgres com o papel `n8n_writer` (host `db`, porta 5432, `exec db psql -U logic_dp -d logic_dp -c "ALTER ROLE n8n_writer LOGIN PASSWORD '...'"`; o papel só executa a função). Nunca publicar a 5432.

Depois siga "Troca para o endpoint" em `docs/integracao-onvio-n8n.md`.

## 4. Backup e restauração

- Diário às 02:30 (horário de Brasília): `logic_dp-AAAAMMDD-HHMMSS.dump.enc` (só o schema do sistema, `PGSCHEMA` — nunca o banco inteiro, que pode ser compartilhado) e `logic_dp-storage-...tar.gz.enc` (Excel de fechamento em `storage/app/private`), com `.sha256`.
- O dump só vale como OK depois de **validado** (decifrado e listado pelo `pg_restore`); qualquer falha grava `ERRO <data> <etapa>` em `ultimo-status` e **não** apaga backups antigos. A retenção (`BACKUP_RETENCAO_DIAS`, 30) só roda depois de um backup válido.
- Cópia externa via rclone de tudo que ainda não estiver no destino (sem limite de idade: recupera dias em que o destino ficou fora). `secrets/rclone/` é montado gravável para o rclone renovar o token OAuth.
- `dp:verificar-instalacao --producao` acusa ERRO se o último backup falhou, se não houver backup nas últimas 36 h ou se o arquivo for suspeito (< 10 KB); ATENÇÃO se não houver cópia externa.
- Não há alerta ativo ainda: acompanhar `docker compose logs backup` ou o verificador. (Sugestão: rodar o verificador por cron e avisar a coordenação por e-mail/n8n em caso de ERRO.)
- **Teste mensal de restauração** (obrigatório): `exec backup dp-restaurar /backups/<arquivo>.dump.enc` → confere o `.sha256` (obrigatório), restaura em `logic_dp_restauracao`, mostra contagens; depois `DROP DATABASE logic_dp_restauracao`. Restaurar sobre o banco em uso é recusado; sobre outro banco existente exige `CONFIRMAR_APAGAR=<nome>`.
- Arquivos (Excel de fechamento): `exec backup dp-restaurar-arquivos /backups/<arquivo>.tar.gz.enc /tmp/restauracao` e copiar para o volume `storage` (em `app/private`) com o contêiner `app` parado.
- **Restaurar de verdade** (desastre): parar `app` e `web`; restaurar num banco novo (`dp-restaurar <arquivo> logic_dp_novo`), conferir, renomear os bancos (`ALTER DATABASE ... RENAME`), reaplicar os GRANTs do papel `n8n_writer` (bloco "acesso do n8n" de `database/schema.sql`), `exec app php artisan migrate --force`, subir `app` e `web`. Decisão da coordenação, registrada no histórico da competência.
- Arquivos do backup contêm CPF/CNPJ e dados de funcionários: destino externo com acesso restrito à coordenação (LGPD).

## 5. Rotina de operação

| Quando | O quê |
|---|---|
| Diário | Backup automático; conferir `ultimo-status` (ou `dp:verificar-instalacao --producao`). |
| Mensal | Teste de restauração; revisar `dp:usuario listar` (desativar quem saiu). |
| Dezembro | Cadastrar os feriados do ano seguinte e rodar `dp:recalcular-prazos` (o verificador avisa quando faltam feriados para os próximos 12 meses). |
| A cada atualização | `scripts/deploy.sh`. |

## 6. Segurança aplicada

- HTTPS obrigatório (HSTS), cookie de sessão `Secure`/`HttpOnly`/`SameSite=Lax`, sessão criptografada, `APP_DEBUG=false`, erros sem detalhes, `X-Frame-Options DENY`, `nosniff`, Content-Security-Policy (só o próprio domínio; `unsafe-inline`/`unsafe-eval` exigidos pelo Livewire/Alpine), sem cabeçalho `Server`/`X-Powered-By`.
- O Caddy fala com o PHP por FastCGI: sem proxy HTTP, a aplicação **não** confia em `X-Forwarded-*` (`TRUSTED_PROXIES` vazio). Só preencha se houver balanceador na frente do Caddy.
- Login com limite de tentativas; senha provisória com troca obrigatória; política de senha (12+ caracteres, letras e números); troca de senha encerra as outras sessões; desativar usuário encerra as sessões dele.
- Banco sem porta pública; `n8n_writer` só executa a função de avisos (e só é usado se o n8n estiver no mesmo servidor). O verificador (`dp:verificar-instalacao`) mostra a "Integração Onvio (n8n)": OK com o token do endpoint configurado; ATENÇÃO se nem o token nem o papel estiverem prontos.
- Endpoint do n8n (`/api/integracao/onvio/eventos`): token Bearer conferido pelo SHA-256 guardado no `.env` (`hash_equals`), 503 se não configurado, limites separados — 20 tentativas não autorizadas/min por IP (429 depois disso) e 120 pedidos autenticados/min pelo token, de modo que quem erra o token não trava o n8n —, corpo até 32 KB (barrado no Caddy com `request_body` antes do PHP; no PHP, `Content-Length` conferido antes de ler o corpo), sem CORS (`config/cors.php` com `paths` vazio; chamada servidor a servidor), sem sessão/cookie/CSRF, respostas e logs sem dados do aviso (só status, resultado, `onvio_id` e `evento`).
- Imagem montada por **lista de permitidos** (`.dockerignore`): só `app`, `bootstrap`, `config`, `database` (sem `seeds/private`), `lang`, `public`, `resources`, `routes`, `artisan` e `composer.*` — nunca `secrets/`, backups, `.env*`, testes ou docs. O build confere as extensões/versão do PHP contra o `composer.lock`.
- Criptografia do backup: AES-256-CBC com PBKDF2 (sem autenticação embutida; a integridade é conferida pelo `.sha256` e pela validação com `pg_restore`). Se quiser cifra autenticada, trocar por `age` ou `gpg --symmetric`.
