<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// API tokens of Laravel Sanctum (mobile devices now, integrations in P1-09), with UUID keys like the rest of the schema.
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
//
// tokenable is polymorphic (today only users, stored as the alias "user"), so it cannot have a foreign key. There is
// no tenant_id yet: a mobile token belongs to a person and works in every workspace that person belongs to. P1-09
// adds tenant_id for integration tokens, together with its row-level security policy.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE personal_access_tokens (
                id UUID PRIMARY KEY DEFAULT uuidv7(),
                tokenable_type VARCHAR(100) NOT NULL,
                tokenable_id UUID NOT NULL,
                name VARCHAR(255) NOT NULL,
                token VARCHAR(64) NOT NULL,
                abilities TEXT,
                last_used_at TIMESTAMPTZ(6),
                expires_at TIMESTAMPTZ(6),
                created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT uq_personal_access_tokens_token UNIQUE (token)
            )
            SQL);
        DB::statement('CREATE INDEX idx_personal_access_tokens_tokenable ON personal_access_tokens (tokenable_type, tokenable_id)');
        DB::statement('CREATE INDEX idx_personal_access_tokens_expires ON personal_access_tokens (expires_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
    }
};
