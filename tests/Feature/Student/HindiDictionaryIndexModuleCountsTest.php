<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Category;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Services\HindiKostinaDictionary;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use ReflectionProperty;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class HindiDictionaryIndexModuleCountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_counts_only_the_words_available_in_each_dictionary_module(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config([
            'features.hindi_dictionary_drills' => false,
            'features.hindi_programme_playlist' => false,
            'features.cabinet_hybrid' => false,
        ]);

        $category = Category::factory()->create(['name' => 'Учебный хинди', 'slug' => 'hindi']);
        $course = Course::factory()->create(['title' => 'Проверочный курс хинди', 'slug' => 'fixture-hindi-dictionary']);
        $course->categories()->attach($category->id);
        Lesson::factory()->for($course)->create(['sort_order' => 1, 'is_published' => true]);
        $user = User::factory()->create(['role' => Roles::SUPER_ADMIN]);

        $payload = [
            'per_module' => ['M1' => 4, 'M2' => 1, 'M3' => 1],
            'entries' => [
                ['id' => 'm1-book', 'module' => 'M1', 'hindi' => ' किताब ', 'ru' => ' книга ', 'page' => 7],
                ['id' => 'm1-water', 'module' => 'M1', 'hindi' => 'पानी', 'ru' => 'вода', 'examples' => [['not-text']]],
                ['id' => 'm1-bad-pair', 'module' => 'M1', 'hindi' => ['not-a-word'], 'ru' => 'учебный пример'],
                ['id' => 'm1-blank', 'module' => 'M1', 'hindi' => 'फल', 'ru' => ' '],
                ['id' => ['not-an-id'], 'module' => 'M2', 'hindi' => 'घर', 'ru' => 'дом'],
                ['id' => 'm3-town', 'module' => 'M3', 'hindi' => 'शहर', 'ru' => 'город'],
            ],
        ];
        $dictionary = new HindiKostinaDictionary;
        (new ReflectionProperty(HindiKostinaDictionary::class, 'payload'))->setValue($dictionary, $payload);
        (new ReflectionProperty(HindiKostinaDictionary::class, 'source'))->setValue(
            $dictionary, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
        $this->app->instance(HindiKostinaDictionary::class, $dictionary);
        $this->assertSame(['m1-book', 'm1-water'], array_column($dictionary->entriesFor('M1'), 'id'));
        $this->assertSame([], $dictionary->entriesFor('M2'));
        $this->assertSame(['m3-town'], array_column($dictionary->entriesFor('M3'), 'id'));

        $response = $this->actingAs($user)->get(route('student.programme.hindi.vocab'))->assertOk();
        $page = new Crawler($response->getContent());
        $cards = $page->filter('a[data-testid="hindi-kostina-dict-module"]');
        $expectedCards = [];
        foreach (HindiKostinaDictionary::MODULES as $i => $module) {
            $number = $i + 1;
            $part = $number <= 6 ? 1 : 2;
            $expectedCards[] = [
                $module,
                route('student.programme.hindi.vocab.show', $module),
                "{$module} · Часть {$part} · модуль {$number}",
            ];
        }
        $this->assertSame($expectedCards, $cards->each(fn (Crawler $card): array => [
            $card->attr('data-module'),
            $card->attr('href'),
            $card->filter('.text-gray-900')->text(),
        ]));
        $actual = [];
        foreach (['M1', 'M2', 'M3', 'M12'] as $module) {
            $card = $cards->filter('[data-module="'.$module.'"]');
            $this->assertCount(1, $card);
            $this->assertSame(route('student.programme.hindi.vocab.show', $module), $card->attr('href'));
            $actual[$module] = $card->filter('.text-gray-500')->text();
        }
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertSame(['M1' => '2 слова', 'M2' => '0 слов', 'M3' => '1 слово', 'M12' => '0 слов'], $actual);
    }
}
