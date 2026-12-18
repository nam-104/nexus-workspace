<?php

namespace Tests\Support;

/**
 * Looks for a piece of text in every column that can hold text of every table of the database (not the migration
 * list), the way somebody who can read the whole database would: a test that expects a secret to be kept out of the
 * clear finds out in which column it leaked. Reads through the administration connection, so row-level security hides nothing.
 */
final class DatabaseScan
{
    /**
     * The "table.column" of every column in which some row holds the needle.
     *
     * @return list<string>
     */
    public static function hits(string $needle): array
    {
        $db = SchemaFixtures::db();
        $columns = $db->select(
            "select table_name as t, column_name as c from information_schema.columns
             where table_schema = 'public' and table_name <> 'migrations'
               and data_type in ('text', 'character varying', 'character', 'json', 'jsonb')
             order by 1, 2"
        );
        $pattern = '%'.addcslashes($needle, '%_\\').'%';

        $found = [];
        foreach ($columns as $column) {
            $count = $db->selectOne(sprintf('select count(*) as n from "%s" where ("%s")::text like ?', $column->t, $column->c), [$pattern]);

            if ($count->n > 0) {
                $found[] = $column->t.'.'.$column->c;
            }
        }

        return $found;
    }
}
