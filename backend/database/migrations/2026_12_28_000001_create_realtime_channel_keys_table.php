<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The key in the names of the realtime channels of a tenant (P3-09), one row per tenant, made when first asked for.
     *
     * The signature that lets a connection in to a channel never expires, so taking a right away means moving the channels:
     * a new key gives them all new names, and what was signed for the old ones opens nothing any more. The key is no secret
     * (it is in the names); it only has to be one that was never used before.
     *
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('realtime_channel_keys', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('channel_key')->default(DB::raw('gen_random_uuid()'));
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'uq_realtime_channel_keys_tenant_id_id');
            $table->unique('tenant_id', 'uq_realtime_channel_keys_tenant');
        });

        DB::statement('ALTER TABLE realtime_channel_keys ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE realtime_channel_keys FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation_realtime_channel_keys ON realtime_channel_keys USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_channel_keys');
    }
};
