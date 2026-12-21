<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicPreviewVkRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_vk_preview_uses_the_existing_vk_player(): void
    {
        Http::preventStrayRequests();
        $url = 'https://vkvideo.ru/video-1000001_2000001';
        $course = Course::factory()->create(['is_visible' => true]);
        $lesson = Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => null,
            'rutube_url' => null,
            'video_url' => $url,
        ]);

        $this->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertSee('<iframe src="'.route('student.recording.gate', [$course->slug, $lesson->id, 'vk']).'"', false)
            ->assertDontSee('<video src=', false)
            ->assertDontSee($url, false);
    }

    public function test_direct_video_preview_keeps_native_controls(): void
    {
        Http::preventStrayRequests();
        $url = 'https://example.test/preview.mp4';
        $course = Course::factory()->create(['is_visible' => true]);
        Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => null,
            'rutube_url' => null,
            'video_url' => $url,
        ]);

        $this->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertSee('<video src="'.$url.'" controls', false);
    }
}
