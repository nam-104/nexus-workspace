<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $roles = ['nexus_app', 'nexus_rls_bypass'];
        $found = DB::table('pg_roles')->whereIn('rolname', $roles)->pluck('rolname')->all();

        if ($missing = array_diff($roles, $found)) {
            throw new RuntimeException('Database roles are missing ('.implode(', ', $missing).'). Run scripts/provision-db.ps1 (or .sh); see docs/database/provisioning.md.');
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS "uuid-ossp";');

        // Tenants
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('status', 50)->default('ACTIVE');
            $table->string('plan_code', 50)->default('STARTER');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });

        // Users (Global System Identity)
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->string('email')->unique();
            $table->string('password_hash');
            $table->string('full_name');
            $table->text('avatar_url')->nullable();
            $table->string('status', 50)->default('ACTIVE');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });

        // Departments (Tenant-Scoped)
        Schema::create('departments', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('name');
            $table->string('code', 50);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_departments_tenant_id_id');
            $table->index(['tenant_id', 'parent_id'], 'idx_departments_tenant_parent');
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
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_employees_tenant_id_id');
            $table->index(['tenant_id', 'department_id'], 'idx_employees_tenant_department');
            $table->index('user_id', 'idx_employees_user');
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
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_tenant_users_tenant_id_id');
            $table->index('user_id', 'idx_tenant_users_user');
            $table->index(['tenant_id', 'employee_id'], 'idx_tenant_users_tenant_employee');
            $table->foreign(['tenant_id', 'employee_id'])->references(['tenant_id', 'id'])->on('employees');
        });

        // Roles
        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('code', 100);
            $table->boolean('is_system')->default(false);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'uq_roles_tenant_id_id');
            $table->unique(['tenant_id', 'code'], 'uq_roles_code');
        });

        // Permissions (Master List)
        Schema::create('permissions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuid_generate_v4()'));
            $table->string('module', 50);
            $table->string('action', 100)->unique();
            $table->text('description')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
        });

        // Role Permissions
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('role_id');
            $table->foreignUuid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->string('data_scope', 50)->default('OWN'); // OWN, PARTICIPANT, TEAM, DEPARTMENT, TENANT

            $table->primary(['tenant_id', 'role_id', 'permission_id']);
            $table->index('permission_id', 'idx_role_permissions_permission');
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->cascadeOnDelete();
        });

        // User Roles
        Schema::create('user_roles', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('role_id');

            $table->primary(['tenant_id', 'user_id', 'role_id']);
            $table->index(['tenant_id', 'role_id'], 'idx_user_roles_tenant_role');
            $table->index('user_id', 'idx_user_roles_user');
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->cascadeOnDelete();
        });

        // Business-key uniqueness ignores soft-deleted rows
        DB::statement('CREATE UNIQUE INDEX uq_departments_code ON departments (tenant_id, code) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX uq_employees_code ON employees (tenant_id, employee_code) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX uq_tenant_user ON tenant_users (tenant_id, user_id) WHERE deleted_at IS NULL');

        // Allowed values of the status and scope columns (mirrors docs/database/schema_core_identity.sql)
        DB::statement("ALTER TABLE tenants ADD CONSTRAINT chk_tenants_status CHECK (status IN ('ACTIVE', 'SUSPENDED', 'PENDING', 'EXPIRED'))");
        DB::statement("ALTER TABLE users ADD CONSTRAINT chk_users_status CHECK (status IN ('ACTIVE', 'INACTIVE', 'BLOCKED'))");
        DB::statement("ALTER TABLE employees ADD CONSTRAINT chk_employees_status CHECK (status IN ('ACTIVE', 'LEAVE', 'TERMINATED'))");
        DB::statement("ALTER TABLE tenant_users ADD CONSTRAINT chk_tenant_users_status CHECK (status IN ('INVITED', 'ACTIVE', 'SUSPENDED'))");
        DB::statement("ALTER TABLE role_permissions ADD CONSTRAINT chk_role_permissions_data_scope CHECK (data_scope IN ('OWN', 'PARTICIPANT', 'TEAM', 'DEPARTMENT', 'TENANT'))");

        // PostgreSQL RLS Enforcement
        $tables = ['departments', 'employees', 'tenant_users', 'roles', 'role_permissions', 'user_roles'];
        foreach ($tables as $tbl) {
            DB::statement("ALTER TABLE {$tbl} ENABLE ROW LEVEL SECURITY;");
            DB::statement("ALTER TABLE {$tbl} FORCE ROW LEVEL SECURITY;");
            DB::statement("CREATE POLICY tenant_isolation_{$tbl} ON {$tbl} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);");
        }

        // Login helper: tenants of a user before any tenant context exists.
        // It must be owned by a BYPASSRLS role (FORCE RLS also binds the table owner). migrate:fresh does not run
        // down(), so a previous copy may still exist owned by nexus_rls_bypass; only its owner can drop it, and
        // nexus_owner may SET ROLE to it (docs/database/provisioning.md).
        DB::statement('SET LOCAL ROLE nexus_rls_bypass');
        DB::statement('DROP FUNCTION IF EXISTS list_user_tenants(UUID)');
        DB::statement('RESET ROLE');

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
        // Grants first, then the hand-over: after the owner changes, nexus_owner no longer holds the privileges to grant.
        DB::statement('REVOKE ALL ON FUNCTION list_user_tenants(UUID) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION list_user_tenants(UUID) TO nexus_app');
        DB::statement('ALTER FUNCTION list_user_tenants(UUID) OWNER TO nexus_rls_bypass');

        // Laravel's own bookkeeping table is not application data: the application roles do not need it.
        DB::statement('REVOKE ALL ON TABLE migrations FROM nexus_app, nexus_rls_bypass');
        DB::statement('REVOKE ALL ON SEQUENCE migrations_id_seq FROM nexus_app, nexus_rls_bypass');
    }

    public function down(): void
    {
        DB::statement('SET LOCAL ROLE nexus_rls_bypass');
        DB::statement('DROP FUNCTION IF EXISTS list_user_tenants(UUID)');
        DB::statement('RESET ROLE');

        $tables = ['user_roles', 'role_permissions', 'permissions', 'roles', 'tenant_users', 'employees', 'departments', 'users', 'tenants'];
        foreach ($tables as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
