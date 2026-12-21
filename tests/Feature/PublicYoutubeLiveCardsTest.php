<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublicYoutubeLiveCardsTest extends TestCase
{
    use RefreshDatabase;

    private const SHARE_URL = 'https://youtube.com/live/StreamId123';

    public function test_a_selected_free_livestream_recording_is_listed_on_both_public_pages(): void
    {
        $lesson = $this->publicLesson();
        $this->get('/')->assertOk()->assertSeeText($lesson->title);

        $this->get(route('shop.materials'))->assertOk()
            ->assertSeeText($lesson->title)
            ->assertSee('href="'.self::SHARE_URL.'"', false);
    }

    public function test_youtube_remains_a_choice_when_the_open_lesson_also_has_a_rutube_mirror(): void
    {
        $lesson = $this->publicLesson('https://rutube.ru/video/0123456789abcdef0123456789abcdef/');
        $this->get('/')->assertOk()->assertSeeText($lesson->title)
            ->assertSee('StreamId123?autoplay=1', false)
            ->assertSee('0123456789abcdef0123456789abcdef', false);
    }

    private function publicLesson(?string $mirror = null): Lesson
    {
        Http::preventStrayRequests();
        Queue::fake();

        return Lesson::factory()->for(Course::factory())->free()->create([
            'title' => 'Тестовая запись открытого эфира',
            'show_on_main' => true,
            'youtube_url' => self::SHARE_URL,
            'rutube_url' => $mirror,
        ]);
    }
}
