<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_jobs', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('leaseUntil')->nullable()->index();
            $table->timestampTz('updatedAt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('export_jobs', function (Blueprint $table) {
            $table->dropColumn(['attempts', 'leaseUntil', 'updatedAt']);
        });
    }
};
