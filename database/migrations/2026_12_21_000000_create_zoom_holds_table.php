<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Грамматические группы: n8n до заливки спрашивает у преподавателя
        // название занятия и кладёт сюда исходный Zoom-вебхук + контекст.
        // По ответу препода Laravel перезапускает n8n с этим payload + lesson_name,
        // чтобы название подставилось по всей цепочке (YT/Rutube/урок/анонс).
        Schema::create('zoom_holds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->string('meeting_id');
            $table->string('teacher_telegram_id');
            $table->json('raw_payload');
            $table->timestamps();

            $table->index(['teacher_telegram_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zoom_holds');
    }
};
