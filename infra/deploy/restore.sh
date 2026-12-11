#!/bin/bash
# Restores one backup. The private age key is read from standard input and is not stored.
#   restore.sh db-….dump.age [database]   into an empty or new database (default: $PGDATABASE)
#   restore.sh files-….tar.age            into an empty file store
set -euo pipefail
name=${1:?which backup?}
file="/backups/$(basename "$name")"
[[ -f "$file" ]] || { echo "No such backup: $name" >&2; exit 1; }

case "$(basename "$name")" in
  db-*)
    target=${2:-$PGDATABASE}
    [[ "$target" =~ ^[a-z][a-z0-9_]*$ ]] || { echo "Not a database name: $target" >&2; exit 2; }
    if [[ -z "$(psql -d postgres -Atc "select 1 from pg_database where datname = '$target'")" ]]; then createdb "$target"; fi
    if [[ -n "$(psql -d "$target" -Atc "select 1 from information_schema.schemata where schema_name = 'platform'")" ]]; then
      echo "The database $target already holds data. Restore into another name, or drop it yourself first." >&2; exit 1
    fi
    # The role the API connects as belongs to the server, not to the dump.
    psql -d postgres -v ON_ERROR_STOP=1 -v password="$TAALLAM_DB_APP_PASSWORD" -q <<'SQL'
select 'create role taallam_app login nosuperuser nobypassrls' where not exists (select 1 from pg_roles where rolname = 'taallam_app') \gexec
alter role taallam_app password :'password';
SQL
    age -d -i - "$file" | pg_restore --exit-on-error --dbname "$target" ;;
  files-*)
    [[ -z "$(ls -A /files)" ]] || { echo "The file store is not empty" >&2; exit 1; }
    age -d -i - "$file" | tar -C /files -xpf - ;;
  *) echo "Not a backup: $name" >&2; exit 2 ;;
esac
echo "Restored $name"
