<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * H8890 (MG 13-12-2026): полное расписание — не чаще раза в год на группу,
 * при изменении — только следующие 4 занятия.
 *
 * `full_sent_at` — якорь годового счётчика: когда группа последний раз
 * получала ПОЛНЫЙ пост. Строки, созданные до этой миграции, назад не
 * восстанавливаются: их последний отправленный текст БЫЛ полным постом (до
 * H8890 других вариантов не существовало), поэтому бэкфилл
 * `full_sent_at = sent_at` — факт, а не догадка. Без него в день выката
 * каждая живая группа получила бы немедленный полный повтор.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_posts', function (Blueprint $table): void {
            $table->timestamp('full_sent_at')->nullable()->after('sent_at');
        });

        DB::table('schedule_posts')
            ->whereNull('full_sent_at')
            ->update(['full_sent_at' => DB::raw('sent_at')]);
    }

    public function down(): void
    {
        Schema::table('schedule_posts', function (Blueprint $table): void {
            $table->dropColumn('full_sent_at');
        });
    }
};
