<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MG 14-12-2026: полное расписание в чат группы — дважды за курс (старт и
 * финиш), при корректировке — дополнительный короткий пост.
 *
 * `start_sent_at`/`end_sent_at` — отметки вех; `schedule_hash` — последняя
 * учтённая версия расписания (полный текст), чтобы свип отличал реальную
 * корректировку от повторного захода. `full_sent_at` остаётся для отката.
 *
 * Бэкфилл: у существующих строк последний полный пост уже был — считаем его
 * стартовым (`start_sent_at = full_sent_at`), иначе в день выката группы
 * получили бы немедленный повторный полный пост. `schedule_hash = text_hash`
 * — последняя отправленная версия.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_posts', function (Blueprint $table): void {
            $table->string('schedule_hash', 64)->nullable()->after('text_hash');
            $table->timestamp('start_sent_at')->nullable()->after('full_sent_at');
            $table->timestamp('end_sent_at')->nullable()->after('start_sent_at');
        });

        DB::table('schedule_posts')->update([
            'schedule_hash' => DB::raw('text_hash'),
            'start_sent_at' => DB::raw('full_sent_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('schedule_posts', function (Blueprint $table): void {
            $table->dropColumn(['schedule_hash', 'start_sent_at', 'end_sent_at']);
        });
    }
};
