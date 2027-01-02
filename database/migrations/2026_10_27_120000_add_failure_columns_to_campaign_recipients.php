<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email-кампании, доводка: получатель, которому письмо так и не ушло
 * (отписался/подавлен к моменту отправки, SMTP-ошибки исчерпали попытки),
 * получает `failed_at` + причину — иначе строка навсегда висит «в очереди»
 * и кампания не может перейти в `sent`. `sent_at` теперь ставится только
 * после фактической передачи письма SMTP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->timestamp('failed_at')->nullable()->after('sent_at');
            $table->string('failure_reason')->nullable()->after('failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn(['failed_at', 'failure_reason']);
        });
    }
};
