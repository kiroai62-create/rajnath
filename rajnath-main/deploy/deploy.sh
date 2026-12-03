#!/usr/bin/env bash
# Update (and first deploy): backup → build → migrate → seed → admin account → restart → health check.
# Rollback: deploy/deploy.sh <previous-git-tag>
set -euo pipefail
cd "$(dirname "$0")/.."
REF=${1:-}
[ -f deploy/.env.production ] || { echo "deploy/.env.production missing — run deploy/install.sh first"; exit 1; }
ln -sfn .env.production deploy/.env     # docker compose reads ${DOMAIN} etc. from deploy/.env
grep -q '^APP_KEY=base64:' deploy/.env.production || { echo "APP_KEY is empty in deploy/.env.production"; exit 1; }
if grep -q 'change-me' deploy/.env.production; then echo "Replace the change-me passwords in deploy/.env.production"; exit 1; fi
# Older installs listed English only; offer all nine languages (change them later in Admin › Languages).
if grep -q '^SITE_LOCALES=en$' deploy/.env.production; then
  sed -i 's/^SITE_LOCALES=en$/SITE_LOCALES=en,hi,bn,mr,te,ta,gu,ur,kn/' deploy/.env.production
  echo "Website languages switched on: English, Hindi, Bengali, Marathi, Telugu, Tamil, Gujarati, Urdu, Kannada."
fi
# Shared secret between the website and the WhatsApp Web service (Admin › WhatsApp automation).
if ! grep -q '^WA_SIDECAR_SECRET=.\{32,\}' deploy/.env.production; then
  sed -i '/^WA_SIDECAR_SECRET=/d' deploy/.env.production
  echo "WA_SIDECAR_SECRET=$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 48)" >> deploy/.env.production
  echo "Created WA_SIDECAR_SECRET for the WhatsApp service."
fi
DC="docker compose -f deploy/docker-compose.yml"
PROFILES=""
grep -q '^LIVEKIT_API_KEY=.\+' deploy/.env.production && PROFILES="--profile calls"
# Backup only when a database is already running (not on the very first deploy).
if [ -z "${FIRST_RUN:-}" ] && $DC ps --status running db 2>/dev/null | grep -q db; then deploy/backup.sh; fi
if [ -n "$REF" ]; then git fetch --tags && git checkout "$REF"; fi
$DC build app whatsapp      # one image for app, queue and scheduler; a small one for WhatsApp
$DC up -d db redis
$DC run --rm public-sync
$DC run --rm app php artisan migrate --force
$DC run --rm app php artisan db:seed --force   # idempotent safe seed (roles, places, catalogue, Hindi text)
# Creates the admin (owner, full access) only when there is none yet; prints the sign-in details once.
$DC run --rm app php artisan arj:ensure-admin
# Visitor countries for Admin › Analytics (free DB-IP list; a failed download never stops the deploy).
$DC run --rm app php artisan arj:geoip-import || true
$DC $PROFILES up -d --remove-orphans
DOMAIN=$(grep ^DOMAIN= deploy/.env.production | cut -d= -f2)
for i in $(seq 1 30); do
  if curl -fsS "https://$DOMAIN/ready" >/dev/null 2>&1; then echo "deploy ok — https://$DOMAIN"; exit 0; fi
  sleep 5
done
echo "The site did not answer on https://$DOMAIN/ready yet. Check DNS (A record → this server) and: $DC logs web app"
exit 1
