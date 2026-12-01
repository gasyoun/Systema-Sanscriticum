<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MembershipTier;
use App\Models\Tariff;
use Illuminate\Console\Command;

/**
 * Переименование титулов подписочных тарифов под лестницу v2 (ADR-0018 п.8).
 *
 * Зачем отдельная команда. `membership:activate-ladder-v2` только флипает
 * `is_active`, титул строки не трогает. После активации basic на витрине и в
 * чеке появлялся тариф «Базовый» за 1 000 ₽ — ровно то же имя, что у бесплатного
 * уровня. Имена уровней живут в конфиге, а титулы — в БД, и без этой команды
 * они расходятся навсегда.
 *
 * Правила:
 *  - меняется ТОЛЬКО подпись уровня в титуле; срок и цена не трогаются;
 *  - замена идёт по тиру строки, а не глобально: у top старый титул
 *    «Максимальный» стал бы «Премиумом» и без каскада на club, который как раз
 *    получил это имя новым;
 *  - титул, в котором не узнаётся ни старый, ни новый ярлык, печатается как
 *    «не распознан» и остаётся человеку — команда не сочиняет имена;
 *  - сухой прогон по умолчанию, запись только с --apply.
 */
class RenameLadderV2TariffTitles extends Command
{
    protected $signature = 'membership:rename-ladder-v2-tariff-titles {--apply : Записать новые титулы}';

    protected $description = 'Переименовать титулы тарифов подписок: basic → «Оптимальный», club → «Максимальный», top → «Премиум»';

    /** Тиры, у которых подпись меняется. Остальные (free/standard/professional) не трогаем. */
    private const TIERS = [
        MembershipTier::Basic,
        MembershipTier::Club,
        MembershipTier::Top,
    ];

    public function handle(): int
    {
        $new = (array) config('membership.ladder_v2.labels', []);
        $legacy = (array) config('membership.ladder_v2.legacy_labels', []);

        $renamed = 0;
        $unchanged = 0;
        $unrecognised = [];

        foreach (self::TIERS as $tier) {
            $newLabel = trim((string) ($new[$tier->value] ?? ''));
            $oldLabel = trim((string) ($legacy[$tier->value] ?? ''));

            if ($newLabel === '' || $oldLabel === '' || $newLabel === $oldLabel) {
                continue;
            }

            $tariffs = Tariff::query()
                ->where('membership_tier', $tier->value)
                ->orderBy('id')
                ->get();

            foreach ($tariffs as $tariff) {
                $title = (string) $tariff->title;

                // Идемпотентность: новый ярлык уже в титуле — делать нечего.
                if (mb_strpos($title, $newLabel) !== false) {
                    $unchanged++;

                    continue;
                }

                $pos = mb_strpos($title, $oldLabel);
                if ($pos === false) {
                    $unrecognised[] = "#{$tariff->id} [{$tier->value}] «{$title}»";
                    $unchanged++;

                    continue;
                }

                $renamedTitle = mb_substr($title, 0, $pos)
                    .$newLabel
                    .mb_substr($title, $pos + mb_strlen($oldLabel));

                $this->line("#{$tariff->id} [{$tier->value}] «{$title}» → «{$renamedTitle}»");

                if ($this->option('apply')) {
                    $tariff->forceFill(['title' => $renamedTitle])->save();
                }

                $renamed++;
            }
        }

        if ($unrecognised !== []) {
            $this->warn('Не распознан ярлык уровня (оставлены как есть):');
            foreach ($unrecognised as $line) {
                $this->line('  '.$line);
            }
        }

        $this->info(sprintf(
            '%s: переименовано %d, без изменений %d.',
            $this->option('apply') ? 'Готово' : 'Сухой прогон — повторите с --apply',
            $renamed,
            $unchanged,
        ));

        return self::SUCCESS;
    }
}
