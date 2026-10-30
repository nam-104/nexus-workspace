<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS "uuid-ossp";');

        // Tenants
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('status', 50)->default('ACTIVE');
            $table->string('plan_code', 50)->default('STARTER');
            $table->timestampsTz();
        });

        // Users (Global System Identity)
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->string('email')->unique();
            $table->string('password_hash');
            $table->string('full_name');
            $table->text('avatar_url')->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->timestampsTz();
        });

        // Departments (Tenant-Scoped)
        Schema::create('departments', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('name');
            $table->string('code', 50);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['tenant_id', 'id'], 'uq_departments_tenant_id_id');
            $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('departments');
        });

        // Employees
        Schema::create('employees', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete(); // back-reference; source of truth is tenant_users.employee_id
            $table->uuid('department_id')->nullable();
            $table->string('employee_code', 50);
            $table->string('full_name');
            $table->string('email');
            $table->string('phone', 50)->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->date('joined_date')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['tenant_id', 'id'], 'uq_employees_tenant_id_id');
            $table->foreign(['tenant_id', 'department_id'])->references(['tenant_id', 'id'])->on('departments');
        });

        // Tenant Users (Membership)
        Schema::create('tenant_users', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('employee_id')->nullable();
            $table->string('status', 50)->default('INVITED');
            $table->boolean('is_owner')->default(false);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['tenant_id', 'id'], 'uq_tenant_users_tenant_id_id');
            $table->index('user_id', 'idx_tenant_users_user');
            $table->foreign(['tenant_id', 'employee_id'])->references(['tenant_id', 'id'])->on('employees');
        });

        // Roles
        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('code', 100);
            $table->boolean('is_system')->default(false);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id'], 'uq_roles_tenant_id_id');
            $table->unique(['tenant_id', 'code'], 'uq_roles_code');
        });

        // Permissions (Master List)
        Schema::create('permissions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->string('module', 50);
            $table->string('action', 100)->unique();
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        // Role Permissions
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('role_id');
            $table->foreignUuid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->string('data_scope', 50)->default('OWN'); // OWN, PARTICIPANT, TEAM, DEPARTMENT, TENANT

            $table->primary(['tenant_id', 'role_id', 'permission_id']);
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->cascadeOnDelete();
        });

        // User Roles
        Schema::create('user_roles', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('role_id');

            $table->primary(['tenant_id', 'user_id', 'role_id']);
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->cascadeOnDelete();
        });

        // Business-key uniqueness ignores soft-deleted rows
        DB::statement('CREATE UNIQUE INDEX uq_departments_code ON departments (tenant_id, code) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX uq_employees_code ON employees (tenant_id, employee_code) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX uq_tenant_user ON tenant_users (tenant_id, user_id) WHERE deleted_at IS NULL');

        // PostgreSQL RLS Enforcement
        $tables = ['departments', 'employees', 'tenant_users', 'roles', 'role_permissions', 'user_roles'];
        foreach ($tables as $tbl) {
            DB::statement("ALTER TABLE {$tbl} ENABLE ROW LEVEL SECURITY;");
            DB::statement("ALTER TABLE {$tbl} FORCE ROW LEVEL SECURITY;");
            DB::statement("CREATE POLICY tenant_isolation_{$tbl} ON {$tbl} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);");
        }

        // Login helper: tenants of a user before any tenant context exists.
        // The function must be owned by a BYPASSRLS role (FORCE RLS also binds the table owner);
        // run `ALTER FUNCTION list_user_tenants(uuid) OWNER TO <bypass_role>` and GRANT EXECUTE to the app role during provisioning.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION list_user_tenants(p_user_id UUID)
            RETURNS TABLE (tenant_id UUID, name VARCHAR, slug VARCHAR, tenant_status VARCHAR, membership_status VARCHAR, is_owner BOOLEAN)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT t.id, t.name, t.slug, t.status, tu.status, tu.is_owner
                FROM tenant_users tu
                JOIN tenants t ON t.id = tu.tenant_id
                WHERE tu.user_id = p_user_id
                  AND tu.deleted_at IS NULL
                  AND tu.status IN ('INVITED', 'ACTIVE');
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION list_user_tenants(UUID) FROM PUBLIC');
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS list_user_tenants(UUID)');

        $tables = ['user_roles', 'role_permissions', 'permissions', 'roles', 'tenant_users', 'employees', 'departments', 'users', 'tenants'];
        foreach ($tables as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
