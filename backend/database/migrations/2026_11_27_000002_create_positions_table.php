<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Positions of a workspace (P2-02): the job titles an employee can hold, with a level for ordering. An employee
     * has at most one, through a composite foreign key so a position of another tenant is refused by the database.
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 50);
            $table->smallInteger('level')->default(DB::raw('1'));
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_positions_tenant_id_id');
        });

        DB::statement('CREATE UNIQUE INDEX uq_positions_code ON positions (tenant_id, code) WHERE deleted_at IS NULL');
        DB::statement('ALTER TABLE positions ADD CONSTRAINT chk_positions_level CHECK (level BETWEEN 1 AND 99)');

        // Optional, so every employee row that exists today stays valid. The index leads with tenant_id like the key.
        Schema::table('employees', function (Blueprint $table) {
            $table->uuid('position_id')->nullable();
            $table->index(['tenant_id', 'position_id'], 'idx_employees_tenant_position');
            $table->foreign(['tenant_id', 'position_id'])->references(['tenant_id', 'id'])->on('positions');
        });

        DB::statement('ALTER TABLE positions ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE positions FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation_positions ON positions USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'position_id']);
            $table->dropIndex('idx_employees_tenant_position');
            $table->dropColumn('position_id');
        });

        Schema::dropIfExists('positions');
    }
};
