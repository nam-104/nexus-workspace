<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Reads PostgreSQL catalogs so tests can compare schemas and look for structural mistakes.
 */
final class SchemaCatalog
{
    /**
     * A normalized, name-independent description of one schema (tables, columns, constraints, indexes,
     * row-level security and functions), as a flat list of strings that can be compared with another schema.
     *
     * @return list<string>
     */
    public static function describe(string $schema, string $connection = 'pgsql_migrate'): array
    {
        $db = DB::connection($connection);
        // pg_get_* print names unqualified only when the schema is visible in the search path.
        $db->statement('select set_config(\'search_path\', ?, false)', [$schema.', public']);

        $lines = [];

        $tables = array_map(fn ($r) => $r->name, $db->select("select c.relname as name from pg_class c where c.relnamespace = ?::regnamespace and c.relkind = 'r' and c.relname <> 'migrations' order by 1", [$schema]));

        foreach ($tables as $table) {
            $lines[] = "table $table";
        }

        foreach ($db->select(<<<'SQL'
            select c.relname as tbl, a.attname as col, format_type(a.atttypid, a.atttypmod) as type,
                   a.attnotnull as notnull, pg_get_expr(d.adbin, d.adrelid) as def
            from pg_attribute a
            join pg_class c on c.oid = a.attrelid
            left join pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum
            where c.relnamespace = ?::regnamespace and c.relkind = 'r' and c.relname <> 'migrations'
              and a.attnum > 0 and not a.attisdropped
            SQL, [$schema]) as $r) {
            $lines[] = sprintf('column %s.%s %s %s default %s', $r->tbl, $r->col, $r->type, $r->notnull ? 'NOT NULL' : 'NULL', $r->def ?? '-');
        }

        // Constraint names differ between the migration and the reference file, definitions must not.
        // NOT NULL constraints (contype n) are already visible as column flags.
        foreach ($db->select(<<<'SQL'
            select c.relname as tbl, k.contype, pg_get_constraintdef(k.oid) as def
            from pg_constraint k join pg_class c on c.oid = k.conrelid
            where c.relnamespace = ?::regnamespace and c.relname <> 'migrations' and k.contype <> 'n'
            SQL, [$schema]) as $r) {
            $lines[] = "constraint $r->tbl $r->contype $r->def";
        }

        foreach ($db->select('select indexdef from pg_indexes where schemaname = ? and tablename <> \'migrations\'', [$schema]) as $r) {
            $lines[] = 'index '.preg_replace('/^CREATE (UNIQUE )?INDEX \S+ ON (\S+\.)?/', 'CREATE $1INDEX ON ', $r->indexdef);
        }

        foreach ($db->select(<<<'SQL'
            select relname, relrowsecurity as rls, relforcerowsecurity as force
            from pg_class where relnamespace = ?::regnamespace and relkind = 'r' and relname <> 'migrations'
            SQL, [$schema]) as $r) {
            $lines[] = sprintf('rls %s enabled=%s forced=%s', $r->relname, var_export((bool) $r->rls, true), var_export((bool) $r->force, true));
        }

        foreach ($db->select('select tablename, policyname, cmd, roles::text as roles, qual, with_check from pg_policies where schemaname = ?', [$schema]) as $r) {
            $lines[] = "policy $r->tablename $r->policyname $r->cmd $r->roles ".($r->qual ?? '-').' check '.($r->with_check ?? '-');
        }

        foreach ($db->select(<<<'SQL'
            select p.proname, pg_get_function_identity_arguments(p.oid) as args, p.prosecdef, p.provolatile,
                   pg_get_userbyid(p.proowner) as owner, p.proacl::text as acl, p.proconfig::text as config, p.prosrc
            from pg_proc p
            where p.pronamespace = ?::regnamespace
              and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e') -- not owned by an extension
            SQL, [$schema]) as $r) {
            $lines[] = sprintf('function %s(%s) secdef=%s volatility=%s owner=%s acl=%s config=%s body=%s', $r->proname, $r->args, var_export((bool) $r->prosecdef, true), $r->provolatile, $r->owner, $r->acl ?? '-', $r->config ?? '-', preg_replace('/\s+/', ' ', trim($r->prosrc)));
        }

        sort($lines);

        return $lines;
    }

    /**
     * Foreign keys of the public schema that no non-partial index leads with. PostgreSQL does not create
     * such an index by itself, and without it deletes and joins on the referencing columns scan the whole table.
     *
     * @return list<string>
     */
    public static function unindexedForeignKeys(string $connection = 'pgsql_migrate'): array
    {
        $rows = DB::connection($connection)->select(<<<'SQL'
            select c.conrelid::regclass::text as tbl, c.conname,
                   (select string_agg(a.attname, ', ' order by k.ord)
                      from unnest(c.conkey) with ordinality as k(attnum, ord)
                      join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k.attnum) as cols
            from pg_constraint c
            where c.contype = 'f' and c.connamespace = 'public'::regnamespace
              and not exists (
                  select 1 from pg_index i
                  where i.indrelid = c.conrelid and i.indpred is null
                    and (string_to_array(i.indkey::text, ' ')::int2[])[1:cardinality(c.conkey)] = c.conkey
              )
            order by 1, 2
            SQL);

        return array_values(array_map(fn ($r) => "$r->tbl ($r->cols) via $r->conname", $rows));
    }

    public static function foreignKeyCount(string $connection = 'pgsql_migrate'): int
    {
        return (int) DB::connection($connection)->selectOne("select count(*) as n from pg_constraint where contype = 'f' and connamespace = 'public'::regnamespace")->n;
    }
}
