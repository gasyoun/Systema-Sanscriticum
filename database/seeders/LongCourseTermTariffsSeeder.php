<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Membership\LongCourseTermCatalog;
use Illuminate\Database\Seeder;

/**
 * Idempotently creates/activates quarterly (−5%) and annual (−15%) tariffs
 * on the 5 long courses and writes ceil EUR paylist prices (H8796).
 */
final class LongCourseTermTariffsSeeder extends Seeder
{
    public function run(LongCourseTermCatalog $catalog): void
    {
        $catalog->ensureAll(apply: true);
    }
}
