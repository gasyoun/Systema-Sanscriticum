<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 23-12-2026: персональное исключение из гейта оплаты блоков 13+ Бюлера.
 * Тумблер в карточке студента (UserResource) виден и сохраняется только
 * суперадмином; читает поле BuhlerBlockClubGate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('buhler_block_club_gate_waiver')->default(false)->after('lesson_ai_tester');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('buhler_block_club_gate_waiver');
        });
    }
};
