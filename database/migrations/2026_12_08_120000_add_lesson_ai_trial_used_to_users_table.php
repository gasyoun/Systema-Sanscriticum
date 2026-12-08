<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Счётчик пробных запросов к ИИ-помощнику занятия (features.lesson_ai).
 *
 * При включённом флаге помощник работает по подписке: полный дневной лимит —
 * уровню Club и выше, остальным — config('lesson_ai.trial_requests') пробных
 * запросов один раз за аккаунт. Здесь — сколько из них израсходовано.
 * Списывает и возвращает LessonAiService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('lesson_ai_trial_used')->default(0)->after('lesson_ai_tester');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('lesson_ai_trial_used');
        });
    }
};
