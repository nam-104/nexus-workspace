<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Confidential columns of employees (P2-03, docs/security/security-policy.md, mục 1 và 4): each holds ciphertext
     * written by the application (App\Shared\Security\Encryption), never a plain value, so all are TEXT and optional.
     * national_id_index is the blind index of the national id, to find or refuse a duplicate by exact value.
     * Email and national id are unique among the live employees of one workspace.
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->text('salary')->nullable();
            $table->text('contract')->nullable();
            $table->text('national_id')->nullable();
            $table->string('national_id_index', 80)->nullable();
            $table->text('date_of_birth')->nullable();
            $table->text('address')->nullable();
            $table->text('bank_account')->nullable();
        });

        DB::statement('CREATE UNIQUE INDEX uq_employees_email ON employees (tenant_id, lower(email)) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX uq_employees_national_id ON employees (tenant_id, national_id_index) WHERE deleted_at IS NULL AND national_id_index IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS uq_employees_national_id');
        DB::statement('DROP INDEX IF EXISTS uq_employees_email');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['salary', 'contract', 'national_id', 'national_id_index', 'date_of_birth', 'address', 'bank_account']);
        });
    }
};
