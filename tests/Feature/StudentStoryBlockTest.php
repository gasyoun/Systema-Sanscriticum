<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StudentStoryBlockTest extends TestCase
{
    use RefreshDatabase;

    // Уникальный slug на каждый тест: PromoController кэширует страницу на 24ч по
    // ключу promo_page_{slug}, поэтому переиспользование slug'а между тестами отдало
    // бы закэшированную страницу предыдущего теста (как и в CourseStreamsBlockTest).
    private function landingWithStory(string $slug, array $story, array $extra = []): LandingPage
    {
        return LandingPage::create([
            'title' => 'Лендинг с историями',
            'slug' => $slug,
            'is_active' => true,
            'content' => [[
                'type' => 'student_story_block',
                'data' => array_merge([
                    'title' => 'Истории учеников',
                    'stories' => [$story],
                ], $extra),
            ]],
        ]);
    }

    /** @test */
    public function block_renders_full_story_narrative(): void
    {
        $landing = $this->landingWithStory('story-full', [
            'date' => '2026',
            'track' => 'с нуля',
            'name' => 'Анна',
            'city' => 'Казань',
            'hook' => 'пришла читать мантры, боялась, что поздно в 45',
            'path' => 'Деванагари давалось тяжело, куратор разбил на 8 блоков.',
            'result' => 'За 8 блоков читает Бхагавадгиту в оригинале',
            'not_for' => 'тем, кто не готов уделять 3 часа в неделю',
        ]);

        $response = $this->get('/'.$landing->slug);

        $response->assertOk();
        $response->assertSee('Истории учеников');
        $response->assertSee('Анна');
        $response->assertSee('Казань');
        $response->assertSee('с нуля');
        $response->assertSee('пришла читать мантры, боялась, что поздно в 45');
        $response->assertSee('За 8 блоков читает Бхагавадгиту в оригинале');
        // Анти-кейс-приём («кому не зайдёт») — ключевое отличие от reviews_block.
        $response->assertSee('Кому не зайдет:');
        $response->assertSee('тем, кто не готов уделять 3 часа в неделю');
    }

    /** @test */
    public function block_renders_without_optional_fields(): void
    {
        // Минимальная история (только имя + результат) не должна ронять страницу.
        $landing = $this->landingWithStory('story-minimal', [
            'name' => 'Иван',
            'result' => 'Сдал внутренний зачёт',
        ]);

        $response = $this->get('/'.$landing->slug);

        $response->assertOk();
        $response->assertSee('Иван');
        $response->assertSee('Сдал внутренний зачёт');
        // Анти-кейс-строка не выводится, если поле пустое.
        $response->assertDontSee('Кому не зайдет:');
    }

    /** @test */
    public function empty_stories_list_does_not_error(): void
    {
        $landing = LandingPage::create([
            'title' => 'Пустой блок историй',
            'slug' => 'empty-stories',
            'is_active' => true,
            'content' => [[
                'type' => 'student_story_block',
                'data' => ['title' => 'Истории учеников', 'stories' => []],
            ]],
        ]);

        $this->get('/'.$landing->slug)->assertOk();
    }

    public function test_story_avatar_media_is_loaded_once_without_changing_cards_or_fallbacks(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        Storage::disk('public')->put('media/fixture-story-a.svg', 'synthetic image fixture', 'public');
        Storage::disk('public')->put('media/fixture-story-b.svg', 'synthetic image fixture', 'public');

        $ids = [];
        foreach (['a', 'b'] as $suffix) {
            $ids[] = DB::table('media')->insertGetId([
                'disk' => 'public',
                'directory' => 'media',
                'visibility' => 'public',
                'name' => 'fixture-story-'.$suffix,
                'path' => 'media/fixture-story-'.$suffix.'.svg',
                'ext' => 'svg',
            ]);
        }
        [$id, $other] = $ids;
        $avatars = [
            $id, str_pad((string) $id, 4, '0', STR_PAD_LEFT),
            $id.'e0', $id.'.0', $other, $id + 0.5,
            999999, null, 'promo/legacy-avatar.svg', '',
        ];
        $landing = $this->landingWithStory('story-avatar-batch', [], [
            'stories' => array_map(
                fn ($avatar, $index) => ['name' => 'История '.$index, 'avatar' => $avatar],
                $avatars, array_keys($avatars),
            ),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('promo.show', $landing->slug))->assertOk();
            $mediaQueries = collect(DB::getQueryLog())->filter(
                fn ($entry): bool => preg_match('/\bfrom\s+media\b/i', str_replace(['"', chr(96)], '', $entry['query'])) === 1,
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $mediaQueries);

        $cards = (new Crawler($response->getContent()))->filter('#istorii article');
        $this->assertCount(count($avatars), $cards);

        $urlA = Storage::disk('public')->url('media/fixture-story-a.svg');
        $urlB = Storage::disk('public')->url('media/fixture-story-b.svg');
        $expectedUrls = [
            $urlA, $urlA, $urlA, $urlA, $urlB, null, null, null,
            Storage::url('promo/legacy-avatar.svg'), null,
        ];

        foreach ($expectedUrls as $index => $expected) {
            $card = $cards->eq($index);
            $this->assertSame('История '.$index, $card->filter('h3')->text());
            $image = $card->filter('img');
            $this->assertCount($expected === null ? 0 : 1, $image);
            if ($expected !== null) {
                $this->assertSame($expected, $image->attr('src'));
                $this->assertSame('История '.$index, $image->attr('alt'));
            } else {
                $this->assertSame('И', $card->filter('div.text-xl')->text());
            }
        }
    }
}
