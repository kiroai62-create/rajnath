#!/usr/bin/env bash
# Restore a backup made by backup.sh. Usage: deploy/restore.sh 20261028T021500Z
# It asks for confirmation, first backs up the current state (so this restore can be undone), puts the
# site in maintenance mode, restores the database, private storage and uploads, and runs migrations.
# Non-interactive use: ARJ_RESTORE_CONFIRM=RESTORE deploy/restore.sh <timestamp>
set -euo pipefail
cd "$(dirname "$0")"
ln -sfn .env.production .env
TS=${1:?usage: deploy/restore.sh <timestamp>   (see the backup folder for the list)}
DEST=${BACKUP_DIR:-/opt/arj-backups}
KEY=${BACKUP_KEY_FILE:-/etc/arj/backup.key}
(cd "$DEST" && sha256sum -c "$TS.sha256")

# Encrypted backups (*.enc) are decrypted with the backup key; older plain backups are read as they are.
DB="$DEST/db-$TS.sql.gz"; FILES="$DEST/files-$TS.tar.gz"; OLD_STORAGE="$DEST/storage-$TS.tar.gz"
ENC=""
if [ -f "$DB.enc" ]; then
  ENC=1; DB="$DB.enc"; FILES="$FILES.enc"
  [ -r "$KEY" ] || { echo "The backup key $KEY is needed to decrypt this backup." >&2; exit 1; }
fi
[ -f "$DB" ] || { echo "No database dump for $TS in $DEST" >&2; exit 1; }
open_file() { if [ -n "$ENC" ]; then openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$KEY" -in "$1"; else cat "$1"; fi; }
# check that the key decrypts before anything is changed
open_file "$DB" | gunzip -t

ANSWER=${ARJ_RESTORE_CONFIRM:-}
if [ -z "$ANSWER" ]; then
  [ -t 0 ] || { echo "Not a terminal: set ARJ_RESTORE_CONFIRM=RESTORE to confirm." >&2; exit 1; }
  read -r -p "Replace the LIVE database, private files and uploads on $(hostname) with backup $TS? Type RESTORE: " ANSWER
fi
[ "$ANSWER" = RESTORE ] || { echo "Cancelled; nothing was changed."; exit 1; }

# Safety copy of the current state first.
SAFETY_TS=$(date -u +%Y%m%dT%H%M%SZ)
BACKUP_TS=$SAFETY_TS BACKUP_PRUNE=0 BACKUP_OFFSITE=0 bash ./backup.sh   # no pruning: the backup being restored may be older than 14 days
echo "Current state saved as backup $SAFETY_TS (undo this restore with: deploy/restore.sh $SAFETY_TS)."

trap 'echo "RESTORE FAILED. The site is left in maintenance mode and may hold partly restored data.
Fix the error and run deploy/restore.sh $TS again, or go back with deploy/restore.sh $SAFETY_TS.
To open the site anyway: docker compose -f deploy/docker-compose.yml exec app php artisan up" >&2' ERR

docker compose exec -T app php artisan down --retry=60
open_file "$DB" | gunzip | docker compose exec -T db sh -c 'umask 077; f=$(mktemp); trap "rm -f \"$f\"" EXIT
printf "[client]\nuser=root\npassword=\"%s\"\n" "$MARIADB_ROOT_PASSWORD" > "$f"
mariadb --defaults-extra-file="$f" "$MARIADB_DATABASE"'
if [ -f "$FILES" ]; then
  open_file "$FILES" | docker compose run --rm -T --no-deps --entrypoint "" app sh -c 'cd /var/www/backend && rm -rf storage/app/* public/uploads/* && tar -xzf -'
elif [ -f "$OLD_STORAGE" ]; then   # backups made before uploads were included
  docker compose run --rm -T --no-deps --entrypoint "" app sh -c 'cd /var/www/backend/storage && rm -rf app && tar -xzf -' < "$OLD_STORAGE"
fi
docker compose exec -T app php artisan migrate --force
docker compose exec -T app php artisan optimize
docker compose exec -T app php artisan up
trap - ERR
echo "restored $TS"
