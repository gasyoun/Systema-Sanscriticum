<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_promises', function (Blueprint $table): void {
            // Откуда обещание: 'student_self_deferral' = студент сам нажал
            // «Отсрочить платёж» в кабинете; null = куратор/импорт/рассрочка.
            $table->string('source', 32)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('payment_promises', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
