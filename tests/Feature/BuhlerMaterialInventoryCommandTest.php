<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\Lesson;
use App\Support\BuhlerLessonPages;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class BuhlerMaterialInventoryCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'buhler:audit-material-inventory';

    public function test_default_does_not_scan_or_read_storage(): void
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->assertSame(1, Artisan::call(self::COMMAND));
        $this->assertStringContainsString('No scan performed', Artisan::output());
        $this->assertSame([], $queries);
    }

    public function test_refuses_an_inactive_or_ambiguous_course_group(): void
    {
        $course = $this->courseWithGroup(Group::STATUS_ARCHIVED);
        $this->assertSame(1, Artisan::call(self::COMMAND, ['--read-only' => true]));
        $this->assertStringContainsString('relation not verified', Artisan::output());

        Group::query()->whereKey(81)->update(['status' => Group::STATUS_ACTIVE]);
        $other = Group::factory()->create(['status' => Group::STATUS_ACTIVE]);
        $course->groups()->attach($other);
        $this->assertSame(1, Artisan::call(self::COMMAND, ['--read-only' => true]));

        $course->groups()->detach($other);
        $course->update(['is_active' => false]);
        $this->assertSame(1, Artisan::call(self::COMMAND, ['--read-only' => true]));
    }

    public function test_refuses_a_different_slug_on_the_correct_group_id(): void
    {
        $this->courseWithGroup(Group::STATUS_ACTIVE);
        Group::query()->whereKey(81)->update(['slug' => 'different-cohort']);
        $this->assertSame(1, Artisan::call(self::COMMAND, ['--read-only' => true]));
        $this->assertStringContainsString('relation not verified', Artisan::output());
    }

    public function test_missing_configured_roots_are_not_created_even_with_explicit_read_only(): void
    {
        $this->courseWithGroup(Group::STATUS_ACTIVE);

        foreach (['local', 'public'] as $missingDisk) {
            $private = Storage::fake('local');
            $public = Storage::fake('public');
            config()->set('filesystems.disks.local.root', $private->path(''));
            config()->set('filesystems.disks.public.root', $public->path(''));

            $missing = rtrim($private->path(''), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'absent-'.uniqid();
            config()->set('filesystems.disks.'.$missingDisk.'.root', $missing);
            Storage::forgetDisk($missingDisk);
            $this->assertDirectoryDoesNotExist($missing);
            $this->assertSame(1, Artisan::call(self::COMMAND, ['--read-only' => true]));
            $this->assertStringContainsString('local roots could not be verified', Artisan::output());
            $this->assertDirectoryDoesNotExist($missing);
        }
    }

    public function test_aggregate_detects_a_public_fallback_and_twin_without_leaking_paths_or_reading_people(): void
    {
        $course = $this->courseWithGroup(Group::STATUS_ACTIVE);
        $otherCourse = Course::factory()->create();
        $otherGroup = Group::factory()->create(['status' => Group::STATUS_ACTIVE]);
        $private = Storage::fake('local');
        $public = Storage::fake('public');
        $private->put('lesson-materials/unique-twin-sentinel.pdf', 'SYNTHETIC-BODY');
        // A twin is only a metadata observation: the bodies can differ.
        $public->put('lesson-materials/unique-twin-sentinel.pdf', 'DIFFERENT-BODY');
        $public->put('lesson-materials/unique-public-sentinel.pdf', 'SYNTHETIC-BODY');
        $private->put('homework-prompts/unique-local-sentinel.pdf', 'SYNTHETIC-BODY');
        config()->set('filesystems.disks.local.root', $private->path(''));
        config()->set('filesystems.disks.public.root', $public->path(''));

        Lesson::factory()->create([
            'id' => 2200,
            'course_id' => $course->id,
            'group_id' => null,
            'title' => BuhlerLessonPages::pages()[1]['title'],
            'attachments' => ['lesson-materials/unique-twin-sentinel.pdf', ['path' => 'lesson-materials/unique-public-sentinel.pdf']],
        ]);
        $unknown = Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => 81,
            'is_published' => false,
            'title' => 'Private title sentinel',
            'homework_attachments' => ['homework-prompts/unique-local-sentinel.pdf', 'homework-prompts/unique-local-sentinel.pdf ', '../unrelated-path'],
            'transcript_file' => 'https://example.invalid/private-sentinel',
        ]);
        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $otherGroup->id,
            'attachments' => ['lesson-materials/off-scope-one.pdf'],
        ]);
        Lesson::factory()->create([
            'course_id' => $otherCourse->id,
            'group_id' => null,
            'attachments' => ['lesson-materials/off-scope-two.pdf'],
        ]);

        foreach ([null, $unknown->id, 2200] as $lessonId) {
            CourseMaterial::create([
                'course_id' => $course->id,
                'lesson_id' => $lessonId,
                'title' => 'External title sentinel',
                'source_url' => 'https://example.invalid/external-secret',
                'is_visible' => true,
            ]);
        }

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->assertSame(0, Artisan::call(self::COMMAND, ['--read-only' => true]));
        $output = Artisan::output();
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['shared' => 1, 'cohort' => 1, 'unpublished' => 1, 'mapped' => 1, 'chapter_unknown' => 1], $result['lessons']);
        $this->assertSame([
            'material.chapter_mapped.audience_unknown.lesson_materials.public_local_twin' => 1,
            'material.chapter_mapped.audience_unknown.lesson_materials.legacy_public_only' => 1,
            'homework_reference.chapter_unknown.audience_unknown.homework_prompts.local_only' => 1,
            'homework_reference.chapter_unknown.audience_unknown.homework_prompts.missing' => 1,
            'homework_reference.chapter_unknown.audience_unknown.other.invalid_path' => 1,
            'transcript.chapter_unknown.audience_unknown.external.not_checked' => 1,
        ], $result['refs']);
        $this->assertSame(['course_wide_external' => 1, 'lesson_linked_external' => 2, 'chapter_unknown' => 1, 'audience_unknown' => 3], $result['library']);
        $this->assertDoesNotMatchRegularExpression('/sentinel|BODY|off-scope|example\.invalid/i', $output);
        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $query);
            $this->assertDoesNotMatchRegularExpression('/\b(users|payments|group_user)\b/i', $query);
        }
        $this->assertSame('SYNTHETIC-BODY', $private->get('lesson-materials/unique-twin-sentinel.pdf'));
        $this->assertSame('DIFFERENT-BODY', $public->get('lesson-materials/unique-twin-sentinel.pdf'));
        $this->assertSame('SYNTHETIC-BODY', $public->get('lesson-materials/unique-public-sentinel.pdf'));
    }

    private function courseWithGroup(string $status): Course
    {
        $course = Course::factory()->create(['id' => 343, 'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true]);
        $group = Group::factory()->create(['id' => 81, 'status' => $status, 'slug' => 'grammatika-po-biulleru-gr27']);
        $course->groups()->attach($group);

        return $course;
    }
}
