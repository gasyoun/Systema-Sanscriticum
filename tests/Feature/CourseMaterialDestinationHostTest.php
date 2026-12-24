<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseMaterialDestinationHostTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_shows_the_host_of_the_actual_link(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.course_library' => true]);
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::create(['name' => 'Библиотека тест']);
        $course->groups()->attach($group->id);
        $user = User::factory()->create();
        $user->groups()->attach($group->id);
        $create = fn (string $title, string $url) => CourseMaterial::create([
            'course_id' => $course->id,
            'title' => $title,
            'source_url' => $url,
            'is_visible' => true,
        ]);
        $manual = $create('Ручная ссылка', 'https://source.example/a.pdf');
        $manual->update(['download_url' => 'https://files.example/b.pdf']);
        $create('Исходная ссылка', 'https://source.example/c.pdf');

        $response = $this->actingAs($user)->get(route('student.course.library', $course->slug))->assertOk();
        $page = new Crawler($response->getContent());
        foreach ([
            'https://files.example/b.pdf' => 'files.example',
            'https://source.example/c.pdf' => 'source.example',
        ] as $url => $host) {
            $link = $page->filterXPath('//a[@href="'.$url.'"]');
            $this->assertCount(1, $link);
            $this->assertSame('_blank', $link->attr('target'));
            $this->assertStringContainsString('noopener', $link->attr('rel'));
            $this->assertSame($host, $link->filter('span.truncate')->text());
        }
    }
}
