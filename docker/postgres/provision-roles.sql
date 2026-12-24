-- Provisioning of database roles and privileges (task P1-02). Idempotent: safe to run again at any time.
--
-- Run as a superuser, connected to the `postgres` database, once per application database:
--   scripts/provision-db.ps1 (Windows + docker compose)  or  scripts/provision-db.sh (CI, Linux)
-- The wrappers feed this file to psql on stdin, preceded by \set lines for:
--   dbname, owner_password, app_password, admin_password, auth_password
-- Passwords never appear on a command line.
--
-- Roles
--   nexus_owner      runs migrations; owns the database, schema and tables. Not used by the running application.
--   nexus_app        the application: DML only, subject to row-level security (no BYPASSRLS, not an owner).
--   nexus_rls_bypass BYPASSRLS; super-admin connection and owner of SECURITY DEFINER helpers (list_user_tenants).
--   pgbouncer_auth   lets PgBouncer look up the password hashes of the three roles above (and nothing else).

\set ON_ERROR_STOP on

-- 1. Roles (cluster-wide) -------------------------------------------------------------------------------------
SELECT 'CREATE ROLE nexus_owner'      WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'nexus_owner')      \gexec
SELECT 'CREATE ROLE nexus_app'        WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'nexus_app')        \gexec
SELECT 'CREATE ROLE nexus_rls_bypass' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'nexus_rls_bypass') \gexec
SELECT 'CREATE ROLE pgbouncer_auth'   WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'pgbouncer_auth')   \gexec

ALTER ROLE nexus_owner      WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'owner_password';
ALTER ROLE nexus_app        WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'app_password';
ALTER ROLE nexus_rls_bypass WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION BYPASSRLS   PASSWORD :'admin_password';
ALTER ROLE pgbouncer_auth   WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'auth_password';

-- nexus_owner must be able to SET ROLE to nexus_rls_bypass so a migration can run
-- ALTER FUNCTION ... OWNER TO nexus_rls_bypass. INHERIT FALSE: it does not silently gain that role's privileges.
GRANT nexus_rls_bypass TO nexus_owner WITH INHERIT FALSE, SET TRUE;

-- 2. Database --------------------------------------------------------------------------------------------------
SELECT format('CREATE DATABASE %I OWNER nexus_owner', :'dbname')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'dbname') \gexec

ALTER DATABASE :"dbname" OWNER TO nexus_owner;
REVOKE ALL ON DATABASE :"dbname" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"dbname" TO nexus_owner, nexus_app, nexus_rls_bypass, pgbouncer_auth;

-- 3. Inside the application database ------------------------------------------------------------------------------
\connect :"dbname"

ALTER SCHEMA public OWNER TO nexus_owner;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO nexus_app, nexus_rls_bypass;
-- nexus_rls_bypass becomes the owner of list_user_tenants, so it needs CREATE on the schema (PostgreSQL requires
-- the new owner of a function to hold CREATE on the function's schema).
GRANT CREATE ON SCHEMA public TO nexus_rls_bypass;

-- Functions created by nexus_owner are not executable by everyone: grant EXECUTE explicitly (see P1-03).
-- Default privileges are per database, so this must run after \connect (it is covered by RoleGuardTest).
ALTER DEFAULT PRIVILEGES FOR ROLE nexus_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;

-- Minimal privileges for objects nexus_owner creates (migrations). Never add GRANT ... ON ALL TABLES or ON ALL SEQUENCES
-- for the ones that exist already: this script runs again on databases in use, and that would give back what a migration
-- revoked (audit_logs, permissions, platform_admins, failed_jobs ...). ProvisioningRerunTest holds this.
ALTER DEFAULT PRIVILEGES FOR ROLE nexus_owner IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO nexus_app, nexus_rls_bypass;
ALTER DEFAULT PRIVILEGES FOR ROLE nexus_owner IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO nexus_app, nexus_rls_bypass;

-- 4. PgBouncer authentication lookup (auth_query) ---------------------------------------------------------------
-- PgBouncer logs in as pgbouncer_auth and may only call this function; it exposes the password hashes of the
-- three application roles, not of any other role (in particular not of the superuser).
CREATE SCHEMA IF NOT EXISTS pgbouncer;
REVOKE ALL ON SCHEMA pgbouncer FROM PUBLIC;
GRANT USAGE ON SCHEMA pgbouncer TO pgbouncer_auth;

CREATE OR REPLACE FUNCTION pgbouncer.get_auth(p_usename TEXT)
RETURNS TABLE (usename NAME, passwd TEXT)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog
AS $$
    SELECT s.usename, s.passwd
    FROM pg_catalog.pg_shadow s
    WHERE s.usename = p_usename
      AND s.usename IN ('nexus_owner', 'nexus_app', 'nexus_rls_bypass')
$$;

REVOKE ALL ON FUNCTION pgbouncer.get_auth(TEXT) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION pgbouncer.get_auth(TEXT) TO pgbouncer_auth;
