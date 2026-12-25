<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\HindiAttachmentDrills;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class HindiDrillAttachmentScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_drills_page_ignores_listed_homework_and_transcript_paths(): void
    {
        config([
            'features.hindi_attachment_drills' => true,
            'features.hindi_transcript_drills' => false,
            'features.hindi_programme_playlist' => true,
            'features.cabinet_hybrid' => false,
        ]);
        Storage::fake('local');
        Storage::fake('public');

        $fixture = (string) file_get_contents(base_path('tests/fixtures/hindi_attachments/handout.txt'));
        Storage::disk('local')->put('lesson_materials/handout.txt', $fixture);
        Storage::disk('local')->put('homework-prompts/ref.txt', $fixture);
        Storage::disk('local')->put('homework/9/1/secret-work.txt', "HomeworkSecretPhrase kitāb — книга.\n");
        Storage::disk('local')->put('transcripts/foreign.txt', "TranscriptSecretPhrase kitāb — книга.\n");

        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $course = Course::factory()->create([
            'title' => 'Хинди drill scope',
            'slug' => 'hindi-drill-attachment-scope',
            'is_active' => true,
        ]);
        $course->categories()->attach($hindi->id);
        $group = Group::create(['name' => 'Hindi drill attachment scope']);
        $course->groups()->attach($group->id);

        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Drill scope',
            'sort_order' => 1,
            'block_number' => 1,
            'is_published' => true,
            'is_free' => false,
            'attachments' => [
                'lesson_materials/handout.txt',
                'homework/9/1/secret-work.txt',
                'transcripts/foreign.txt',
            ],
            'homework_attachments' => [
                'homework-prompts/ref.txt',
            ],
        ]);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $items = app(HindiAttachmentDrills::class)->itemsFor($lesson);
        $blob = json_encode($items, JSON_UNESCAPED_UNICODE);
        $this->assertNotSame([], $items);
        $this->assertStringNotContainsString('HomeworkSecretPhrase', (string) $blob);
        $this->assertStringNotContainsString('TranscriptSecretPhrase', (string) $blob);

        $html = $this->actingAs($student)
            ->get(route('student.lesson.drills', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('handout.txt', false)
            ->assertSee('ref.txt', false)
            ->assertDontSee('secret-work.txt', false)
            ->assertDontSee('foreign.txt', false)
            ->assertDontSee('HomeworkSecretPhrase', false)
            ->assertDontSee('TranscriptSecretPhrase', false)
            ->getContent();

        $this->assertStringContainsString('data-testid="hindi-drill-item"', $html);

        $this->actingAs($student)
            ->get(route('student.lesson.handout', [$course->slug, $lesson->id, 'secret-work.txt']))
            ->assertNotFound();
        $this->actingAs($student)
            ->get(route('student.lesson.handout', [$course->slug, $lesson->id, 'handout.txt']))
            ->assertOk();
    }
}
