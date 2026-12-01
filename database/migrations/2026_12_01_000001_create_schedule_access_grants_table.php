<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Гостевые места на ЖИВЫЕ занятия чужих курсов: одна строка = место
     * конкретного студента на конкретном занятии (`schedules`).
     *
     * Активность определяется не статусом, а `revoked_at` (NULL = активен) и
     * опциональным `expires_at` (NULL = действует до конца занятия — срок берём
     * из `schedules.end` в момент проверки, чтобы перенос занятия не «сжигал»
     * грант). UNIQUE(user_id, schedule_id) намеренно НЕ ставим: MySQL не умеет
     * partial unique, а «оживление» отозванной строки гоняется с параллельным
     * кликом. Уникальность активного места держит GuestSeatBooker под
     * lockForUpdate на пользователе (как ConditionalAccessGranter::grantLesson).
     */
    public function up(): void
    {
        Schema::create('schedule_access_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('schedule_id')->constrained()->cascadeOnDelete();
            // Денормализация: по ней считается квота «один раз на курс» и отчёты.
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10)->default('admin')->comment('admin|self — кто занял место');
            $table->text('reason')->nullable()->comment('Обязательна для source=admin (аудит)');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('expires_at')->nullable()->comment('NULL = до конца занятия');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'schedule_id']);
            $table->index(['user_id', 'course_id']);
            $table->index(['schedule_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_access_grants');
    }
};
