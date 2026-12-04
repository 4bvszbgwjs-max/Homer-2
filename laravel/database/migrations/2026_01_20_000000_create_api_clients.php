<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('token_hash', 64)->unique();
            $table->jsonb('scopes');
            $table->boolean('active')->default(true);
            $table->timestampTz('lastUsedAt')->nullable();
            $table->string('lastUsedIp', 45)->nullable();
            $table->timestampTz('createdAt');
            $table->timestampTz('updatedAt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_clients');
    }
};
