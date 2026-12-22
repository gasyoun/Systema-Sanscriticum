<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseLibraryDriveNoSlashTest extends TestCase
{
    use RefreshDatabase;

    public function test_library_links_use_drive_path_and_keep_legacy_resource_keys(): void
    {
        config(['features.course_library' => true]);
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::create(['name' => 'Fixture library']);
        $course->groups()->attach($group);
        $student = User::factory()->create();
        $student->groups()->attach($group);

        $plain = 'https://drive.google.com/file/d/Fake-id_123?usp=sharing';
        $safe = 'https://drive.google.com/uc?export=download&id=Fake-id_123';
        $keyed = 'https://drive.google.com/file/d/Legacy-fixture?resourcekey=0-synthetic';
        $legacy = 'https://drive.google.com/uc?export=download&id=Legacy-fixture?resourcekey=0-synthetic';
        $manual = 'https://drive.google.com/uc?export=download&id=manual-fixture&resourcekey=0-synthetic';
        $add = fn ($title, $url) => CourseMaterial::create([
            'course_id' => $course->id, 'title' => $title, 'source_url' => $url, 'is_visible' => true,
        ]);
        $add('Plain fixture', $plain);
        $oldPlain = str_replace('Fake-id_123', 'Old-plain-fixture', $plain);
        $oldStored = 'https://drive.google.com/uc?export=download&id=Old-plain-fixture?usp=sharing';
        $oldRecord = $add('Old plain fixture', $oldPlain);
        $oldRecord->update(['download_url' => $oldStored]);
        $add('Legacy fixture', $keyed)->update(['download_url' => $legacy]);
        $add('Manual fixture', str_replace('Legacy-fixture', 'Manual-fixture', $keyed))->update(['download_url' => $manual]);

        $response = $this->actingAs($student)->get(route('student.course.library', $course->slug))->assertOk();
        foreach ([$safe, $keyed, $manual, 'https://drive.google.com/uc?export=download&id=Old-plain-fixture'] as $url) {
            $response->assertSee('href="'.e($url).'"', false);
        }
        foreach ([$safe.'?usp=sharing', $legacy, $oldStored] as $url) {
            $response->assertDontSee('href="'.e($url).'"', false);
        }
        $this->assertSame($oldStored, $oldRecord->fresh()->download_url);
    }
}
