<?php

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\StudentDiscount;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Membership\PrivateArchiveEligibility;
use App\Support\ProductLadderAnchors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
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

    public function test_live_block_benchmark_describes_the_linked_live_catalog(): void
    {
        Http::fake(fn () => Http::response([], 503));
        Http::preventStrayRequests();

        $live = Course::factory()->live()->create(['title' => 'Синтетический живой курс']);
        $recorded = Course::factory()->create([
            'format' => 'recorded',
            'title' => 'Синтетический курс в записи',
        ]);
        $enrolling = Course::factory()->create([
            'format' => 'enrolling',
            'title' => 'Синтетический курс в наборе',
        ]);

        Tariff::factory()->for($live)->block(1)->create(['price' => 500, 'block_half' => 1]);
        Tariff::factory()->for($live)->block(1)->create(['price' => 300, 'is_active' => false]);
        Tariff::factory()->for($recorded)->block(1)->create(['price' => 900]);
        Tariff::factory()->for($enrolling)->block(1)->create(['price' => 1600]);

        $withoutWholeBlock = new Crawler($this->get('/online')->assertOk()->getContent());
        $this->assertStringNotContainsString('₽ за блок', $withoutWholeBlock->filter('#ceny')->text());
        $this->assertNull($this->liveBlockOffer($withoutWholeBlock));

        Tariff::factory()->for($live)->block(1)->create(['price' => 4800]);

        $page = new Crawler($this->get('/online')->assertOk()->getContent());
        $ladder = $page->filter('#ceny');
        $this->assertStringContainsString('от 4 800 ₽ за блок', $ladder->text());
        $this->assertStringContainsString('от 900 ₽ за курс', $ladder->text());
        $href = $ladder->selectLink('Живые курсы')->attr('href');
        $this->assertSame(route('shop.index.facets', ['facets' => 'format/live']), $href);
        $offer = $this->liveBlockOffer($page);
        $this->assertSame('4800.00', $offer['lowPrice'] ?? null);
        $this->assertSame($href, $offer['url'] ?? null);

        $this->get($href)->assertOk()
            ->assertSeeText($live->title)
            ->assertSeeText('/ полблока')
            ->assertDontSeeText($recorded->title)
            ->assertDontSeeText($enrolling->title);
        Http::assertNothingSent();
    }

    /** @return array<string, mixed>|null */
    private function liveBlockOffer(Crawler $page): ?array
    {
        $catalog = collect($page->filter('script[type="application/ld+json"]')->each(
            fn (Crawler $script) => json_decode($script->text(), true),
        ))->firstWhere('@type', 'OfferCatalog');

        return collect($catalog['itemListElement'] ?? [])->firstWhere(
            'name', 'Живой курс санскрита — оплата по блокам',
        );
    }

    public function test_free_recorded_course_is_a_real_price_in_html_and_schema(): void
    {
        Http::preventStrayRequests();
        $recorded = Course::factory()->create(['format' => 'recorded']);
        Tariff::factory()->for($recorded)->create(['type' => 'full', 'price' => 0, 'is_active' => true]);

        $page = new Crawler($this->get(route('shop.index'))->assertOk()->getContent());
        $this->assertStringContainsString('от 0 ₽ за курс', $page->filter('#ceny')->text());

        $catalog = collect($page->filter('script[type="application/ld+json"]')->each(
            fn (Crawler $script) => json_decode($script->text(), true),
        ))->firstWhere('@type', 'OfferCatalog');
        $offer = collect($catalog['itemListElement'] ?? [])->firstWhere('name', 'Курс санскрита в записи');
        $this->assertSame('0.00', $offer['lowPrice'] ?? null);
        Http::assertNothingSent();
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

    public function test_batched_ladder_anchors_keep_the_original_independent_minima(): void
    {
        Http::preventStrayRequests();
        config()->set('features.membership_private_archives', true);
        config()->set('membership.private_archives.archives', [
            'synthetic' => ['offer_course_slug' => 'fixture-private-ladder'],
        ]);

        $live = Course::factory()->live()->create(['slug' => 'fixture-live-ladder']);
        $recorded = Course::factory()->create(['format' => 'recorded']);
        $enrolling = Course::factory()->create(['format' => 'enrolling']);
        $hidden = Course::factory()->live()->hidden()->create();
        $private = Course::factory()->create([
            'slug' => 'fixture-private-ladder',
            'format' => 'recorded',
        ]);

        Tariff::factory()->for($live)->block(1)->create(['price' => 4500.25]);
        Tariff::factory()->for($live)->block(1)->create(['price' => 100, 'block_half' => 1]);
        Tariff::factory()->for($live)->create(['type' => 'full', 'price' => 21000.75]);
        Tariff::factory()->for($live)->create(['type' => 'full', 'price' => 1, 'is_active' => false]);

        $recordedFull = Tariff::factory()->for($recorded)->create(['type' => 'full', 'price' => 1900.50]);
        Tariff::factory()->for($recorded)->block(1)->create(['price' => 5000]);
        Tariff::factory()->for($recorded)->block(1)->create(['price' => 1800.25, 'block_half' => 1]);

        Tariff::factory()->for($enrolling)->create(['type' => 'full', 'price' => 900]);
        Tariff::factory()->for($enrolling)->block(1)->create(['price' => 4700]);

        Tariff::factory()->for($hidden)->create(['type' => 'full', 'price' => 1]);
        Tariff::factory()->for($hidden)->block(1)->create(['price' => 1]);

        Tariff::factory()->for($private)->create(['type' => 'full', 'price' => 0.10]);
        Tariff::factory()->for($private)->block(1)->create(['price' => 0.10]);

        Lesson::factory()->for($live)->create([
            'is_preview' => true,
            'is_published' => true,
        ]);

        $anchors = $this->assertLadderAnchorQueryParity();
        $this->assertSame(4500.25, (float) $anchors['minBlockPrice']);
        // Recorded minimum intentionally includes half-block offers; only the
        // specific whole-block benchmark excludes halves.
        $this->assertSame(1800.25, (float) $anchors['minRecordedPrice']);
        $this->assertSame(21000.75, (float) $anchors['minLiveFullPrice']);
        $this->assertSame($live->id, $anchors['freePreviewCourse']->id);
        $this->assertSame(route('shop.course.preview', $live->slug), $anchors['freeUrl']);
        $this->assertSame(route('shop.index'), $anchors['catalogUrl']);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('от 4 500 ₽ за блок')
            ->assertSee('от 1 800 ₽ за курс')
            ->assertSee('от 21 001 ₽')
            ->assertSee('"lowPrice":"4500.25"', false)
            ->assertSee('"lowPrice":"1800.25"', false)
            ->assertSee('"lowPrice":"21000.75"', false);

        // Only synthetic fixture configuration changes. The scope itself is
        // not changed, so disabling the feature retains the old minima.
        config()->set('features.membership_private_archives', false);
        $legacy = $this->assertLadderAnchorQueryParity();
        $this->assertSame(0.10, (float) $legacy['minBlockPrice']);
        $this->assertSame(0.10, (float) $legacy['minRecordedPrice']);
        $this->assertSame(21000.75, (float) $legacy['minLiveFullPrice']);

        config()->set('features.membership_private_archives', true);
        $recordedFull->update(['price' => 0]);
        $zero = $this->assertLadderAnchorQueryParity();
        $this->assertNotNull($zero['minRecordedPrice']);
        $this->assertSame(0.0, (float) $zero['minRecordedPrice']);
        $this->assertSame(4500.25, (float) $zero['minBlockPrice']);

        Tariff::query()->update(['is_active' => false]);
        $empty = $this->assertLadderAnchorQueryParity();
        $this->assertNull($empty['minBlockPrice']);
        $this->assertNull($empty['minRecordedPrice']);
        $this->assertNull($empty['minLiveFullPrice']);
        $this->assertSame($live->id, $empty['freePreviewCourse']->id);
    }

    /** @return array<string, mixed> */
    private function assertLadderAnchorQueryParity(): array
    {
        $base = fn () => Tariff::query()
            ->where('is_active', true);

        $reference = [
            'minBlockPrice' => $base()
                ->where('type', 'block')
                ->whereNull('block_half')
                ->whereHas('course', fn ($query) => PrivateArchiveEligibility::scopePublic($query->where('is_visible', true)))
                ->min('price'),
            'minLiveBlockPrice' => $base()
                ->where('type', 'block')
                ->whereNull('block_half')
                ->whereHas('course', fn ($query) => PrivateArchiveEligibility::scopePublic($query->where('is_visible', true))
                    ->withOwnCatalogCard()->where('format', 'live'))
                ->min('price'),
            'minRecordedPrice' => $base()
                ->whereHas('course', fn ($query) => PrivateArchiveEligibility::scopePublic($query->where('is_visible', true))->where('format', 'recorded'))
                ->min('price'),
            'minLiveFullPrice' => $base()
                ->where('type', 'full')
                ->whereHas('course', fn ($query) => PrivateArchiveEligibility::scopePublic($query->where('is_visible', true))->where('format', 'live'))
                ->min('price'),
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = ProductLadderAnchors::resolve();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        foreach ($reference as $key => $expected) {
            $this->assertSame($expected, $result[$key], $key);
        }
        $this->assertCount(2, $queries);
        $this->assertCount(1, array_filter(
            $queries,
            fn (array $query): bool => preg_match('/\\bfrom\\s+[`"]?tariffs[`"]?\\b/i', $query['query']) === 1,
        ));

        return $result;
    }
}
