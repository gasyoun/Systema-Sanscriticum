<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class RecordingShelfLessonScopeTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Course, Lesson, Lesson} */
    private function recordingFor(User $viewer): array
    {
        config(['features.cabinet_hybrid' => true]);
        Http::preventStrayRequests();
        $group = Group::factory()->create();
        $viewer->groups()->attach($group);
        $course = Course::factory()->create(['title' => 'Fixture recording course', 'format' => 'recorded']);
        $course->groups()->attach($group);
        $fields = ['course_id' => $course->id, 'group_id' => $group->id, 'is_free' => true];
        $published = Lesson::factory()->create($fields + ['title' => 'First lesson', 'sort_order' => 1, 'homework_enabled' => false, 'homework_prompt' => null]);
        $draft = Lesson::factory()->unpublished()->create($fields + ['title' => 'Second lesson', 'sort_order' => 2, 'homework_enabled' => true, 'homework_prompt' => 'Read the next page.']);

        return [$course, $published, $draft];
    }

    public function test_the_shelf_matches_the_course_until_the_next_lesson_is_published(): void
    {
        $student = User::factory()->create();
        [$course, $published, $draft] = $this->recordingFor($student);
        $student->completedLessons()->attach($published);
        $this->actingAs($student);

        $outline = $this->get(route('student.course', $course->slug))->assertOk();
        $this->assertSame([$published->id], $outline->viewData('lessons')->modelKeys());
        $page = $this->get(route('student.library'))->assertOk();
        $article = (new Crawler($page->getContent()))->filter('article[data-course-id="'.$course->id.'"]');
        $this->assertSame('completed', $article->attr('data-shelf-card'));
        $this->assertStringContainsString('1 из 1 уроков', $article->text());
        $this->assertSame(route('student.lesson', [$course->slug, $published->id]), $article->filter('nav[data-progress-rail] a')->attr('href'));
        $this->assertNull($page->viewData('ownershipOffer'));

        $draft->update(['is_published' => true]);
        $next = $this->get(route('student.library'))->assertOk();
        $card = $next->viewData('shelves')['watching']->sole();
        $this->assertSame([$published->id, $draft->id], $card->lessons->modelKeys());
        $this->assertSame(50, $card->percent);
        $this->assertFalse($card->show_rail); // The newly published lesson has homework.
        $next->assertSee('1 из 2 уроков');
        Http::assertNothingSent();
    }

    public function test_an_editor_keeps_the_existing_draft_preview_in_the_recording_shelf(): void
    {
        $editor = User::factory()->create(['role' => Roles::ADMIN]);
        [$course, $published, $draft] = $this->recordingFor($editor);
        $this->actingAs($editor);
        $outline = $this->get(route('student.course', $course->slug))->assertOk();
        $this->assertSame([$published->id, $draft->id], $outline->viewData('lessons')->modelKeys());
        $shelves = $this->get(route('student.library'))->assertOk()->viewData('shelves');
        $card = $shelves['owned']->firstWhere('course.id', $course->id);
        $this->assertNotNull($card);
        $this->assertSame([$published->id, $draft->id], $card->lessons->modelKeys());
        $this->assertFalse($card->show_rail);
    }
}
