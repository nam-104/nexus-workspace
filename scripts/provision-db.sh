#!/usr/bin/env bash
# Provision database roles and privileges (task P1-02). Used by CI and Linux/WSL shells.
# Required environment: PGHOST, PGPORT, PGUSER, PGPASSWORD (superuser) and
# NEXUS_OWNER_PASSWORD, NEXUS_APP_PASSWORD, NEXUS_ADMIN_PASSWORD, PGBOUNCER_AUTH_PASSWORD.
# Optional: NEXUS_DATABASES (space separated, default "nexus nexus_test").
# Passwords are sent to psql on stdin, never as command-line arguments.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
sql="$root/docker/postgres/provision-roles.sql"

for var in NEXUS_OWNER_PASSWORD NEXUS_APP_PASSWORD NEXUS_ADMIN_PASSWORD PGBOUNCER_AUTH_PASSWORD; do
  [ -n "${!var:-}" ] || { echo "Missing $var" >&2; exit 1; }
done

# Escape a value for a psql single-quoted string.
quote() { printf "%s" "$1" | sed "s/'/''/g"; }

for db in ${NEXUS_DATABASES:-nexus nexus_test}; do
  echo "Provisioning roles in database '$db'"
  {
    printf "\\\\set dbname '%s'\n" "$(quote "$db")"
    printf "\\\\set owner_password '%s'\n" "$(quote "$NEXUS_OWNER_PASSWORD")"
    printf "\\\\set app_password '%s'\n" "$(quote "$NEXUS_APP_PASSWORD")"
    printf "\\\\set admin_password '%s'\n" "$(quote "$NEXUS_ADMIN_PASSWORD")"
    printf "\\\\set auth_password '%s'\n" "$(quote "$PGBOUNCER_AUTH_PASSWORD")"
    cat "$sql"
  } | psql -X -q -v ON_ERROR_STOP=1 -d postgres -f -
done
echo "Done"
