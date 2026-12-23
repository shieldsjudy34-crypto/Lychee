# Deployment runbook — Lychee PIN fork (single Ubuntu VPS)

Production deployment of this fork (Laravel 13 + Vue front end, per-person PIN
feature) on a small Ubuntu VPS (2 GB RAM) behind host nginx with Let's Encrypt
TLS and MariaDB in Docker.

## What is in this directory

| File | Purpose |
| --- | --- |
| `docker-compose.yml` | Production stack: app built from the repo's own `Dockerfile` (`context: ..`), MariaDB 11, optional queue worker. App bound to `127.0.0.1:${APP_PORT}` only. |
| `.env.example` | Every variable the compose file and `backup.sh` read. Copy to `.env`. |
| `nginx/lychee.conf` | Host nginx reverse proxy: HTTP→HTTPS redirect, TLS, ACME webroot, proxy headers, no API caching, `client_max_body_size 128M`. |
| `backup.sh` | Nightly DB + uploads backup shipped off-box with restic or rclone. Restore steps are in its header. |
| `README.md` | This runbook. |

Architecture:

```
Internet ──(443/80)──> host nginx (TLS, Let's Encrypt)
                          └─(127.0.0.1:8000)──> lychee_api (FrankenPHP/Octane)
                                                   ├─ lychee_db (MariaDB, internal network)
                                                   └─ lychee_worker (queue:work, optional)
```

No facial-recognition / AI-vision container is deployed (`AI_VISION_ENABLED=false`).

## Assumptions

