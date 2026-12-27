<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\HindiAgentDrillsReview;
use App\Models\Category;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HindiAgentDrillsReviewScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_teacher_does_not_see_hindi_drills_of_another_teachers_course(): void
    {
        [$course, $lesson] = $this->hindiLesson('ЧужойОтветХинди8844');
        $outsider = Teacher::factory()->create();
        $teacher = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $outsider->id]);

        $this->actingAs($teacher)
            ->get(HindiAgentDrillsReview::getUrl())
            ->assertOk()
            ->assertDontSee($course->title)
            ->assertDontSee($lesson->title)
            ->assertDontSee('ЧужойОтветХинди8844');
    }

    public function test_course_teacher_still_sees_own_hindi_drill_answer(): void
    {
        [$course, $lesson, $owner] = $this->hindiLesson('СвойОтветХинди');

        $this->actingAs($owner)
            ->get(HindiAgentDrillsReview::getUrl())
            ->assertOk()
            ->assertSee($course->title)
            ->assertSee($lesson->title)
            ->assertSee('СвойОтветХинди');
    }

    public function test_manager_with_a_teacher_card_does_not_see_foreign_hindi_drill_answers(): void
    {
        [$course, $lesson] = $this->hindiLesson('МенеджерОтветХинди');
        $card = Teacher::factory()->create();
        $manager = User::factory()->create(['role' => Roles::MANAGER, 'teacher_id' => $card->id]);

        $this->actingAs($manager);

        $this->assertFalse(HindiAgentDrillsReview::canAccess());
        $this->get(HindiAgentDrillsReview::getUrl())
            ->assertForbidden()
            ->assertDontSee($course->title)
            ->assertDontSee($lesson->title)
            ->assertDontSee('МенеджерОтветХинди');
    }

    public function test_admin_still_sees_hindi_drills_of_any_course(): void
    {
        [$course, $lesson] = $this->hindiLesson('АдминОтветХинди');
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        $this->actingAs($admin)
            ->get(HindiAgentDrillsReview::getUrl())
            ->assertOk()
            ->assertSee($course->title)
            ->assertSee($lesson->title)
            ->assertSee('АдминОтветХинди');
    }

    /**
     * @return array{0: Course, 1: Lesson, 2: User}
     */
    private function hindiLesson(string $answer): array
    {
        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $staff = Teacher::factory()->create();
        $owner = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $staff->id]);
        $course = Course::factory()->create([
            'title' => 'Хинди поток '.$answer,
            'slug' => 'hindi-scope-'.strtolower($answer),
            'teacher_id' => $staff->id,
            'is_active' => true,
        ]);
        $course->categories()->attach($hindi->id);
        $path = 'lesson_materials/scope-'.$answer.'.txt';
        Storage::disk('public')->put($path, '«слово» — '.$answer);
        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Занятие '.$answer,
            'attachments' => [$path],
            'is_published' => false,
        ]);

        return [$course, $lesson, $owner];
    }
}
