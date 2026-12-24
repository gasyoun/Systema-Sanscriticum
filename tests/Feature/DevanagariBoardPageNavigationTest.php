<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\DevanagariBoard;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class DevanagariBoardPageNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
    }

    public function test_lesson_board_page_addresses_the_own_lesson_scene(): void
    {
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $group->courses()->attach($course);
        $student = User::factory()->create();
        $student->groups()->attach($group);
        $lesson = Lesson::factory()->create([
            'course_id' => $course->id,
            'title' => 'Синтетическое занятие по прописям',
        ]);

        $this->scene($student, null, 'personal-drawing');
        $this->scene($student, $lesson, 'lesson-drawing');

        $root = $this->board($student, route('student.propisi', ['lesson' => $lesson->id]));
        $sceneUrl = (string) $root->attr('data-scene-url');

        $this->getJson($sceneUrl)
            ->assertOk()
            ->assertJsonPath('lesson.id', $lesson->id)
            ->assertJsonPath('scene.elements.0.id', 'lesson-drawing');
        self::assertSame(route('student.propisi.scene.show', ['lesson' => $lesson->id]), $sceneUrl);
        self::assertSame(
            route('student.propisi.scene.save', ['lesson' => $lesson->id]),
            $root->attr('data-save-url'),
        );
        $this->assertDatabaseCount('devanagari_boards', 2);
    }

    public function test_board_page_without_lesson_still_loads_the_personal_scene(): void
    {
        $student = User::factory()->create();
        $this->scene($student, null, 'personal-drawing');

        $root = $this->board($student, route('student.propisi'));
        $sceneUrl = (string) $root->attr('data-scene-url');

        $this->getJson($sceneUrl)
            ->assertOk()
            ->assertJsonPath('lesson', null)
            ->assertJsonPath('scene.elements.0.id', 'personal-drawing');
        self::assertSame(route('student.propisi.scene.show'), $sceneUrl);
        self::assertSame(route('student.propisi.scene.save'), $root->attr('data-save-url'));
        $this->assertDatabaseCount('devanagari_boards', 1);
    }

    private function board(User $student, string $url): Crawler
    {
        $response = $this->actingAs($student)->get($url)->assertOk();
        $root = (new Crawler($response->getContent()))->filter('#devanagari-board-root');
        self::assertCount(1, $root);

        $fallback = $root->children('p');
        self::assertCount(1, $fallback);
        self::assertSame(
            'Если инструменты доски не появились, проверьте, включён ли JavaScript, и обновите страницу.',
            $fallback->text(),
        );

        return $root;
    }

    private function scene(User $student, ?Lesson $lesson, string $marker): void
    {
        DevanagariBoard::query()->create([
            'student_id' => $student->id,
            'lesson_id' => $lesson?->id,
            'title' => 'Синтетическая доска',
            'scene' => json_encode(['elements' => [['type' => 'draw', 'id' => $marker]]], JSON_THROW_ON_ERROR),
            'elements_count' => 1,
        ]);
    }
}
