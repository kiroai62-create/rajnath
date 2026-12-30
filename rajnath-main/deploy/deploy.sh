#!/usr/bin/env bash
# Update (and first deploy): build → maintenance mode → backup → migrate → seed → admin account → restart →
# site back on → health check. Usage: deploy/deploy.sh [git-tag-or-branch]
# Without an argument the code that is checked out (or unpacked) now is deployed.
# Rollback: printed when the health check fails; see docs/ops/vps-deployment.md §4.
set -Eeuo pipefail
cd "$(dirname "$0")/.."

# Everything runs from this function: bash has read the whole script before `git checkout` can replace it.
main() {
  local REF=${1:-} ENVF=deploy/.env.production
  [ -f "$ENVF" ] || { echo "$ENVF missing — run deploy/install.sh first"; exit 1; }
  ln -sfn .env.production deploy/.env     # docker compose reads ${DOMAIN} etc. from deploy/.env
  grep -q '^APP_KEY=base64:' "$ENVF" || { echo "APP_KEY is empty in $ENVF"; exit 1; }
  if grep -q 'change-me' "$ENVF"; then echo "Replace the change-me passwords in $ENVF"; exit 1; fi
  # Older installs listed English only; offer all nine languages (change them later in Admin › Languages).
  if grep -q '^SITE_LOCALES=en$' "$ENVF"; then
    sed -i 's/^SITE_LOCALES=en$/SITE_LOCALES=en,hi,bn,mr,te,ta,gu,ur,kn/' "$ENVF"
    echo "Website languages switched on: English, Hindi, Bengali, Marathi, Telugu, Tamil, Gujarati, Urdu, Kannada."
  fi
  # Shared secret between the website and the WhatsApp Web service (Admin › WhatsApp automation).
  if ! grep -q '^WA_SIDECAR_SECRET=.\{32,\}' "$ENVF"; then
    sed -i '/^WA_SIDECAR_SECRET=/d' "$ENVF"
    echo "WA_SIDECAR_SECRET=$(rand 48)" >> "$ENVF"
    echo "Created WA_SIDECAR_SECRET for the WhatsApp service."
  fi
  # Redis password (older installs had none). Redis restarts with it below, the PHP containers get it from
  # this file; sessions, cache and queued jobs are kept.
  if ! grep -q '^REDIS_PASSWORD=.\{32,\}' "$ENVF"; then
    sed -i '/^REDIS_PASSWORD=/d' "$ENVF"
    echo "REDIS_PASSWORD=$(rand 40)" >> "$ENVF"
    echo "Created REDIS_PASSWORD; Redis is password protected from this deploy on."
  fi
  chmod 600 "$ENVF" 2>/dev/null || true
  local DC="docker compose -f deploy/docker-compose.yml" PROFILES=""
  if grep -q '^LIVEKIT_API_KEY=.\+' "$ENVF"; then
    PROFILES="--profile calls"
    check_livekit_firewall
  fi
  # Backup folder and encryption key (asks for sudo once if this user cannot create them).
  bash deploy/backup.sh --init

  if [ -n "$REF" ]; then git fetch --tags && git checkout "$REF"; fi
  echo "Deploying $(git rev-parse --short HEAD 2>/dev/null || echo 'the unpacked code')."
  # Keep the images that run now (for a quick rollback, see rollback_help).
  local img
  for img in arj-app arj-whatsapp; do
    if docker image inspect "$img:latest" >/dev/null 2>&1; then docker tag "$img:latest" "$img:prev"; fi
  done
  $DC build app whatsapp      # one image for app, queue workers and scheduler; a small one for WhatsApp

  # Maintenance mode before the backup and the migrations: visitors see "back soon", the queue workers and the
  # scheduler pause (the flag is in the shared storage volume), and the backup matches the old schema exactly.
  BACKUP_TS=""
  if [ -z "${FIRST_RUN:-}" ] && $DC ps --status running app 2>/dev/null | grep -q app; then
    $DC exec -T app php artisan down --retry=30 --refresh=15
    MAINTENANCE=1
  fi
  trap 'failed' ERR
  if [ -z "${FIRST_RUN:-}" ] && $DC ps --status running db 2>/dev/null | grep -q db; then
    BACKUP_TS=$(date -u +%Y%m%dT%H%M%SZ)
    BACKUP_TS=$BACKUP_TS BACKUP_OFFSITE=0 bash deploy/backup.sh   # local only: a failing off-server copy must not stop the deploy
  fi
  $DC up -d db redis
  $DC run --rm public-sync
  $DC run --rm app php artisan migrate --force
  $DC run --rm app php artisan db:seed --force   # idempotent safe seed (roles, places, catalogue, Hindi text)
  # Creates the admin (owner, full access) only when there is none yet; prints the sign-in details once.
  $DC run --rm app php artisan arj:ensure-admin
  # Visitor countries for Admin › Analytics (free DB-IP list; a failed download never stops the deploy).
  $DC run --rm app php artisan arj:geoip-import || true
  # Queue workers finish their current job first (stop_grace_period), so this can take a while after a broadcast.
  $DC $PROFILES up -d --remove-orphans
  if [ -n "${MAINTENANCE:-}" ]; then
    $DC exec -T app php artisan up
    MAINTENANCE=""
  fi
  trap - ERR

  local DOMAIN i
  DOMAIN=$(grep ^DOMAIN= "$ENVF" | cut -d= -f2)
  for i in $(seq 1 30); do
    if curl -fsS "https://$DOMAIN/ready" >/dev/null 2>&1 && curl -fsS -o /dev/null "https://$DOMAIN/" 2>/dev/null; then
      docker image prune -f >/dev/null || true   # old unused image layers (arj-*:prev is kept)
      echo "deploy ok — https://$DOMAIN"
      return 0
    fi
    sleep 5
  done
  echo "The site did not answer on https://$DOMAIN/ready and https://$DOMAIN/ yet."
  echo "Check DNS (A record → this server) and: $DC ps; $DC logs --tail=100 web app"
  rollback_help
  exit 1
}

