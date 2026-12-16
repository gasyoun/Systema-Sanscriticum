<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Подтверждение расписания преподавателем (пилот, MG 01-12-2026).
 *
 * Преподаватель получает черновик полного расписания группы в личку и либо
 * подтверждает его (тогда пост уходит в общий чат), либо правит. Подтверждение
 * привязано к версии расписания (sha256 текста поста): любое изменение
 * расписания меняет хеш и обесценивает прежнюю строку.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained();
            $table->foreignId('teacher_id')->nullable()->constrained()->nullOnDelete();
            // Telegram user id того, кто подтвердил/отклонил (аудит; DM-чат = тот же id).
            $table->string('actor_telegram_id')->nullable();
            // sha256 полного текста расписания на момент черновика/подтверждения.
            $table->string('schedule_text_hash', 64);
            $table->string('status', 16); // draft | confirmed | declined
            // Личка преподавателя, куда ушёл черновик (chat_id = telegram user id).
            $table->string('draft_chat_id')->nullable();
            $table->unsignedBigInteger('draft_message_id')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->timestamps();

            $table->index('group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_confirmations');
    }
};
