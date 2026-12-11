#!/bin/bash
# Backs up the database and the stored files, encrypted to TAALLAM_BACKUP_RECIPIENT (an age public key). The private key
# stays off the server, so a stolen backup or server cannot open the copies.
#   backup.sh daily   keeps running and makes a backup whenever the newest one is a day old
#   backup.sh now     makes one and stops
set -euo pipefail
umask 077

backup() {
  [[ "${TAALLAM_BACKUP_RECIPIENT:-}" == age1* ]] || { echo "TAALLAM_BACKUP_RECIPIENT is not set: nothing was backed up" >&2; return 1; }
  local stamp; stamp=$(date -u +%Y%m%d-%H%M%S)
  rm -f /backups/*.part
  # The database first: every file it mentions is then in the copy of the files, which is made after it.
  pg_dump --format=custom | age -r "$TAALLAM_BACKUP_RECIPIENT" -o "/backups/db-$stamp.dump.age.part"
  tar -C /files -cf - . | age -r "$TAALLAM_BACKUP_RECIPIENT" -o "/backups/files-$stamp.tar.age.part"
  mv "/backups/files-$stamp.tar.age.part" "/backups/files-$stamp.tar.age"
  mv "/backups/db-$stamp.dump.age.part" "/backups/db-$stamp.dump.age"
  find /backups -name '*.age' -mtime "+${TAALLAM_BACKUP_DAYS:-14}" -delete
  echo "Backed up: db-$stamp.dump.age, files-$stamp.tar.age"
}

case "${1:-daily}" in
  now) backup ;;
  daily)
    # As a program of its own: inside "||" the shell would go on after an error and keep a broken copy.
    while true; do
      [[ -n "$(find /backups -name 'db-*.age' -mmin -1430)" ]] || "$0" now || echo "The backup failed" >&2
      sleep 600
    done ;;
  *) echo "usage: backup.sh now|daily" >&2; exit 2 ;;
esac
