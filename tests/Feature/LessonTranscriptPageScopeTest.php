<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use App\Support\TranscriptParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class LessonTranscriptPageScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_lesson_page_and_staff_download_ignore_a_transcript_path_outside_transcripts(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $payload = $this->deepgram('OwnLectureText.');
        $foreign = $this->deepgram('HomeworkLectureText.');
        Storage::disk('local')->put('transcripts/own.json', $payload);
        Storage::disk('local')->put('homework/9/1/secret.json', $foreign);
        Storage::disk('local')->put('private-secret.json', $foreign);

        $course = Course::factory()->create([
            'title' => 'Transcript page',
            'slug' => 'transcript-page-scope',
            'is_active' => true,
        ]);
        $group = Group::create(['name' => 'Transcript page']);
        $course->groups()->attach($group->id);

        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Own lesson',
            'is_published' => true,
            'is_free' => true,
            'group_id' => $group->id,
            'transcript_file' => 'transcripts/own.json',
        ]);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id)
            ->assertOk()
            ->assertSee('OwnLectureText.', false)
            ->assertDontSee('HomeworkLectureText.', false);

        $lesson->forceFill(['transcript_file' => 'homework/9/1/secret.json'])->save();

        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id)
            ->assertOk()
            ->assertDontSee('HomeworkLectureText.', false);

        $lesson->forceFill(['transcript_file' => 'transcripts/../private-secret.json'])->save();

        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id)
            ->assertOk()
            ->assertDontSee('HomeworkLectureText.', false);

        $this->assertSame([], TranscriptParser::sentencesFromStoredFile('homework/9/1/secret.json'));
        $this->assertSame(['OwnLectureText.'], array_column(
            TranscriptParser::sentencesFromStoredFile('transcripts/own.json'),
            'text',
        ));

        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'is_admin' => true,
        ]);

        $lesson->forceFill(['transcript_file' => 'homework/9/1/secret.json'])->save();
        $this->actingAs($admin)
            ->get(route('admin.lesson.transcript', $lesson))
            ->assertNotFound();
        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id.'/transcript')
            ->assertNotFound();

        $lesson->forceFill(['transcript_file' => 'transcripts/own.json'])->save();
        $own = $this->actingAs($admin)->get(route('admin.lesson.transcript', $lesson));
        $own->assertOk();
        $this->assertStringContainsString('OwnLectureText.', $own->streamedContent());

        $lesson->forceFill(['transcript_file' => 'transcripts/./own.json'])->save();
        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id.'/transcript')
            ->assertOk();

        $lesson->forceFill(['transcript_file' => 'transcripts/'])->save();
        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id)
            ->assertOk()
            ->assertDontSee('OwnLectureText.', false);
        $this->actingAs($student)
            ->get('/c/'.$course->slug.'/u/'.$lesson->id.'/transcript')
            ->assertNotFound();
        $this->actingAs($admin)
            ->get(route('admin.lesson.transcript', $lesson))
            ->assertNotFound();
    }

    private function deepgram(string $word): string
    {
        return json_encode([
            'results' => [
                'channels' => [[
                    'alternatives' => [[
                        'words' => [
                            ['word' => $word, 'start' => 0.0, 'end' => 1.0],
                        ],
                    ]],
                ]],
            ],
        ], JSON_UNESCAPED_UNICODE);
    }
}
