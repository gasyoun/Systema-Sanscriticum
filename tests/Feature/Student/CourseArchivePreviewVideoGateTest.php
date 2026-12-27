<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\RecordingAccessDecision;
use App\Services\Membership\RecordingAccessPolicy;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpZip\ZipFile;
use Tests\TestCase;

class CourseArchivePreviewVideoGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        $this->app->useStoragePath(Storage::disk('local')->path('archive-output'));
    }

    public function test_hidden_preview_recording_url_stays_out_of_the_paid_archive(): void
    {
        [$course, $student, $preview, $paid] = $this->hiddenCourseWithPreview();

        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$preview->id.'/video/youtube')
            ->assertNotFound();
        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$paid->id.'/video/youtube')
            ->assertRedirect();

        $links = $this->videoLinks($student, $course);

        $this->assertStringNotContainsString('archPrev001', $links);
        $this->assertStringNotContainsString($preview->title, $links);
        $this->assertStringContainsString('archPaid001', $links);
        $this->assertStringContainsString($paid->title, $links);
    }

    public function test_visible_preview_and_hidden_free_recording_urls_stay_in_the_archive(): void
    {
        $visible = Course::factory()->create([
            'is_active' => true,
            'is_visible' => true,
            'slug' => 'archive-visible-preview',
        ]);
        $visibleGroup = Group::create(['name' => 'Видимый поток']);
        $visible->groups()->attach($visibleGroup->id);
        $visibleStudent = $this->enrolledStudent($visible, $visibleGroup);
        Lesson::factory()->create([
            'course_id' => $visible->id,
            'group_id' => $visibleGroup->id,
            'title' => 'Открытый пример',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => true,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/archOpen001',
        ]);

        $hidden = Course::factory()->create([
            'is_active' => true,
            'is_visible' => false,
            'slug' => 'archive-hidden-free',
        ]);
        $hiddenGroup = Group::create(['name' => 'Скрытый поток']);
        $hidden->groups()->attach($hiddenGroup->id);
        $hiddenStudent = $this->enrolledStudent($hidden, $hiddenGroup);
        Lesson::factory()->create([
            'course_id' => $hidden->id,
            'group_id' => $hiddenGroup->id,
            'title' => 'Бесплатная запись',
            'is_published' => true,
            'is_free' => true,
            'is_preview' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/archFree001',
        ]);

        $this->assertStringContainsString('archOpen001', $this->videoLinks($visibleStudent, $visible));
        $this->assertStringContainsString('archFree001', $this->videoLinks($hiddenStudent, $hidden));
    }

    public function test_warm_archive_drops_a_preview_url_after_the_course_is_hidden(): void
    {
        $course = Course::factory()->create([
            'title' => 'Видимый курс',
            'is_active' => true,
            'is_visible' => true,
            'slug' => 'archive-warm-preview',
        ]);
        $group = Group::create(['name' => 'Тёплый поток']);
        $course->groups()->attach($group->id);
        $student = $this->enrolledStudent($course, $group);
        $preview = Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Пример до скрытия',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => true,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/warmPrev001',
        ]);
        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Обычный урок',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/warmPaid001',
        ]);

        $this->assertStringContainsString('warmPrev001', $this->videoLinks($student, $course));

        $course->update(['is_visible' => false]);
        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$preview->id.'/video/youtube')
            ->assertNotFound();

        $links = $this->videoLinks($student, $course);
        $this->assertStringNotContainsString('warmPrev001', $links);
        $this->assertStringContainsString('warmPaid001', $links);

        $course->update(['is_visible' => true]);
        $this->assertStringContainsString('warmPrev001', $this->videoLinks($student, $course));
    }

    public function test_archive_does_not_serve_a_recording_url_under_a_refused_cache_key(): void
    {
        [$course, $student] = $this->visibleCourseWithPaidRecording();
        $state = (object) ['calls' => 0, 'force' => null];
        $this->app->instance(RecordingAccessPolicy::class, new class($state)
        {
            public function __construct(private object $state) {}

            public function decide(
                User $user,
                Course $course,
                Lesson $lesson,
                bool $hasLessonGrant = false,
                string $surface = 'web',
                bool $recordVerdict = true,
            ): RecordingAccessDecision {
                $this->state->calls++;
                $allowed = $this->state->force ?? $this->state->calls > 1;

                return new RecordingAccessDecision($allowed, $allowed, false, 'off', 'probe');
            }
        });

        $this->videoLinks($student, $course);

        $state->force = false;
        $refusedLinks = $this->videoLinks($student, $course);
        $this->assertStringNotContainsString('archFlip001', $refusedLinks);
    }

    public function test_archive_built_before_the_preview_gate_is_not_served(): void
    {
        [$course, $student] = $this->hiddenCourseWithPreview();

        $cacheKeys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$cacheKeys): void {
            if (str_starts_with($event->key, 'course_materials:')) {
                $cacheKeys[] = $event->key;
            }
        });

        $url = route('student.course.materials.download', $course->slug);
        $this->actingAs($student);
        $this->streamBytes($this->get($url)->assertOk());
        $this->assertCount(1, $cacheKeys);
        $this->assertStringStartsWith('course_materials:v7:', $cacheKeys[0]);

        $stale = Storage::disk('local')->path('stale-preview.zip');
        $zip = new ZipFile;
        $zip->addFromString('Ссылки на видео.txt', "YouTube: https://youtu.be/archPrev001\n");
        $zip->saveAsFile($stale);
        $zip->close();
        Cache::put(str_replace('course_materials:v7:', 'course_materials:v6:', $cacheKeys[0]), $stale, now()->addHour());
        Cache::forget($cacheKeys[0]);

        $links = $this->videoLinks($student, $course);
        $this->assertStringNotContainsString('archPrev001', $links);
        $this->assertStringContainsString('archPaid001', $links);
    }

    /**
     * @return array{0: Course, 1: User}
     */
    private function visibleCourseWithPaidRecording(): array
    {
        $course = Course::factory()->create([
            'title' => 'Курс с записью',
            'is_active' => true,
            'is_visible' => true,
            'slug' => 'archive-recording-flip',
        ]);
        $group = Group::create(['name' => 'Поток записи']);
        $course->groups()->attach($group->id);
        $student = $this->enrolledStudent($course, $group);
        Storage::disk('local')->put('lesson-materials/arch-flip.pdf', '%PDF-1.4 flip fixture');
        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Обычный урок',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/archFlip001',
            'attachments' => ['lesson-materials/arch-flip.pdf'],
        ]);

        return [$course, $student];
    }

    /**
     * @return array{0: Course, 1: User, 2: Lesson, 3: Lesson}
     */
    private function hiddenCourseWithPreview(): array
    {
        $course = Course::factory()->create([
            'title' => 'Скрытый курс',
            'is_active' => true,
            'is_visible' => false,
            'slug' => 'archive-hidden-preview',
        ]);
        $group = Group::create(['name' => 'Поток']);
        $course->groups()->attach($group->id);
        $student = $this->enrolledStudent($course, $group);
        $preview = Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Скрытый пример',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => true,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/archPrev001',
        ]);
        $paid = Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Обычный урок',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/archPaid001',
        ]);

        return [$course, $student, $preview, $paid];
    }

    private function enrolledStudent(Course $course, Group $group): User
    {
        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'group_id' => $group->id,
            'tariff' => 'full',
            'status' => 'paid',
            'is_conditional' => false,
        ]);

        return $student->fresh();
    }

    private function videoLinks(User $student, Course $course): string
    {
        $response = $this->actingAs($student)
            ->get(route('student.course.materials.download', $course->slug))
            ->assertOk();
        $zip = (new ZipFile)->openFromString($this->streamBytes($response));
        try {
            foreach ($zip->getListFiles() as $name) {
                if (str_ends_with($name, 'Ссылки на видео.txt')) {
                    return $zip->getEntryContents($name);
                }
            }
        } finally {
            $zip->close();
        }

        return '';
    }

    private function streamBytes(TestResponse $response): string
    {
        $level = ob_get_level();
        ob_start();
        ob_start();

        try {
            $response->baseResponse->sendContent();

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
