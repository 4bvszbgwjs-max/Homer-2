<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TRGM = [
        'channels' => [
            'channels_admin_code_trgm_idx' => 'code',
            'channels_admin_name_trgm_idx' => 'name',
        ],
        'recipients' => [
            'recipients_admin_name_trgm_idx' => 'name',
            'recipients_admin_phone_trgm_idx' => 'phone',
            'recipients_admin_email_trgm_idx' => 'email',
        ],
        'scenarios' => [
            'scenarios_admin_title_trgm_idx' => 'title',
            'scenarios_admin_description_trgm_idx' => 'description',
        ],
    ];

    public function up(): void
    {
        $schema = DB::scalar(<<<'SQL'
            SELECT quote_ident(n.nspname)
            FROM pg_extension AS e
            JOIN pg_namespace AS n ON n.oid = e.extnamespace
            WHERE e.extname = 'pg_trgm'
            SQL) ?? 'public';

        foreach (self::TRGM as $table => $indexes) {
            foreach ($indexes as $index => $column) {
                $this->dropInvalid($index);
                DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS public.$index ON public.$table USING gin (\"$column\" $schema.gin_trgm_ops)");
            }
        }

        // homer:prune-logs filters audit rows by occurred_at.
        $this->dropInvalid('admin_audit_occurred_at_idx');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS public.admin_audit_occurred_at_idx ON public.admin_audit (occurred_at)');

        // Hot delivery claim path: ready rows only.
        $this->dropInvalid('sendings_claim_idx');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS public.sendings_claim_idx ON public.sendings ("mustBeSend", id) WHERE status IN (0, 1) AND NOT "isDeleted"');
    }

    public function down(): void
    {
        foreach (array_keys(self::TRGM['channels'] + self::TRGM['recipients'] + self::TRGM['scenarios']) as $index) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS public.$index");
        }
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public.admin_audit_occurred_at_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public.sendings_claim_idx');
    }

    private function dropInvalid(string $index): void
    {
        // An interrupted concurrent build may leave an invalid index that blocks retries.
        if (DB::scalar('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', ['public.'.$index]) === false) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS public.$index");
        }
    }
};