rand() { head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "${1:-40}"; }

# LiveKit's signalling port 7880 must not be open to the internet (it is reached through Caddy).
check_livekit_firewall() {
  local st
  st=$(ufw status 2>/dev/null || sudo -n ufw status 2>/dev/null || true)
  if echo "$st" | grep -Eq '^7880(/tcp)?[[:space:]].*ALLOW'; then
    echo "The firewall allows port 7880. Close it first: sudo ufw delete allow 7880   (calls use 443, 7881/tcp, 7882/udp)"
    exit 1
  fi
  if ! echo "$st" | grep -q 'Status: active'; then
    echo "Note: ufw is not active here. Make sure the AWS security group does NOT open port 7880."
  fi
}

failed() {
  echo
  echo "DEPLOY FAILED (see the error above)."
  if [ -n "${MAINTENANCE:-}" ]; then
    echo "The site is still in maintenance mode. After fixing the error run deploy/deploy.sh again, or open it as it is:"
    echo "  docker compose -f deploy/docker-compose.yml exec app php artisan up"
  fi
  rollback_help
}

rollback_help() {
  local DC="docker compose -f deploy/docker-compose.yml"
  echo
  echo "Rollback options:"
  echo "  1. Previous code, same database — only safe if this release's migrations only ADDED tables or columns:"
  echo "       deploy/deploy.sh <previous-tag>        (or unpack the previous ZIP and run deploy/deploy.sh)"
  echo "     Quicker, when this release did not change files in deploy/: docker tag arj-app:prev arj-app:latest &&"
  echo "       docker tag arj-whatsapp:prev arj-whatsapp:latest && $DC up -d"
  if [ -n "${BACKUP_TS:-}" ]; then
    echo "  2. Previous code AND the database as it was before this deploy (loses orders, bookings and messages"
    echo "     made since then): do step 1, then  deploy/restore.sh $BACKUP_TS"
  else
    echo "  2. No backup was taken by this deploy (first run, or the database was not running)."
  fi
  echo "  Migrations are not rolled back automatically: old code on a newer schema may fail on renamed or removed columns."
}

main "$@"
