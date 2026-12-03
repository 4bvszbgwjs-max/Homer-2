<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('resource', 20);
            $table->string('format', 10);
            $table->string('status', 20)->default('queued')->index();
            $table->string('path', 500)->nullable();
            $table->text('error')->nullable();
            $table->string('requestedBy', 200);
            $table->timestampTz('createdAt');
            $table->timestampTz('startedAt')->nullable();
            $table->timestampTz('completedAt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_jobs');
    }
};
