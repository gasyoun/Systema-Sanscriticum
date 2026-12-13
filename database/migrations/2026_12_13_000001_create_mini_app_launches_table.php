<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Журнал запусков мини-приложения (аналитика, без ПД). См. план data.md §2.1.
    public function up(): void
    {
        Schema::create('mini_app_launches', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 8);
            $table->string('external_id', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome', 16);
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['platform', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mini_app_launches');
    }
};
