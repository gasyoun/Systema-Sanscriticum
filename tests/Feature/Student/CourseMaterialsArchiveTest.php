<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpZip\ZipFile;
use Tests\TestCase;

class CourseMaterialsArchiveTest extends TestCase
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

    #[DataProvider('legacyVariants')]
    public function test_course_download_includes_standard_lesson_uploads(
        bool $withLegacyFile,
        bool $withOldCache = false,
    ): void {
        $course = Course::factory()->create(['title' => 'Материалы курса']);
        $group = Group::create(['name' => 'Группа для загрузки']);
        $course->groups()->attach($group->id);
        $student = $this->enrolledStudent($course, $group);

        $attachments = ['lesson-materials/current-001.pdf'];
        Storage::disk('local')->put($attachments[0], '%PDF-1.4 current synthetic fixture');
        if ($withLegacyFile) {
            $attachments[] = ['path' => 'lesson-materials/legacy-001.pdf'];
            Storage::disk('public')->put('lesson-materials/legacy-001.pdf', '%PDF-1.4 legacy synthetic fixture');
        }

        Lesson::factory()->create([
            'title' => 'Образец',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'attachments' => $attachments,
        ]);
        if ($withOldCache) {
            $oldPath = Storage::disk('local')->path('old-course.zip');
            $oldZip = new ZipFile;
            $oldZip->addFromString('legacy-001.pdf', '%PDF-1.4 legacy synthetic fixture');
            $oldZip->saveAsFile($oldPath);
            $oldZip->close();
            Cache::put('course_materials:'.$course->id.':'.hash('sha256', 'full'), $oldPath, now()->addHour());
        }

        $downloadUrl = route('student.course.materials.download', $course->slug);
        $this->actingAs($student)->get(route('student.course', $course->slug))
            ->assertOk()
            ->assertSee($downloadUrl, false);

        $response = $this->get($downloadUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/zip');

        $zip = (new ZipFile)->openFromString($this->streamBytes($response));
        try {
            $folder = 'Материалы курса/Урок 01 - Образец/';
            $this->assertTrue($zip->hasEntry($folder.'current-001.pdf'));
            $this->assertSame(
                '%PDF-1.4 current synthetic fixture',
                $zip->getEntryContents($folder.'current-001.pdf'),
            );
            if ($withLegacyFile) {
                $this->assertSame(
                    '%PDF-1.4 legacy synthetic fixture',
                    $zip->getEntryContents($folder.'legacy-001.pdf'),
                );
            }
        } finally {
            $zip->close();
        }
    }

    public function test_two_enrolled_groups_each_receive_their_own_archive(): void
    {
        config(['features.grant_chosen_group' => true]);

        $course = Course::factory()->create();
        $members = [];
        foreach (['first', 'second'] as $name) {
            $group = Group::create(['name' => $name]);
            $course->groups()->attach($group->id);
            $file = 'lesson-materials/'.$name.'.pdf';
            Storage::disk('local')->put($file, '%PDF-1.4 '.$name.' group fixture');

            Lesson::factory()->create([
                'course_id' => $course->id,
                'group_id' => $group->id,
                'attachments' => [$file],
            ]);
            $members[] = [$this->enrolledStudent($course, $group), basename($file)];
        }

        foreach ($members as [$student, $expected]) {
            $response = $this->actingAs($student)
                ->get(route('student.course.materials.download', $course->slug))
                ->assertOk();
            $zip = (new ZipFile)->openFromString($this->streamBytes($response));
            try {
                $this->assertSame([$expected], array_map('basename', $zip->getListFiles()));
            } finally {
                $zip->close();
            }
        }
    }

    public function test_other_group_public_files_and_video_links_stay_out_of_the_archive(): void
    {
        $course = Course::factory()->create(['title' => 'Два потока']);
        $own = Group::create(['name' => 'own']);
        $other = Group::create(['name' => 'other']);
        $course->groups()->attach([$own->id, $other->id]);
        // Default grantAccess joins every group of a multi-group course.
        // Keep this student on the chosen stream only, matching canWatch.
        $student = User::factory()->create();
        $student->groups()->attach($own->id);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'group_id' => $own->id,
            'tariff' => 'full',
            'status' => 'paid',
            'is_conditional' => false,
        ]));
        $this->assertSame([(int) $own->id], $student->groups()->pluck('groups.id')->map(fn ($id) => (int) $id)->all());

        Storage::disk('public')->put('legacy/own.pdf', '%PDF-1.4 own public');
        Storage::disk('public')->put('legacy/other.pdf', '%PDF-1.4 other public');

        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $own->id,
            'title' => 'Свой урок',
            'attachments' => ['legacy/own.pdf'],
            'youtube_url' => 'https://www.youtube.com/watch?v=ownvideo123',
        ]);
        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $other->id,
            'title' => 'Чужой урок',
            'attachments' => ['legacy/other.pdf'],
            'youtube_url' => 'https://www.youtube.com/watch?v=othervideo12',
        ]);

        $response = $this->actingAs($student)
            ->get(route('student.course.materials.download', $course->slug))
            ->assertOk();
        $zip = (new ZipFile)->openFromString($this->streamBytes($response));
        try {
            $names = $zip->getListFiles();
            $this->assertTrue(collect($names)->contains(fn ($name) => str_ends_with($name, 'own.pdf')));
            $this->assertFalse(collect($names)->contains(fn ($name) => str_ends_with($name, 'other.pdf')));
            $links = '';
            foreach ($names as $name) {
                if (str_ends_with($name, 'Ссылки на видео.txt')) {
                    $links = $zip->getEntryContents($name);
                }
            }
            $this->assertStringContainsString('ownvideo123', $links);
            $this->assertStringNotContainsString('othervideo12', $links);
            $this->assertStringNotContainsString('Чужой урок', $links);
        } finally {
            $zip->close();
        }
    }

    public function test_reserved_files_are_never_in_generic_zip_including_previous_cache(): void
    {
        $course = Course::factory()->create(['title' => 'Test']);
        $group = Group::create(['name' => 'Archive test']);
        $course->groups()->attach($group);
        $student = $this->enrolledStudent($course, $group);
        $safe = 'lesson-materials/ordinary.pdf';
        $reserved = 'lesson-materials/buhler-xxxii-paid-shiksha-supplement.pdf';
        $staged = 'private-cabinet-staging/buhler-xxxii/conditions.pdf';
        $other = 'paid-supplements/buhler-xxxii/ready-v1';
        Storage::disk('local')->put($safe, 'ORDINARY');
        foreach ([$reserved, $staged, $other] as $path) {
            foreach (['local', 'public'] as $disk) {
                Storage::disk($disk)->put($path, 'NOT_FOR_ZIP');
            }
        }
        $lesson = Lesson::factory()->create([
            'title' => 'Lesson', 'course_id' => $course->id, 'group_id' => $group->id,
            'attachments' => [$safe, ['path' => $reserved], $staged, $other],
        ]);
        $oldPath = Storage::disk('local')->path('pre-fence.zip');
        $old = new ZipFile;
        $old->addFromString('old-reserved-file.pdf', 'NOT_FOR_ZIP');
        $old->saveAsFile($oldPath);
        $old->close();
        foreach ([[$safe => true, $reserved => true], [$safe => true]] as $knownPaths) {
            $scope = hash('sha256', serialize([['full'], [$lesson->id => $knownPaths]]));
            Cache::put('course_materials:v2:'.$course->id.':'.$scope, $oldPath, now()->addHour());
        }
        $response = $this->actingAs($student)->get(route('student.course.materials.download', $course->slug))->assertOk();
        $zip = (new ZipFile)->openFromString($this->streamBytes($response));
        try {
            $this->assertSame('ORDINARY', $zip->getEntryContents('Test/Урок 01 - Lesson/ordinary.pdf'));
            foreach (['old-reserved-file.pdf', 'Test/Урок 01 - Lesson/'.basename($reserved), 'Test/Урок 01 - Lesson/conditions.pdf', 'Test/Урок 01 - Lesson/ready-v1'] as $entry) {
                $this->assertFalse($zip->hasEntry($entry), $entry);
            }
        } finally {
            $zip->close();
        }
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

        $this->assertSame([(int) $group->id], $student->groups()->pluck('groups.id')->map(fn ($id) => (int) $id)->all());

        return $student;
    }

    public static function legacyVariants(): iterable
    {
        yield 'only standard uploads' => [false];
        yield 'standard and legacy attachments' => [true];
        yield 'standard and legacy attachments with an old cached archive' => [true, true];
    }

    private function streamBytes(TestResponse $response): string
    {
        $level = ob_get_level();
        ob_start();
        // The download callback clears the active buffer before streaming.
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
