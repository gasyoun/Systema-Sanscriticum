<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ShopCourseResource;
use App\Models\Course;
use App\Models\User;
use App\Support\Plural;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class ShopCourseCardProjectionTest extends TestCase
{
    use RefreshDatabase;

    private const CARD_FIELDS = [
        'id', 'title', 'slug', 'description', 'lessons_count', 'hours_count', 'is_visible',
    ];

    public function test_card_paginator_reads_only_display_fields_without_changing_filters_or_rows(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        Storage::shouldReceive('disk')->never();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // Populate only synthetic fixtures, without the model's trial/exit-survey saving hooks.
        $courses = Course::withoutEvents(fn () => collect(range(1, 18))->mapWithKeys(fn (int $number): array => [
            $number => Course::factory()->create([
                'title' => sprintf('Синтетический курс %02d', $number),
                'slug' => sprintf('synthetic-shop-list-%02d', $number),
                'description' => 'Синтетическое описание курса '.$number,
                'teacher_notes' => str_repeat('Синтетическая заметка преподавателя. ', 300),
                'audience' => ['Синтетическая аудитория'],
                'outcomes' => ['Синтетический учебный результат'],
                'lessons_count' => $number,
                'hours_count' => $number + 1,
                'is_visible' => $number % 2 === 0,
            ]),
        ]));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $hydrated = [];
        Course::retrieved(function (Course $course) use (&$hydrated): void {
            $fields = array_keys($course->getAttributes());
            // The common admin navigation also has a separate id-only badge query.
            if (in_array('title', $fields, true)) {
                $hydrated[] = [$course->id, $fields];
            }
        });

        $cases = [
            'first page' => [[], range(1, 10)],
            'second page' => [['page' => 2], range(11, 18)],
            'visible filter' => [['tableFilters' => ['is_visible' => ['value' => '1']]], range(2, 18, 2)],
            'title search' => [['tableSearch' => 'Синтетический курс 07'], [7]],
            'empty search' => [['tableSearch' => 'Несуществующий синтетический курс'], []],
        ];
        foreach ($cases as $name => [$params, $numbers]) {
            $hydrated = [];
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get(ShopCourseResource::getUrl().($params ? '?'.http_build_query($params) : ''))->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }

            $cards = (new Crawler($response->getContent()))->filter('.fi-ta-record');
            $this->assertCount(count($numbers), $cards, $name);
            $cards->each(function (Crawler $card, int $index) use ($courses, $numbers): void {
                $course = $courses[$numbers[$index]];
                $this->assertStringContainsString($course->title, $card->text());
                $this->assertStringContainsString('/k/'.$course->slug, $card->text());
                $this->assertStringContainsString($course->description, $card->text());
                $this->assertStringContainsString($course->lessons_count.' '.Plural::ru($course->lessons_count, 'урок', 'урока', 'уроков'), $card->text());
                $this->assertStringContainsString($course->hours_count.' '.Plural::ru($course->hours_count, 'час', 'часа', 'часов'), $card->text());
                $this->assertStringNotContainsString('Синтетическая заметка преподавателя', $card->text());
                $this->assertContains(ShopCourseResource::getUrl('edit', ['record' => $course]), $card->filter('a[href]')->each(fn (Crawler $link): string => $link->attr('href')));
            });
            $this->assertSame(array_map(fn (int $number): int => $courses[$number]->id, $numbers), array_column($hydrated, 0), $name);
            foreach ($hydrated as [, $fields]) {
                $this->assertEqualsCanonicalizing(self::CARD_FIELDS, $fields, $name);
            }
            foreach ($queries as $query) {
                $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
            }
        }

        $this->assertSame(18, Course::count());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }
}
