<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Для грамматических групп n8n-сценарий «ZOOM + АДМИНКА» перед созданием
        // урока спрашивает у преподавателя название занятия в личке. Сюда n8n
        // складывает всё готовое (ссылки уже залиты), а название досылается
        // ответом препода через Telegram-webhook — тогда и создаётся Lesson.
        Schema::create('pending_zoom_lessons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedInteger('block_number')->nullable();
            $table->date('lesson_date');
            $table->string('youtube_url')->nullable();
            $table->string('rutube_url')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('topic')->nullable();
            $table->string('teacher_telegram_id');
            $table->timestamps();

            $table->index(['teacher_telegram_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_zoom_lessons');
    }
};
