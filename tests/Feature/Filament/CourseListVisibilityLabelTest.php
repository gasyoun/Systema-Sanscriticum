<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseResource;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseListVisibilityLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_list_distinguishes_website_visibility_and_cabinet_activity(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'course-visibility@example.test']);
        foreach ([
            ['title' => 'Ведическая фонетика', 'is_visible' => false, 'is_active' => true],
            ['title' => 'Классический синтаксис', 'is_visible' => true, 'is_active' => false],
        ] as $fixture) {
            Course::factory()->create(['teacher_id' => $teacher->id] + $fixture);
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));

        $response = $this->get(CourseResource::getUrl('index'))->assertOk()
            ->assertSeeText('Ведическая фонетика')
            ->assertSeeText('Классический синтаксис');
        $page = new Crawler($response->getContent());
        $headers = $page->filter('thead th')->each(fn (Crawler $header): string => $header->text());

        $this->assertContains('Показывать на сайте', $headers);
        $this->assertContains('Активен в ЛК', $headers);
        $this->assertNotContains('Активен', $headers);
    }
}
