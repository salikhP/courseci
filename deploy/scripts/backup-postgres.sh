#!/bin/sh
# Run where kubectl has access. Copy the result off the physical homelab too.
set -eu
umask 077
backup_directory=${1:?Usage: backup-postgres.sh /absolute/backup/directory}
case "$backup_directory" in /*) ;; *) echo 'Use an absolute backup directory' >&2; exit 1;; esac
mkdir -p "$backup_directory"
backup_file="$backup_directory/courseci-$(date -u +%Y%m%dT%H%M%SZ).dump"
trap 'test ! -f "$backup_file.partial" || rm -f "$backup_file.partial"' EXIT
kubectl -n courseci exec statefulset/courseci-postgres -- pg_dump -U postgres -Fc courseci > "$backup_file.partial"
test -s "$backup_file.partial"
mv "$backup_file.partial" "$backup_file"
printf 'Created %s; copy it off-host and verify a restore.\n' "$backup_file"
