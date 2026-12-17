<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('srs_review_states', function (Blueprint $table): void {
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('srs_review_states', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'created_at']);
        });
    }
};
