<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Z8N: маркер «урок → операция» для каркасного гейта ДЗ.
 *
 * Пустое значение = маркера нет, гейт падает обратно на подсказку по тексту
 * задания (так живут 98 уже существующих уроков). Заполненное — единственный
 * честный способ отличить A2 (ИИ запрещён) от C1 (ИИ разрешён).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->string('homework_operation', 64)->nullable()->after('homework_prompt');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('homework_operation');
        });
    }
};
