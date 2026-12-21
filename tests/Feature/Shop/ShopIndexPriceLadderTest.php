<?php

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\StudentDiscount;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * H1293 — лесенка цен с позиционированием на витрине /online: секция #ceny
 * с честными «от N ₽» из ProductLadderAnchors (включая новый якорь
 * «живой курс целиком») и JSON-LD OfferCatalog. Цены никогда не хардкодятся:
 * нет тарифов — нет чисел и нет schema-ноды, секция при этом остаётся.
 */
class ShopIndexPriceLadderTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function index_renders_price_ladder_narrative_section(): void
    {
        $this->get('/online')
            ->assertOk()
            ->assertSee('data-analytics="price-ladder-narrative"', false)
            ->assertSee('id="ceny"', false)
            ->assertSee('Сколько стоит обучение')
            ->assertSee('Как устроены цены');
    }

    /** @test */
    public function ladder_shows_honest_min_prices_from_active_tariffs(): void
    {
        $live = Course::factory()->live()->create();
        Tariff::factory()->for($live)->create(['type' => 'block', 'price' => 4500, 'is_active' => true]);
        Tariff::factory()->for($live)->create(['type' => 'full', 'price' => 21000, 'is_active' => true]);

        $recorded = Course::factory()->create(['format' => 'recorded']);
        Tariff::factory()->for($recorded)->create(['type' => 'full', 'price' => 1900, 'is_active' => true]);

        $this->get('/online')
            ->assertOk()
            ->assertSee('от 1 900 ₽ за курс')
            ->assertSee('от 4 500 ₽ за блок')
            ->assertSee('от 21 000 ₽')
            ->assertSee('OfferCatalog');
    }

    /** @test */
    public function the_catalog_card_labels_a_bundle_by_its_blocks(): void
    {
        $live = Course::factory()->live()->create();
        Tariff::factory()->for($live)->create(['type' => 'block', 'block_number' => 5, 'price' => 8000]);
        Tariff::factory()->for($live)->create([
            'type' => 'bundle',
            'start_block' => 5,
            'end_block' => 7,
            'price' => 24000,
        ]);

        $this->get('/online')
            ->assertOk()
            ->assertSeeInOrder(['Блоки 5–7', '24 000 ₽', '8 000']);
    }

    public function test_whole_block_benchmark_ignores_cheaper_half_blocks_in_html_and_schema(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->live()->create();
        Tariff::factory()->for($course)->block(1)->create(['price' => 8000]);
        Tariff::factory()->for($course)->block(1)->create(['price' => 3500, 'block_half' => 1]);
        Tariff::factory()->for($course)->block(1)->create(['price' => 3500, 'block_half' => 2]);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('от 8 000 ₽ за блок')
            ->assertDontSee('от 3 500 ₽ за блок')
            ->assertSee('"lowPrice":"8000.00"', false)
            ->assertDontSee('"lowPrice":"3500.00"', false);

        $this->get(route('shop.start'))
            ->assertOk()
            ->assertSee('от 8 000 ₽/блок')
            ->assertDontSee('от 3 500 ₽/блок');
    }

    public function test_half_only_offers_do_not_supply_a_whole_block_benchmark(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->live()->create();
        Tariff::factory()->for($course)->block(1)->create(['price' => 3500, 'block_half' => 1]);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSeeInOrder(['3 500 ₽', '/ полблока'])
            ->assertDontSee('от 3 500 ₽ за блок')
            ->assertDontSee('OfferCatalog');
    }

    public function test_catalog_card_labels_a_discounted_half_block_without_changing_its_amount(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->live()->create();
        $student = User::factory()->create();
        Tariff::factory()->for($course)->block(1)->create(['price' => 8000]);
        Tariff::factory()->for($course)->block(1)->create(['price' => 3500, 'block_half' => 1]);
        StudentDiscount::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'type' => StudentDiscount::TYPE_FIXED,
            'value' => 500,
            'is_active' => true,
        ]);

        $this->actingAs($student)->get(route('shop.index'))
            ->assertOk()
            ->assertSeeInOrder(['3 000 ₽', '/ полблока']);
    }

    /** @test */
    public function without_tariffs_section_degrades_without_invented_numbers(): void
    {
        $this->get('/online')
            ->assertOk()
            ->assertSee('data-analytics="price-ladder-narrative"', false)
            ->assertDontSee('OfferCatalog')
            ->assertDontSee('за блок');
    }
}
