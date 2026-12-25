<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Токен персонального календарного фида — секрет в URL: фид отдаёт расписание
 * и ссылки на занятия. В дампе БД он больше не лежит открытым текстом.
 * Поиск идёт по SHA-256, чтобы уникальный индекс не зависел от длины шифра.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('feed_tokens', 'token_hash')) {
            Schema::table('feed_tokens', function (Blueprint $table) {
                $table->string('token_hash', 64)->nullable()->unique();
            });
        }

        $this->dropTokenUniqueIfPresent();

        Schema::table('feed_tokens', function (Blueprint $table) {
            $table->text('token')->change();
        });

        DB::table('feed_tokens')->orderBy('id')->each(function ($row): void {
            $value = $row->token ?? null;

            if (! is_string($value) || $value === '') {
                return;
            }

            if ($this->looksEncrypted($value)) {
                if ($row->token_hash === null || $row->token_hash === '') {
                    $plain = Crypt::decryptString($value);
                    DB::table('feed_tokens')->where('id', $row->id)->update([
                        'token_hash' => hash('sha256', $plain),
                    ]);
                }

                return;
            }

            DB::table('feed_tokens')->where('id', $row->id)->update([
                'token' => Crypt::encryptString($value),
                'token_hash' => hash('sha256', $value),
            ]);
        });
    }

    public function down(): void
    {
        DB::table('feed_tokens')->orderBy('id')->each(function ($row): void {
            $value = $row->token ?? null;

            if (! is_string($value) || $value === '' || ! $this->looksEncrypted($value)) {
                return;
            }

            DB::table('feed_tokens')->where('id', $row->id)->update([
                'token' => Crypt::decryptString($value),
            ]);
        });

        if (Schema::hasColumn('feed_tokens', 'token_hash')) {
            Schema::table('feed_tokens', function (Blueprint $table) {
                $table->dropUnique(['token_hash']);
                $table->dropColumn('token_hash');
            });
        }

        Schema::table('feed_tokens', function (Blueprint $table) {
            $table->string('token', 64)->change();
            $table->unique('token');
        });
    }

    private function dropTokenUniqueIfPresent(): void
    {
        try {
            Schema::table('feed_tokens', function (Blueprint $table) {
                $table->dropUnique(['token']);
            });
        } catch (Throwable) {
            // Индекс уже снят повторным прогоном.
        }
    }

    private function looksEncrypted(string $value): bool
    {
        $decoded = base64_decode($value, true);

        return $decoded !== false && str_starts_with($decoded, '{"iv":');
    }
};
