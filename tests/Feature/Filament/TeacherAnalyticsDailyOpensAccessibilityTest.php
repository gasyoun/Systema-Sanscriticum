<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\TeacherAnalytics as TeacherAnalyticsPage;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonView;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TeacherAnalyticsDailyOpensAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_open_values_are_available_in_the_disclosure_table(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(now()->startOfDay()->addHours(12));
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'analytics@example.test']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $lessons = Lesson::factory()->count(3)->for($course)->create();
        $student = User::factory()->create();
        foreach ([0, 0, 3] as $i => $daysAgo) {
            LessonView::create([
                'user_id' => $student->id,
                'lesson_id' => $lessons[$i]->id,
                'course_id' => $course->id,
                'first_opened_at' => now()->subDays($daysAgo),
                'last_opened_at' => now(),
                'open_count' => 1,
                'is_completed' => false,
            ]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $response = $this->get(TeacherAnalyticsPage::getUrl())->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $disclosure = $xpath->query('//details[summary[normalize-space(.)="Точные значения по дням"]]');
        $this->assertSame(1, $disclosure->length);
        $rows = $xpath->query('.//tbody/tr', $disclosure->item(0));
        $this->assertSame(30, $rows->length);
        $expected = [];
        for ($daysAgo = 29; $daysAgo >= 0; $daysAgo--) {
            $expected[now()->subDays($daysAgo)->toDateString()] = match ($daysAgo) {
                0 => '2',
                3 => '1',
                default => '0',
            };
        }
        $actual = [];
        foreach ($rows as $row) {
            $date = trim($xpath->query('./th[@scope="row"]', $row)->item(0)->textContent);
            $count = trim($xpath->query('./td', $row)->item(0)->textContent);
            $actual[$date] = $count;
            $this->assertSame(1, $xpath->query('//*[@aria-hidden="true"]//*[@title="'.$date.': '.$count.'"]')->length);
        }
        $this->assertSame($expected, $actual);
    }
}
