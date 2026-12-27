<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Support\ConfirmedSeatCounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PriceBlockSeatCountTest extends TestCase
{
    use RefreshDatabase;

    public static function seatCounts(): array
    {
        $cases = [
            'empty group' => [0, 20, '20 из 20'],
            'full group' => [20, 20, '0 из 20'],
            'ordinary numeric strings' => ['12', '30', '18 из 30'],
            'integral decimals' => ['12.00', 30.0, '18 из 30'],
            'leading zeroes' => ['+00012', '030', '18 из 30'],
            'integral exponent notation' => ['1.2e1', '3E1', '18 из 30'],
            'exact negative exponent' => ['1200e-2', 30, '18 из 30'],
            'negative fractional occupied' => [-0.5, 20, null],
            'fractional occupied' => [11.5, 20, null],
            'greater fractional occupied' => [20.9, 20, null],
            'fractional total' => [12, '30.5', null],
            'fractional exponent' => ['1.23e1', 30, null],
            'small negative exponent' => ['1e-1', 20, null],
            'overflowing exponent' => [1, '1e100', null],
            'too large integer string' => [1, (string) PHP_INT_MAX.'0', null],
            'zero total' => [0, 0, null],
            'inconsistent integer counts' => [31, 30, null],
            'missing occupied' => [null, 30, null],
        ];
        if (PHP_INT_SIZE >= 8) {
            $cases['large exact decimal strings'] = ['9007199254740993', '9007199254740994', '1 из 9007199254740994'];
            $cases['large fractional decimal string'] = ['9007199254740993.5', '9007199254740994', null];
        }

        return $cases;
    }

    public function test_raw_count_inputs_do_not_require_lossy_or_unbounded_conversion(): void
    {
        $this->assertSame(12, ConfirmedSeatCounts::parse(12.0));
        $this->assertSame(0, ConfirmedSeatCounts::parse(-0.0));
        foreach ([INF, NAN, 1.0e20, '1e1000000000', true, [], '12/1'] as $value) {
            $this->assertNull(ConfirmedSeatCounts::parse($value));
        }
    }

    #[DataProvider('seatCounts')]
    public function test_only_real_integer_seat_counts_are_displayed(mixed $taken, mixed $total, ?string $expected): void
    {
        Http::preventStrayRequests();
        $landing = LandingPage::create([
            'title' => 'Тестовый лендинг',
            'slug' => 'fixture-confirmed-seats',
            'is_active' => true,
            'content' => [[
                'type' => 'price_block',
                'data' => [
                    'seats_taken' => $taken,
                    'seats_total' => $total,
                    'timer_end' => '2099-01-01 12:00:00',
                    'tariffs' => [[
                        'name' => 'Учебный тариф',
                        'price' => '12 000 ₽',
                        'features' => '<ul><li>Все занятия</li></ul>',
                        'button_text' => 'Выбрать участие',
                    ]],
                ],
            ]],
        ]);

        $response = $this->get('/'.$landing->slug)->assertOk();
        $block = (new Crawler($response->getContent()))->filter('#price');
        if ($expected === null) {
            $this->assertStringNotContainsString('Свободных мест:', $block->text());
            $this->assertCount(0, $block->filter('div[style^="width:"]'));
        } else {
            $this->assertStringContainsString('Свободных мест: '.$expected, $block->text());
            $this->assertCount(1, $block->filter('div[style^="width:"]'));
        }
        $this->assertStringContainsString('Текущая цена действует до', $block->text());
        $this->assertStringContainsString('1 января, 12:00', $block->text());
        $this->assertStringContainsString('Учебный тариф', $block->text());
        $this->assertStringContainsString('12 000 ₽', $block->text());
        $this->assertStringContainsString('Все занятия', $block->text());
        $button = $block->selectButton('Выбрать участие');
        $this->assertCount(1, $button);
        $response->assertSee("@click.prevent=\"\$dispatch('open-order-form')\"", false);
    }
}
