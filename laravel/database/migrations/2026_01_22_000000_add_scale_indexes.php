<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // Provider callbacks look up a sending by UUID and channel.
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS sendings_uuid_channel_idx ON public.sendings (uuid, channel)');

        // Failure metrics and the admin queue query only failed rows in the last day.
        DB::statement(<<<'SQL'
            CREATE INDEX CONCURRENTLY IF NOT EXISTS sendings_failure_idx
            ON public.sendings ("updatedAt")
            WHERE status IN (4, 5) AND "deliveryError" IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS sendings_failure_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS sendings_uuid_channel_idx');
    }
};
