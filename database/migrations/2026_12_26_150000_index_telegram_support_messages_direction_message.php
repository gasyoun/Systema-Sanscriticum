<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Индекс под поиск ждущих ответов (TracksPendingDelivery::pendingOutgoing):
     * direction = 'outgoing' AND telegram_message_id < 0. До индекса запрос шёл
     * по первичному ключу через всю таблицу: 32 908 строк, 9 916 страниц, 131 мс
     * ради 7 строк (ANALYZE на проде 26-12-2026), и так каждую минуту.
     */
    public function up(): void
    {
        Schema::table('telegram_support_messages', function (Blueprint $table) {
            $table->index(['direction', 'telegram_message_id'], 'tsm_direction_message_idx');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_support_messages', function (Blueprint $table) {
            $table->dropIndex('tsm_direction_message_idx');
        });
    }
};
