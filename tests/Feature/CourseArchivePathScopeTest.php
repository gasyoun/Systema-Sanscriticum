<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpZip\ZipFile;
use Tests\TestCase;

final class CourseArchivePathScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_archive_omits_listed_transcript_and_student_homework_paths(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $course = Course::factory()->create(['title' => 'Archive scope', 'is_active' => true]);
        $group = Group::create(['name' => 'Archive scope']);
        $course->groups()->attach($group->id);

        Storage::disk('local')->put('lesson-materials/ordinary.pdf', 'ORDINARY');
        Storage::disk('public')->put('legacy/own.pdf', 'LEGACY');
        Storage::disk('public')->put('homework/9/1/secret-work.txt', 'PUBLIC-HOMEWORK');
        Storage::disk('public')->put('transcripts/foreign.json', 'PUBLIC-TRANSCRIPT');

        Lesson::factory()->for($course)->create([
            'title' => 'Archive lesson',
            'is_published' => true,
            'group_id' => $group->id,
            'block_number' => 1,
            'attachments' => [
                'lesson-materials/ordinary.pdf',
                'legacy/own.pdf',
                'homework/9/1/secret-work.txt',
                'transcripts/foreign.json',
            ],
        ]);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'group_id' => $group->id,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $response = $this->actingAs($student)
            ->get(route('student.course.materials.download', $course->slug))
            ->assertOk();

        $zip = (new ZipFile)->openFromString($this->streamBytes($response));
        try {
            $names = array_map('basename', $zip->getListFiles());
            sort($names);
            $this->assertSame(['ordinary.pdf', 'own.pdf'], $names);
            $this->assertFalse($zip->hasEntry('Archive scope/Урок 01 - Archive lesson/secret-work.txt'));
            $this->assertFalse($zip->hasEntry('Archive scope/Урок 01 - Archive lesson/foreign.json'));
        } finally {
            $zip->close();
        }
    }

    public function test_course_archive_omits_dotted_aliases_of_homework_and_transcript_paths(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $course = Course::factory()->create(['title' => 'Archive alias', 'is_active' => true]);
        $group = Group::create(['name' => 'Archive alias']);
        $course->groups()->attach($group->id);

        Storage::disk('local')->put('lesson-materials/ordinary.pdf', 'ORDINARY');
        Storage::disk('public')->put('homework/9/1/secret-work.txt', 'PUBLIC-HOMEWORK');
        Storage::disk('public')->put('transcripts/foreign.json', 'PUBLIC-TRANSCRIPT');

        Lesson::factory()->for($course)->create([
            'title' => 'Alias lesson',
            'is_published' => true,
            'group_id' => $group->id,
            'block_number' => 1,
            'attachments' => [
                'lesson-materials/ordinary.pdf',
                './homework/9/1/secret-work.txt',
                'homework/./9/1/secret-work.txt',
                './transcripts/foreign.json',
                'transcripts/./foreign.json',
                '',
                'homework\\9\\1\\secret-work.txt',
                '/homework/9/1/secret-work.txt',
                'homework/../9/1/secret-work.txt',
                'https://evil.example/secret-work.txt',
                "homework/9/1/secret\x01work.txt",
                '.',
                './',
            ],
        ]);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'group_id' => $group->id,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $response = $this->actingAs($student)
            ->get(route('student.course.materials.download', $course->slug))
            ->assertOk();

        $zip = (new ZipFile)->openFromString($this->streamBytes($response));
        try {
            $names = array_map('basename', $zip->getListFiles());
            sort($names);
            $this->assertSame(['ordinary.pdf'], $names);
            $this->assertFalse($zip->hasEntry('Archive alias/Урок 01 - Alias lesson/secret-work.txt'));
            $this->assertFalse($zip->hasEntry('Archive alias/Урок 01 - Alias lesson/foreign.json'));
        } finally {
            $zip->close();
        }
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
