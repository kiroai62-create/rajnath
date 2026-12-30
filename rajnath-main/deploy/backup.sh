#!/usr/bin/env bash
# Nightly backup: database dump + private storage + uploaded photos, encrypted, kept 14 days.
# deploy/install.sh installs the nightly run in /etc/cron.d/arj-backup (02:15 server time).
#
#   deploy/backup.sh          make a backup (deploy.sh and restore.sh also call it first)
#   deploy/backup.sh --init   create the backup folder and the encryption key (asks for sudo when needed)
#
# Files: $BACKUP_DIR/db-<TS>.sql.gz.enc, files-<TS>.tar.gz.enc and <TS>.sha256 (AES-256, openssl).
# Key:   $BACKUP_KEY_FILE (default /etc/arj/backup.key), outside the repository and outside the backup
#        folder. Keep a copy of it off the server (password manager): without it no backup can be restored.
# Off-server copy (optional): if $BACKUP_OFFSITE_HOOK (default /etc/arj/backup-offsite) is executable, it is run
#   as  <hook> <backup-dir> <TS> <file>...  after every nightly backup; a failing hook makes this script fail
#   (the backups taken by deploy.sh and restore.sh stay local).
#   Example hook:  #!/bin/sh
#                  rclone copy --max-age 25h "$1" remote:arj-backups
set -euo pipefail
cd "$(dirname "$0")"
DEST=${BACKUP_DIR:-/opt/arj-backups}
KEY=${BACKUP_KEY_FILE:-/etc/arj/backup.key}
HOOK=${BACKUP_OFFSITE_HOOK:-/etc/arj/backup-offsite}

as_root() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo "$@"; fi; }

# Creates a folder owned by the current user, with sudo only if this user cannot create it.
own_dir() {
  mkdir -p "$1" 2>/dev/null || as_root install -d -m 700 -o "$(id -u)" -g "$(id -g)" "$1"
  [ -w "$1" ] || as_root chown "$(id -u):$(id -g)" "$1"
  chmod 700 "$1"
}

command -v openssl >/dev/null || { echo "openssl is needed for encrypted backups: sudo apt install -y openssl" >&2; exit 1; }

if [ "${1:-}" = "--init" ]; then
  own_dir "$DEST"
  if [ ! -s "$KEY" ]; then
    own_dir "$(dirname "$KEY")"
    (umask 077 && openssl rand -hex 32 > "$KEY.new" && mv "$KEY.new" "$KEY")
    echo "Created the backup encryption key $KEY."
    echo "COPY IT OFF THE SERVER NOW (e.g. into your password manager): cat $KEY"
    echo "Without it, no backup can be restored."
  fi
  [ -r "$KEY" ] || { echo "Cannot read $KEY as $(id -un). Fix: sudo chown $(id -un) $KEY"; exit 1; }
  exit 0
fi

[ -r "$KEY" ] && [ -s "$KEY" ] || { echo "Backup key $KEY is missing or unreadable — run: deploy/backup.sh --init" >&2; exit 1; }
[ -d "$DEST" ] && [ -w "$DEST" ] || { echo "Backup folder $DEST is missing or not writable — run: deploy/backup.sh --init" >&2; exit 1; }
ln -sfn .env.production .env
TS=${BACKUP_TS:-$(date -u +%Y%m%dT%H%M%SZ)}
enc() { openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$KEY"; }
DB="$DEST/db-$TS.sql.gz.enc"; FILES="$DEST/files-$TS.tar.gz.enc"
trap 'rm -f "$DB.part" "$FILES.part"' EXIT

# The root password goes into a temporary option file (mode 600) inside the db container, never on a
# command line where `ps` on the host could show it.
docker compose exec -T db sh -c 'umask 077; f=$(mktemp); trap "rm -f \"$f\"" EXIT
printf "[client]\nuser=root\npassword=\"%s\"\n" "$MARIADB_ROOT_PASSWORD" > "$f"
mariadb-dump --defaults-extra-file="$f" --single-transaction --routines --triggers "$MARIADB_DATABASE"' \
  | gzip -9 | enc > "$DB.part"
docker compose run --rm -T --no-deps --entrypoint "" app tar -C /var/www/backend -czf - storage/app public/uploads \
  | enc > "$FILES.part"
mv "$DB.part" "$DB"; mv "$FILES.part" "$FILES"
(cd "$DEST" && sha256sum "db-$TS.sql.gz.enc" "files-$TS.tar.gz.enc" > "$TS.sha256")
[ "${BACKUP_PRUNE:-1}" = 0 ] || find "$DEST" -maxdepth 1 -type f -mtime +14 -delete   # restore.sh skips this
if [ "${BACKUP_OFFSITE:-1}" != 0 ] && [ -x "$HOOK" ]; then   # deploy.sh and restore.sh skip it
  "$HOOK" "$DEST" "$TS" "$DB" "$FILES" "$DEST/$TS.sha256" || { echo "backup $TS saved locally, but the off-server copy ($HOOK) FAILED" >&2; exit 1; }
  echo "backup $TS copied off the server"
fi
echo "backup $TS ok"
