<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * H8973 (S-H1): золотая страница /klub жёстко писала «3 пробных запроса» в двух
 * местах Blade (карточка «Чандалы» и строка сравнительной таблицы), а списывает
 * пробные «Спроси Сократа» по config('lesson_ai.trial_requests') — при смене
 * числа витрина и помощник разъехались бы. Оба места рендерятся из конфига:
 * видимое число при текущем значении (3) не меняется.
 */
final class KlubTrialRequestsFromConfigTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Живая витрина с 08-12-2026 — трёхплановая страница; ИИ-строки —
        // обещание включённой функции (H8803).
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.lesson_ai', true);
    }

    /** @return array<string, array{int}> */
    public static function trialCounts(): array
    {
        return [
            'текущее продовое 3' => [3],
            'другое значение 7' => [7],
        ];
    }

    #[DataProvider('trialCounts')]
    public function test_the_trial_count_is_rendered_from_the_config_at_both_places(int $count): void
    {
        config()->set('lesson_ai.trial_requests', $count);

        $html = $this->get('/klub')->assertOk()->getContent();
        $flat = (string) preg_replace('/\s+/u', ' ', $html);

        // Карточка «Чандалы» — та же цифра, что списывает «Спроси Сократа».
        $this->assertStringContainsString(
            $count.' пробных запроса к ИИ Сократу',
            $flat,
            'Карточка «Чандалы» не из config(\'lesson_ai.trial_requests\').'
        );

        // Строка сравнительной таблицы — первая ячейка из того же конфига.
        $this->assertMatchesRegularExpression(
            '/Пробные запросы к ИИ Сократу — один раз\s*<\/th>\s*<td[^>]*>\s*<span class="num">'.$count.'<\/span>/u',
            $html,
            'Ячейка «Пробные запросы» таблицы не из config(\'lesson_ai.trial_requests\').'
        );
    }

    public function test_no_hardcoded_three_remains_at_a_distinct_config_value(): void
    {
        config()->set('lesson_ai.trial_requests', 7);

        $html = $this->get('/klub')->assertOk()->getContent();

        $this->assertStringNotContainsString(
            '3 пробных запроса к ИИ Сократу',
            $html,
            'Карточка «Чандалы» держит захардкоженную тройку.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/Пробные запросы к ИИ Сократу — один раз\s*<\/th>\s*<td[^>]*>\s*<span class="num">3<\/span>/u',
            $html,
            'Ячейка «Пробные запросы» таблицы держит захардкоженную тройку.'
        );
    }
}
