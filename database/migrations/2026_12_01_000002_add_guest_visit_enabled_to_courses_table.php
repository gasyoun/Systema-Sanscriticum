<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Флаг курса «открыт для разового бесплатного посещения»: студент с другого
     * курса может один раз занять гостевое место на живом занятии этого курса.
     * Список таких курсов кабинет показывает в блоке «Бесплатное знакомство».
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->boolean('guest_visit_enabled')
                ->default(false)
                ->after('is_active')
                ->comment('Разовое бесплатное посещение живого занятия: 1 раз на курс');
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn('guest_visit_enabled');
        });
    }
};
