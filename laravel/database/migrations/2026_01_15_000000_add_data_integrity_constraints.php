<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Clean legacy rows before adding strict constraints.
        DB::statement('UPDATE messages SET status = 0 WHERE status NOT BETWEEN 0 AND 8');
        DB::statement('UPDATE messages SET type = NULL WHERE type IS NOT NULL AND (type < 0 OR type > 2)');
        DB::statement('UPDATE scenarios SET "messageType" = NULL WHERE "messageType" IS NOT NULL AND ("messageType" < 0 OR "messageType" > 2)');
        DB::statement('UPDATE sendings SET status = 0 WHERE status NOT BETWEEN 0 AND 8');

        DB::statement(<<<'SQL'
            WITH ranked AS (
                SELECT id, row_number() OVER (PARTITION BY COALESCE("messageType", -1) ORDER BY id) AS position
                FROM scenarios
                WHERE "byDefault" AND NOT "isDeleted"
            )
            UPDATE scenarios AS target
            SET "byDefault" = false, "updatedAt" = now()
            FROM ranked
            WHERE target.id = ranked.id AND ranked.position > 1
            SQL);

        DB::statement('CREATE UNIQUE INDEX scenarios_default_message_type_idx ON scenarios (COALESCE("messageType", -1)) WHERE "byDefault" AND NOT "isDeleted"');
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_status_check CHECK (status BETWEEN 0 AND 8)');
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_type_check CHECK (type IS NULL OR type BETWEEN 0 AND 2)');
        DB::statement('ALTER TABLE scenarios ADD CONSTRAINT scenarios_message_type_check CHECK ("messageType" IS NULL OR "messageType" BETWEEN 0 AND 2)');
        DB::statement('ALTER TABLE sendings ADD CONSTRAINT sendings_status_check CHECK (status BETWEEN 0 AND 8)');
        DB::statement('ALTER TABLE sendings ADD CONSTRAINT sendings_attempts_check CHECK (attempts >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sendings DROP CONSTRAINT IF EXISTS sendings_attempts_check');
        DB::statement('ALTER TABLE sendings DROP CONSTRAINT IF EXISTS sendings_status_check');
        DB::statement('ALTER TABLE scenarios DROP CONSTRAINT IF EXISTS scenarios_message_type_check');
        DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_type_check');
        DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_status_check');
        DB::statement('DROP INDEX IF EXISTS scenarios_default_message_type_idx');
    }
};
