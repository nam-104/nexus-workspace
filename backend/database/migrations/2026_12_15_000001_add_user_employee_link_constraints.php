<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * One member, one employee record (P2-06).
     *
     * tenant_users.employee_id is the source of the link; employees.user_id is its mirror and the two are written in the
     * same transaction. Two partial unique indexes make the link one-to-one on rows that are not soft-deleted, and
     * invitations.link_employee_by_email lets an invitation ask to be linked to the employee with the same email when it
     * is accepted. Mirrors docs/database/schema_core_identity.sql.
     *
     * Rows that exist today are brought in line first: employees.user_id is rewritten from the live links. A case that
     * cannot be settled without a guess (two members on one employee, an employee already pointing at someone else, a
     * live member linked to an employee that was deleted) stops the migration with the rows named, so nobody's record is
     * linked to the wrong person by a script.
     */
    public function up(): void
    {
        // FORCE RLS binds the table owner too; the check and the rewrite have to see every workspace.
        DB::statement('SET LOCAL ROLE nexus_rls_bypass');

        $this->refuseUnsettledLinks();

        // Mirror of the live links. A pointer with no live member behind it is stale and is cleared.
        DB::statement(<<<'SQL'
            UPDATE employees e
            SET user_id = tu.user_id
            FROM tenant_users tu
            WHERE tu.tenant_id = e.tenant_id AND tu.employee_id = e.id AND tu.deleted_at IS NULL
              AND e.deleted_at IS NULL AND e.user_id IS DISTINCT FROM tu.user_id
            SQL);
        DB::statement(<<<'SQL'
            UPDATE employees e
            SET user_id = NULL
            WHERE e.user_id IS NOT NULL AND e.deleted_at IS NULL AND NOT EXISTS (
                SELECT 1 FROM tenant_users tu
                WHERE tu.tenant_id = e.tenant_id AND tu.employee_id = e.id AND tu.deleted_at IS NULL
            )
            SQL);

        DB::statement('RESET ROLE');

        DB::statement('CREATE UNIQUE INDEX uq_tenant_users_employee ON tenant_users (tenant_id, employee_id) WHERE deleted_at IS NULL AND employee_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX uq_employees_user ON employees (tenant_id, user_id) WHERE deleted_at IS NULL AND user_id IS NOT NULL');
        DB::statement('ALTER TABLE invitations ADD COLUMN link_employee_by_email BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE invitations DROP COLUMN IF EXISTS link_employee_by_email');
        DB::statement('DROP INDEX IF EXISTS uq_employees_user');
        DB::statement('DROP INDEX IF EXISTS uq_tenant_users_employee');
    }

    private function refuseUnsettledLinks(): void
    {
        $problems = [
            'two live members linked to the same employee' => <<<'SQL'
                SELECT tenant_id, employee_id AS id FROM tenant_users
                WHERE deleted_at IS NULL AND employee_id IS NOT NULL
                GROUP BY tenant_id, employee_id HAVING count(*) > 1
                SQL,
            'a live member linked to an employee that is deleted' => <<<'SQL'
                SELECT tu.tenant_id, tu.id FROM tenant_users tu
                JOIN employees e ON e.tenant_id = tu.tenant_id AND e.id = tu.employee_id
                WHERE tu.deleted_at IS NULL AND e.deleted_at IS NOT NULL
                SQL,
            'an employee that points at a different user than the member linked to it' => <<<'SQL'
                SELECT e.tenant_id, e.id FROM employees e
                JOIN tenant_users tu ON tu.tenant_id = e.tenant_id AND tu.employee_id = e.id AND tu.deleted_at IS NULL
                WHERE e.deleted_at IS NULL AND e.user_id IS NOT NULL AND e.user_id <> tu.user_id
                SQL,
        ];

        foreach ($problems as $what => $sql) {
            $rows = DB::select($sql.' LIMIT 20');
            if ($rows !== []) {
                $listed = implode(', ', array_map(fn ($r) => $r->tenant_id.'/'.$r->id, $rows));
                throw new RuntimeException("Cannot make the user-employee link one-to-one: {$what} (tenant/id, up to 20 shown): {$listed}. Settle these rows by hand and run the migration again.");
            }
        }
    }
};
