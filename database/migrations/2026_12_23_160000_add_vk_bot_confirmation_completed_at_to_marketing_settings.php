<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->timestamp('vk_bot_confirmation_completed_at')->nullable()->after('vk_confirmation_completed_at');
        });

        // Уже работающий бот подтверждён раньше. Иначе первый анонимный POST
        // после выкладки снова получит confirmation-код.
        DB::table('marketing_settings')
            ->whereNull('vk_bot_confirmation_completed_at')
            ->update(['vk_bot_confirmation_completed_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->dropColumn('vk_bot_confirmation_completed_at');
        });
    }
};
