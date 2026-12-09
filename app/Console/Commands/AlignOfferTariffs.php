<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Tariff;
use App\Services\Membership\ClubMembershipService;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * H8802 — строки тарифов Шикша/Арий против утверждённой сетки H8790.
 *
 * Зачем команда, а не ручная правка в Filament. Витрина /klub печатает цены из
 * конфига (`membership.offer_2026_12`), а чекаут берёт цену из строки тарифа и
 * сверяет её с той же сеткой (`ThreeTierOffer::guardCheckout`). Пока строки
 * расходятся, витрина обещает 6 000 ₽, а `/checkout/{id}` отвечает 409 —
 * кнопка есть, продажи нет. Ровно это и случилось на проде 09-12-2026:
 * 5039 = 5 700 ₽, 5040 = 20 400 ₽ против утверждённых 6 000 / 24 000 ₽.
 *
 * Команда ничего не решает про сетку: она только сравнивает и (по `--apply`)
 * записывает утверждённую цифру в ЦЕНУ существующей строки. Срок, тир, подпись
 * и `is_active` не трогаются, строки не создаются и не удаляются — для Ария
 * тарифов нет вовсе (MEMBERSHIP_TOP=OFF), и это правильно: их отсутствие
 * команда печатает как «НЕТ СТРОКИ», а не заводит продажу, которой не должно быть.
 *
 * Сухой прогон по умолчанию; `--check` — для крона/CI: код возврата 1 при
 * расхождении. Идемпотентна: второй прогон после `--apply` даёт 0 расхождений.
 *
 * Состояние держим ЛОКАЛЬНЫМ: Laravel кеширует экземпляр команды, поэтому
 * свойства-накопители переживают первый вызов и врут второму (на этом уже
 * пойманы два теста).
 */
final class AlignOfferTariffs extends Command
{
    protected $signature = 'membership:align-offer-tariffs
        {--apply : записать утверждённые цены в строки тарифов (без флага — только отчёт)}
        {--check : код возврата 1, если после прогона осталось расхождение}';

    protected $description = 'H8802: сверить цены тарифов Шикша/Арий с сеткой предложения offer_2026_12 (сухой прогон по умолчанию)';

    public function handle(ThreeTierOffer $offer, ClubMembershipService $service): int
    {
        if (! $offer->enabled()) {
            $this->error('features.membership_three_tier_offer ВЫКЛЮЧЕН: сетка предложения не действует, сверять нечего.');

            return self::FAILURE;
        }

        $course = $service->clubCourse();
        if (! $course instanceof Course) {
            $this->error('Нет курса-членства со slug «'.config('membership.club.course_slug').'» — весь клубный контур no-op.');

            return self::FAILURE;
        }

        /** @var list<array{row: list<string>, drift: ?array{tier: MembershipTier, months: int, current: float, approved: int}}> $rows */
        $rows = [];

        foreach (ThreeTierOffer::SOLD_TIERS as $code) {
            $tier = MembershipTier::from($code);

            foreach (ThreeTierOffer::TERMS as $months) {
                $approved = $offer->priceFor($tier, $months);
                if ($approved === null) {
                    continue;
                }

                $found = Tariff::query()
                    ->where('course_id', $course->id)
                    ->where('membership_tier', $tier)
                    ->where('membership_months', $months)
                    ->orderBy('id')
                    ->get();

                if ($found->isEmpty()) {
                    $rows[] = [
                        'row' => [$offer->label($tier), $months.' мес', '—', $this->money($approved), 'НЕТ СТРОКИ'],
                        'drift' => null,
                    ];

                    continue;
                }

                if ($found->count() > 1) {
                    $this->error('У «'.$offer->label($tier).'» на '.$months.' мес несколько строк: #'
                        .$found->pluck('id')->implode(', #').' — разбирает человек, команда не угадывает.');

                    return self::FAILURE;
                }

                /** @var Tariff $tariff */
                $tariff = $found->first();
                $current = (float) $tariff->price;
                $same = abs($current - $approved) < 0.01;

                $rows[] = [
                    'row' => [
                        $offer->label($tier),
                        $months.' мес',
                        $this->money($current),
                        $this->money($approved),
                        $same ? 'OK' : 'РАСХОЖДЕНИЕ',
                    ],
                    'drift' => $same ? null : ['tier' => $tier, 'months' => $months, 'current' => $current, 'approved' => $approved],
                ];
            }
        }

        $this->table(['тир', 'срок', 'цена в базе', 'утверждено', 'вердикт'], array_map(
            static fn (array $entry): array => $entry['row'],
            $rows,
        ));

        $drift = array_values(array_filter(array_map(
            static fn (array $entry): ?array => $entry['drift'],
            $rows,
        )));

        $missing = count(array_filter($rows, static fn (array $entry): bool => $entry['row'][4] === 'НЕТ СТРОКИ'));

        if ($drift === []) {
            $this->info('Сетка совпадает: проверено '.count($rows).' строк, расхождений нет'
                .($missing === 0 ? '.' : '; строк без тарифа: '.$missing.' (не создаются: продажа тира закрыта флагом).'));

            return self::SUCCESS;
        }

        if (! (bool) $this->option('apply')) {
            $this->warn('Сухой прогон: расхождений '.count($drift).'. Записать утверждённые цены: --apply');

            return (bool) $this->option('check') ? self::FAILURE : self::SUCCESS;
        }

        $this->write($course, $drift);

        foreach ($drift as $change) {
            $this->line(sprintf('  %s %d мес: %s → %s', $change['tier']->value, $change['months'],
                $this->money($change['current']), $this->money($change['approved'])));
        }

        $this->info('Записано строк: '.count($drift)
            .('. Проверить кнопки на /klub: /checkout/{id} должен отвечать 200, а не 409.'));

        return self::SUCCESS;
    }

    /**
     * @param  list<array{tier: MembershipTier, months: int, current: float, approved: int}>  $drift
     */
    private function write(Course $course, array $drift): void
    {
        DB::transaction(function () use ($course, $drift): void {
            foreach ($drift as $change) {
                $tariff = Tariff::query()
                    ->where('course_id', $course->id)
                    ->where('membership_tier', $change['tier'])
                    ->where('membership_months', $change['months'])
                    ->orderBy('id')
                    ->first();

                if (! $tariff instanceof Tariff) {
                    continue;
                }

                // Меняем ТОЛЬКО цену: подпись, срок, тир и активность остаются.
                $tariff->price = $change['approved'];
                $tariff->save();
            }
        });
    }

    private function money(float $value): string
    {
        return number_format($value, 0, '.', ' ').' ₽';
    }
}
