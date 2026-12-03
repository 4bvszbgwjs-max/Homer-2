<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sendings', function (Blueprint $table) {
            $table->string('idempotencyKey', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('sendings', function (Blueprint $table) {
            $table->dropUnique(['idempotencyKey']);
            $table->dropColumn('idempotencyKey');
        });
    }
};
