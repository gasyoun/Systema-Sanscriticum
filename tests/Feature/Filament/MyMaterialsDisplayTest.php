<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Course;
use App\Models\CourseMaterialSubmission;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MyMaterialsDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_page_lists_current_and_published_submission_statuses(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Notification::fake();

        $teacher = Teacher::factory()->create();
        $user = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $published = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Фикстура с публикацией']);
        $current = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Фикстура в работе']);
        $never = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Фикстура без заявки']);

        $this->submission($published, $user, CourseMaterialSubmission::STATUS_PUBLISHED);
        $this->submission($current, $user, CourseMaterialSubmission::STATUS_PUBLISHED);
        $this->submission($current, $user, CourseMaterialSubmission::STATUS_IN_PROGRESS);

        $res = $this->actingAs($user)->get('/admin/my-materials')->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$res->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new DOMXPath($dom);

        $states = [];
        foreach ($xpath->query('//tbody/tr') as $row) {
            $cells = array_map(
                static fn ($cell): string => trim((string) preg_replace('/\s+/u', ' ', $cell->textContent)),
                iterator_to_array($xpath->query('./td', $row)),
            );

            foreach ([$published, $current, $never] as $course) {
                if (in_array($course->title, $cells, true)) {
                    $states[$course->title] = array_values(array_intersect($cells, [
                        'Не подано', 'Принято', 'В работе', 'Опубликовано',
                    ]));
                }
            }
        }

        $this->assertSame(['Опубликовано'], $states[$published->title] ?? null);
        $this->assertSame(['В работе'], $states[$current->title] ?? null);
        $this->assertSame(['Не подано'], $states[$never->title] ?? null);
    }

    private function submission(Course $course, User $user, string $status): void
    {
        CourseMaterialSubmission::create([
            'course_id' => $course->id,
            'submitted_by_user_id' => $user->id,
            'status' => $status,
            'notes' => 'Синтетический материал.',
            'published_at' => $status === CourseMaterialSubmission::STATUS_PUBLISHED ? now()->subHour() : null,
        ]);
    }
}
