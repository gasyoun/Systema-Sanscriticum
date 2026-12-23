<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/**
 * Конспекты Бюлера XXX/XXXI закрыты страницей урока без подписки «Шикша»/«Арий».
 * Стенограмма, файл урока и ворота записи не должны отдавать тот же материал
 * студенту, которому страница уже отказала.
 */
final class BuhlerMembersOnlyAssetGateTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Course $clubCourse;

    private Lesson $memberLesson;

    private Lesson $regularLesson;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.course_library', true);
        Storage::fake('local');
        Storage::fake('public');

        $this->student = User::factory()->create();
        $this->course = Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'is_active' => true,
        ]);
        $this->clubCourse = Course::factory()->create(['slug' => 'club']);
        $group = Group::factory()->create();

        $this->course->groups()->attach($group->id);
        $this->student->groups()->attach($group->id);

        // События платежа дорисовывают ключи block_6 и block_7: сырой
        // block_6-7 сам по себе урок не открывает.
        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'amount' => 16_000,
            'tariff' => 'block_6-7',
            'status' => 'paid',
            'start_block' => 6,
            'end_block' => 7,
        ]);

        $page = BuhlerLessonPages::pages()[0];
        $this->memberLesson = $this->lessonWithAssets($group->id, $page['title'], (int) $page['block'], 'member-notes.json', 'member-handout.pdf');
        $this->regularLesson = $this->lessonWithAssets($group->id, 'REGULAR_BUHLER_LESSON', 6, 'regular-notes.json', 'regular-handout.pdf');

        CourseMaterial::create([
            'course_id' => $this->course->id,
            'lesson_id' => $this->memberLesson->id,
            'title' => 'MEMBER_LIBRARY_LINK',
            'source_url' => 'https://example.test/member-notes',
            'is_visible' => true,
        ]);
        CourseMaterial::create([
            'course_id' => $this->course->id,
            'lesson_id' => $this->regularLesson->id,
            'title' => 'REGULAR_LIBRARY_LINK',
            'source_url' => 'https://example.test/regular-notes',
            'is_visible' => true,
        ]);
    }

    public function test_paid_student_without_membership_cannot_fetch_member_lesson_assets(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.lesson', [$this->course->slug, $this->memberLesson->id]))
            ->assertRedirect(route('student.course', $this->course->slug));

        $this->actingAs($this->student)
            ->get(route('student.lesson.transcript', [$this->course->slug, $this->memberLesson->id]))
            ->assertNotFound();

        $this->actingAs($this->student)
            ->get(route('student.lesson.material', [$this->course->slug, $this->memberLesson->id, 'member-handout.pdf']))
            ->assertNotFound();

        $this->actingAs($this->student)
            ->get(route('student.recording.gate', [$this->course->slug, $this->memberLesson->id, 'youtube']))
            ->assertNotFound();

        Sanctum::actingAs($this->student);
        $titles = collect($this->getJson('/api/v1/courses/'.$this->course->slug.'/lessons')->assertOk()->json('lessons'))
            ->pluck('title');
        $this->assertFalse($titles->contains($this->memberLesson->title));
        $this->assertTrue($titles->contains('REGULAR_BUHLER_LESSON'));

        $this->assertArchiveOmitsMemberLesson();

        $this->actingAs($this->student)
            ->get(route('student.course.library', $this->course->slug))
            ->assertOk()
            ->assertDontSee('MEMBER_LIBRARY_LINK')
            ->assertSee('REGULAR_LIBRARY_LINK');
    }

    public function test_paid_student_still_fetches_a_regular_paid_lesson_assets(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.lesson', [$this->course->slug, $this->regularLesson->id]))
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('student.lesson.transcript', [$this->course->slug, $this->regularLesson->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json');

        $this->actingAs($this->student)
            ->get(route('student.lesson.material', [$this->course->slug, $this->regularLesson->id, 'regular-handout.pdf']))
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('student.recording.gate', [$this->course->slug, $this->regularLesson->id, 'youtube']))
            ->assertRedirect();
    }

    public function test_club_member_can_fetch_member_lesson_assets(): void
    {
        $this->giveClubMembership();

        $this->actingAs($this->student)
            ->get(route('student.lesson.transcript', [$this->course->slug, $this->memberLesson->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json');

        Sanctum::actingAs($this->student);
        $titles = collect($this->getJson('/api/v1/courses/'.$this->course->slug.'/lessons')->assertOk()->json('lessons'))
            ->pluck('title');
        $this->assertTrue($titles->contains($this->memberLesson->title));

        $this->actingAs($this->student)
            ->get(route('student.course.library', $this->course->slug))
            ->assertOk()
            ->assertSee('MEMBER_LIBRARY_LINK');

        $this->actingAs($this->student)
            ->get(route('student.lesson.material', [$this->course->slug, $this->memberLesson->id, 'member-handout.pdf']))
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('student.recording.gate', [$this->course->slug, $this->memberLesson->id, 'youtube']))
            ->assertRedirect();
    }

    private function lessonWithAssets(int $groupId, string $title, int $block, string $transcriptName, string $materialName): Lesson
    {
        $lesson = Lesson::factory()->create([
            'course_id' => $this->course->id,
            'group_id' => $groupId,
            'block_number' => $block,
            'title' => $title,
            'is_published' => true,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'attachments' => ['lesson-materials/'.$materialName],
        ]);

        $transcriptPath = 'transcripts/'.$transcriptName;
        $marker = str_starts_with($transcriptName, 'member') ? 'MEMBER_TRANSCRIPT' : 'REGULAR_TRANSCRIPT';
        Storage::disk('local')->put($transcriptPath, json_encode(['marker' => $marker], JSON_UNESCAPED_UNICODE));
        Storage::disk('local')->put('lesson-materials/'.$materialName, 'handout-bytes');
        $lesson->forceFill(['transcript_file' => $transcriptPath])->save();

        return $lesson->fresh();
    }

    private function assertArchiveOmitsMemberLesson(): void
    {
        $response = $this->actingAs($this->student)
            ->get(route('student.course.materials.download', $this->course->slug));
        $response->assertOk();

        $zipPath = tempnam(sys_get_temp_dir(), 'buhler-zip-');
        file_put_contents($zipPath, $this->streamBytes($response));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $links = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with($name, 'Ссылки на видео.txt')) {
                $links = (string) $zip->getFromIndex($i);
            }
            $this->assertStringNotContainsString($this->memberLesson->title, $name);
        }
        $zip->close();
        @unlink($zipPath);

        $this->assertStringContainsString('REGULAR_BUHLER_LESSON', $links);
        $this->assertStringNotContainsString($this->memberLesson->title, $links);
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

    private function giveClubMembership(): void
    {
        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->clubCourse->id,
            'amount' => 2000,
            'tariff' => 'membership_club_1m',
            'status' => 'paid',
        ]);

        $this->assertTrue(
            ClubMembership::query()
                ->where('user_id', $this->student->id)
                ->where('tier_code', MembershipTier::Club)
                ->exists(),
        );
    }
}