- The app listens on port **8000** inside the container (Dockerfile `EXPOSE 8000`,
  `octane:start --port=8000`, and the repo's own compose healthcheck `/up`).
- The runtime image from the repo Dockerfile is FrankenPHP **PHP 8.5** (the
  Dockerfile pins `dunglas/frankenphp:1.14.2-php8.5-trixie`), not PHP 8.4.
- PHP upload limits are 128M (`upload_max_filesize`/`post_max_size` in the
  Dockerfile); `client_max_body_size 128M` in `nginx/lychee.conf` matches them.
- Uploads live at `/app/public/uploads`, logs at `/app/storage/logs`, pending
  uploads at `/app/storage/tmp` (same paths as the repo's `docker-compose.yaml`).
  They are named Docker volumes here (`lychee_uploads`, `lychee_logs`,
  `lychee_tmp`), not bind mounts.
- The container entrypoint runs migrations automatically on every web start
  (`php artisan migrate --force`, `docker/scripts/entrypoint.sh`). Step 6 below
  verifies them and gives the manual command.
- Protected files use `X-Accel-Redirect` handled inside the app container
  (`docker/Caddyfile`, Feature 127). The host nginx intentionally does **not**
  map `/_lychee_files/`; adding such an alias would expose arbitrary host files.
- `TRUSTED_PROXIES=*` is safe only because the published port is bound to
  `127.0.0.1`; nginx is the only possible client.
- Placeholders used below: `photos.example.com` = your domain,
  `you@example.com` = your email, `/opt/lychee` = clone location.
- Build caveat: the image compiles ImageMagick/imagick from source and uses
  pinned base image digests. On a 2 GB VPS add swap first (step 2) or build on a
  larger machine and push/pull the image from a registry.
- Build-context caveat: the build context is the repo root (`..`), and the root
  `.dockerignore` does not exclude `deploy/`, so `deploy/.env` is copied into the
  image layer. Add `deploy/` to the root `.dockerignore` before going live (it
  does not affect the running stack, only image contents).

## 1. Prerequisites

- Fresh Ubuntu 22.04 or 24.04 VPS, sudo-capable user, SSH access.
- DNS `A` (and `AAAA` if IPv6) record for `photos.example.com` pointing at the VPS.
- Ports 22, 80, 443 reachable from the internet.

## 2. Install packages

```bash
sudo apt-get update
sudo apt-get install -y ca-certificates curl gnupg nginx certbot restic git

# Docker Engine + Compose v2 from Docker's official repository
sudo install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg | sudo gpg --dearmor -o /etc/apt/keyrings/docker.gpg
sudo chmod a+r /etc/apt/keyrings/docker.gpg
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt-get update
sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo usermod -aG docker "$USER"   # log out and back in for this to take effect
```

If you prefer rclone instead of restic for backups: `sudo apt-get install -y rclone`.

On a 2 GB VPS, add 2 GB of swap before building (the build is memory-hungry):

```bash
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

Firewall (optional but recommended):

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'
sudo ufw enable
```

## 3. Clone the fork

```bash
sudo mkdir -p /opt/lychee && sudo chown "$USER":"$USER" /opt/lychee
git clone <YOUR-FORK-URL> /opt/lychee
cd /opt/lychee/deploy
```

## 4. Configure `.env`

```bash
cp .env.example .env
chmod 600 .env

# Generate the two values you cannot invent:
echo "APP_KEY=base64:$(openssl rand -base64 32)"   # copy into APP_KEY=
echo "DB_PASSWORD=$(openssl rand -hex 24)"          # copy into DB_PASSWORD=
echo "DB_ROOT_PASSWORD=$(openssl rand -hex 24)"     # copy into DB_ROOT_PASSWORD=

nano .env
```

At minimum set:

- `APP_KEY` — the `base64:...` line above (placeholder starts with `base64:`; the
  container refuses to start without a valid 32-byte key).
- `APP_URL=https://photos.example.com` — your real domain, no trailing slash.
- `DB_PASSWORD` and `DB_ROOT_PASSWORD` — two different random values
  (alphanumeric/hex avoids quoting issues).
- `PUID`/`PGID` — your user's `id -u` / `id -g` if you want host-side volume
  ownership to match, or leave `1000`.
- Backup settings: `BACKUP_TOOL` plus `RESTIC_REPOSITORY`/`RESTIC_PASSWORD` or
  `RCLONE_REMOTE`/`RCLONE_CONFIG` (step 9).

## 5. Build and start

```bash
cd /opt/lychee/deploy
docker compose build          # 10-20+ min: builds front end + ImageMagick/imagick from source
docker compose up -d
docker compose ps             # wait until lychee_db and lychee_api are "healthy"
docker compose logs -f lychee_api
```

The web entrypoint waits for the database, sets permissions, runs
`php artisan migrate --force` automatically, caches config/routes/views and
starts FrankenPHP on port 8000. No separate migration step is required.

Verify the stack locally before touching nginx:

```bash
curl -fsS http://127.0.0.1:8000/up
docker compose exec -u www-data lychee_api php artisan migrate:status
```

If you ever need to run migrations manually (for example after a database
restore):

```bash
docker compose exec -u www-data lychee_api php artisan migrate --force
```

Create the first admin user (the first user created becomes an administrator):

```bash
read -rsp 'Admin password: ' LYCHEE_PW; echo
docker compose exec -u www-data -e LYCHEE_CREATE_USER_PASSWORD="$LYCHEE_PW" \
  lychee_api php artisan lychee:create_user admin
unset LYCHEE_PW
```

## 6. Nginx + Let's Encrypt certificate

The HTTPS server block needs the certificate file to exist before nginx will
load, so issue the first certificate first, then install the config and switch
renewals to the webroot that `nginx/lychee.conf` serves.

```bash
cd /opt/lychee/deploy

# 1. First certificate (nginx stopped so certbot can bind port 80).
#    Replace the domain and email.
sudo rm -f /etc/nginx/sites-enabled/default
sudo systemctl stop nginx
sudo certbot certonly --standalone --non-interactive --agree-tos \
  -m you@example.com -d photos.example.com

# 2. Install the reverse proxy config with your domain substituted.
sudo mkdir -p /var/www/lychee-acme
sudo cp nginx/lychee.conf /etc/nginx/sites-available/lychee.conf
sudo sed -i 's/photos\.example\.com/photos.example.com/g' /etc/nginx/sites-available/lychee.conf
sudo ln -sf /etc/nginx/sites-available/lychee.conf /etc/nginx/sites-enabled/lychee.conf
sudo nginx -t
sudo systemctl start nginx

# 3. Switch this lineage's renewals to the webroot served on port 80, then test.
sudo certbot certonly --webroot -w /var/www/lychee-acme \
  -d photos.example.com --force-renewal --non-interactive
sudo certbot renew --dry-run
```

(The `sed` above is a no-op when your domain is literally `photos.example.com`;
replace the pattern and replacement with your real domain and run it the same
way.) Ubuntu's `certbot` package enables `certbot.timer`; confirm with
`systemctl list-timers certbot.timer`, and if absent run
`sudo systemctl enable --now certbot.timer`.

## 7. How to verify it works

Run from `/opt/lychee/deploy` (replace the domain):

```bash
# Containers: api + db healthy, worker running, db port not published
docker compose ps

# Health endpoint directly on the app and through nginx + TLS (both expect HTTP 200)
curl -fsS http://127.0.0.1:8000/up
curl -fsS https://photos.example.com/up

# HTTP redirects to HTTPS (expect "HTTP/1.1 301 Moved Permanently" + Location: https://...)
curl -sI http://photos.example.com/ | head -n 2

# The gallery front page is served over HTTPS (expect HTTP/2 200)
curl -sI https://photos.example.com/ | head -n 1

# API responses are never cached (expect "cache-control: no-store, no-cache, must-revalidate")
curl -s -D - -o /dev/null https://photos.example.com/api/v2/ | grep -i '^cache-control:'

# App logs show no errors
docker compose logs --tail=50 lychee_api
```

Then open `https://photos.example.com` in a browser and sign in with the admin
user from step 5.

## 8. Updating the fork

```bash
cd /opt/lychee
git pull
cd deploy
docker compose build
docker compose up -d      # migrations run automatically on start
docker compose ps
```

## 9. Backups

`backup.sh` dumps the MariaDB database (`mysqldump` inside the db container via
`docker compose exec`), archives `/app/public/uploads` from the app container,
checks both artifacts, and ships them off-box. It is non-interactive, takes a
lock with `flock`, exits non-zero on any failure, and prints no secrets.

1. Install the tool you chose in step 2 (`restic` or `rclone`) and configure it:
   - **restic**: set `BACKUP_TOOL=restic`, `RESTIC_REPOSITORY` (for example
     `s3:https://s3.eu-west-1.amazonaws.com/<bucket>/lychee` or
     `sftp:backup@host:/srv/lychee`) and `RESTIC_PASSWORD` in `.env`. Any backend
     credentials (e.g. `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`) can also go
     in `.env`; the script exports them before running restic. Keep a copy of
     `RESTIC_PASSWORD` off-box — without it the repository is unreadable.
   - **rclone**: set `BACKUP_TOOL=rclone`, `RCLONE_REMOTE=remote:bucket/prefix`
     and either `RCLONE_CONFIG=/etc/lychee/rclone.conf` (owned by root, mode 600)
     or leave it empty to use `~/.config/rclone/rclone.conf` for the cron user.
2. Make the script executable and run it once by hand:

```bash
chmod +x /opt/lychee/deploy/backup.sh
sudo /opt/lychee/deploy/backup.sh
```

3. Schedule it nightly with a cron file:

```bash
sudo tee /etc/cron.d/lychee-backup > /dev/null <<'EOF'
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
17 2 * * * root /opt/lychee/deploy/backup.sh >> /var/log/lychee-backup.log 2>&1
EOF
sudo chmod 644 /etc/cron.d/lychee-backup
```

Check `/var/log/lychee-backup.log` after the first night. restic keeps
`RESTIC_KEEP_DAILY`/`RESTIC_KEEP_WEEKLY` snapshots; rclone deletes copies older
than `RCLONE_RETENTION_DAYS`.

### Restore

The exact commands are in the header of `backup.sh`; in short:

1. `restic restore latest --target /tmp/lychee-restore` (or
   `rclone copy "$RCLONE_REMOTE/<stamp>" /tmp/lychee-restore`) to get
   `lychee-db.sql.gz` and `lychee-uploads.tar.gz`.
2. `docker compose stop lychee_worker lychee_api`.
3. `gunzip -c .../lychee-db.sql.gz | docker compose exec -T lychee_db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot'`.
4. `docker compose up -d lychee_api`, then
   `docker compose exec -T lychee_api tar -xzf - -C /app/public/uploads < .../lychee-uploads.tar.gz`
   and `docker compose exec -T lychee_api chown -R www-data:www-data /app/public/uploads`.
5. `docker compose up -d lychee_worker` and re-run the checks from step 7.

Test a restore into a scratch database/volume before relying on the backup.

## What to change before going live

- [ ] `APP_KEY` is a fresh `base64:$(openssl rand -base64 32)` value (not empty, not shared).
- [ ] `DB_PASSWORD` and `DB_ROOT_PASSWORD` are long random values and different from each other.
- [ ] `APP_URL` is your real `https://…` domain with no trailing slash.
- [ ] `APP_ENV=production` and `APP_DEBUG=false`.
- [ ] `APP_FORCE_HTTPS=true`, `SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES=*` (only while the app port stays on `127.0.0.1`).
- [ ] `AI_VISION_ENABLED=false` and no recognition sidecar is running (`docker compose ps`).
- [ ] `nginx/lychee.conf` has your domain in both `server_name` lines and both `ssl_certificate*` paths.
- [ ] `.env` is mode 600 and never committed; `RESTIC_PASSWORD` is stored off-box.
- [ ] Firewall allows only 22/80/443; `ss -lntp` shows 8000 on `127.0.0.1`, not `0.0.0.0`.
- [ ] `backup.sh` ran successfully once and a restore was tested.
- [ ] `deploy/` is added to the repo root `.dockerignore` so `.env` is not baked into the image.
- [ ] Consider uploading a test photo to confirm `client_max_body_size 128M` and the worker process jobs (album covers/statistics update).
