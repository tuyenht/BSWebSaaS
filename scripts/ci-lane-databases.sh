#!/usr/bin/env bash
# Clone a migrated PostgreSQL database once per Pest lane: CREATE DATABASE <lane> TEMPLATE <template>.
#
#   scripts/ci-lane-databases.sh <template-db> <lane-db>...
#
# Reads the privileged connection from DB_ADMIN_HOST, DB_ADMIN_PORT, DB_ADMIN_USERNAME and
# DB_ADMIN_PASSWORD (the CI job's env). The template must have no open connection.
#
# A template copy carries every object of the database: tables, grants, row-level security, default
# privileges, extensions. It does NOT carry ALTER DATABASE ... SET (and ALTER ROLE ... IN DATABASE ...
# SET) settings, so those are re-applied here. Roles are cluster-wide and need no copy. Each clone is
# then compared with the template (owners, grants, default privileges, extensions, policies, settings)
# and the script fails when they differ, so a lane never runs on a database that is not the migrated one.
set -euo pipefail

[[ $# -ge 2 ]] || { echo "usage: $0 <template-db> <lane-db>..." >&2; exit 2; }
tpl=$1
shift
for name in "$tpl" "$@"; do
    [[ "$name" =~ ^[a-z][a-z0-9_]*$ ]] || { echo "database name not allowed: $name" >&2; exit 2; }
done

export PGHOST=${DB_ADMIN_HOST:?} PGPORT=${DB_ADMIN_PORT:?} PGUSER=${DB_ADMIN_USERNAME:?} PGPASSWORD=${DB_ADMIN_PASSWORD:?}
psql_in() { psql -X -q -v ON_ERROR_STOP=1 -At "$@"; }

# What a clone must share with its template. Every part is read from the catalogs of the database it is run in.
read -r -d '' PRINT_SQL <<'SQL' || true
select md5(concat_ws(E'\n',
  (select coalesce(string_agg(extname || ' ' || extversion, ',' order by extname), '') from pg_extension),
  (select coalesce(string_agg(c.oid::regclass::text || ' ' || c.relkind::text || ' ' || c.relowner::regrole::text || ' '
      || coalesce(c.relacl::text, '-') || ' ' || c.relrowsecurity::text || c.relforcerowsecurity::text, ',' order by c.oid::regclass::text), '')
     from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p', 'v', 'm', 'S')),
  (select coalesce(string_agg(polrelid::regclass::text || ' ' || polname::text || ' ' || polcmd::text || ' ' || pg_get_expr(polqual, polrelid)
      || ' ' || coalesce(pg_get_expr(polwithcheck, polrelid), '-'), ',' order by polrelid::regclass::text, polname), '')
     from pg_policy),
  (select coalesce(string_agg(defaclrole::regrole::text || ' ' || defaclnamespace::text || ' ' || defaclobjtype::text || ' ' || defaclacl::text, ',' order by defaclrole::regrole::text, defaclobjtype, defaclacl::text), '')
     from pg_default_acl),
  (select coalesce(nspname || ' ' || nspowner::regrole::text || ' ' || coalesce(nspacl::text, '-'), '') from pg_namespace where nspname = 'public'),
  (select coalesce(string_agg(p.oid::regprocedure::text || ' ' || p.proowner::regrole::text || ' ' || coalesce(p.proacl::text, '-'), ',' order by p.oid::regprocedure::text), '')
     from pg_proc p where p.pronamespace = 'public'::regnamespace),
  (select coalesce(string_agg(coalesce(setrole::regrole::text, '*') || ' ' || setconfig::text, ',' order by setrole, setconfig::text), '')
     from pg_db_role_setting where setdatabase = (select oid from pg_database where datname = current_database()) or setdatabase = 0)
));
SQL

# The template's own per-database settings are compared as "the settings of this database"; the clone's
# are the same text once re-applied, so the print above uses current_database() on both sides.
tpl_print=$(psql_in -d "$tpl" -c "$PRINT_SQL")

for db in "$@"; do
    psql_in -d postgres -c "CREATE DATABASE \"$db\" TEMPLATE \"$tpl\""

    # ALTER DATABASE / ALTER ROLE ... IN DATABASE settings are not copied by TEMPLATE.
    psql_in -d postgres <<SQL
DO \$do\$
DECLARE
    r record;
    p text;
    v text;
BEGIN
    FOR r IN
        SELECT s.setrole, unnest(s.setconfig) AS kv
        FROM pg_db_role_setting s
        WHERE s.setdatabase = (SELECT oid FROM pg_database WHERE datname = '$tpl')
    LOOP
        p := split_part(r.kv, '=', 1);
        v := substr(r.kv, length(p) + 2);
        IF r.setrole = 0 THEN
            EXECUTE format('ALTER DATABASE %I SET %I TO %L', '$db', p, v);
        ELSE
            EXECUTE format('ALTER ROLE %I IN DATABASE %I SET %I TO %L', (SELECT rolname FROM pg_roles WHERE oid = r.setrole), '$db', p, v);
        END IF;
    END LOOP;
END
\$do\$;
SQL

    clone_print=$(psql_in -d "$db" -c "$PRINT_SQL")
    if [[ "$clone_print" != "$tpl_print" ]]; then
        echo "database $db differs from its template $tpl (grants, default privileges, extensions, policies or settings)" >&2
        exit 1
    fi
    echo "database $db cloned from $tpl (catalog print $clone_print)"
done
