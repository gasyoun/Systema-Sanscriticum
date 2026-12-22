<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseMaterialResource;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CourseMaterialListReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_list_projects_linked_lesson_title_without_full_payload(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'library-read@example.test']);
        $course = Course::factory()->create(['title' => 'Синтетический курс', 'teacher_id' => $teacher->id]);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Синтетический урок', 'content_html' => '<p>'.str_repeat('x', 8192).'</p>']);
        foreach ([['Связанный материал', $lesson->id], ['Общий материал', null]] as [$title, $lessonId]) {
            CourseMaterial::create([
                'course_id' => $course->id,
                'lesson_id' => $lessonId,
                'title' => $title,
                'source_url' => 'https://example.test/fixture.pdf',
                'is_visible' => true,
            ]);
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->get(CourseMaterialResource::getUrl('index'))->assertOk()
                ->assertSeeText('Синтетический урок')
                ->assertSeeText('Связанный материал')
                ->assertSeeText('Общий материал')
                ->assertSeeText('весь курс');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $lessonQueries = collect($queries)->map(fn (array $row) => strtolower(str_replace(['"', chr(96)], '', $row['query'])))
            ->filter(fn (string $sql) => str_contains($sql, 'from lessons where lessons.id in'));
        $this->assertNotEmpty($lessonQueries->all());
        $this->assertTrue($lessonQueries->contains(fn (string $sql) => str_starts_with($sql, 'select lessons.id, lessons.title from lessons') || str_starts_with($sql, 'select id, title from lessons')));
        $this->assertFalse($lessonQueries->contains(fn (string $sql) => str_starts_with($sql, 'select * from lessons')));
    }
}
