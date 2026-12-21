<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class YoutubeLiveRecordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_recorded_livestream_opens_in_the_student_player(): void
    {
        Queue::fake();
        Http::preventStrayRequests();

        $course = Course::factory()->create();
        $lesson = Lesson::factory()->for($course)->free()->create([
            'youtube_url' => 'https://youtube.com/live/StreamId123?si=share',
        ]);

        $page = $this->actingAs(User::factory()->create())
            ->get(route('student.lesson', [$course->slug, $lesson->id]));
        $page->assertOk()->assertViewIs('student.lesson');
        $player = (new Crawler($page->getContent()))->filter('iframe#youtube-player');
        $this->assertCount(1, $player);
        $this->assertSame(route('student.recording.gate', [$course->slug, $lesson->id, 'youtube']), $player->attr('src'));
        $this->get($player->attr('src'))
            ->assertRedirect('https://www.youtube-nocookie.com/embed/StreamId123?enablejsapi=1&rel=0');
    }
}
