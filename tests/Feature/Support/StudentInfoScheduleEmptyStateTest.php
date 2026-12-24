<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Filament\Pages\Helpdesk;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Support\HelpdeskStudentContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

final class StudentInfoScheduleEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Livewire::actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_card_shows_confirmed_absence_of_upcoming_classes_and_lessons(): void
    {
        $student = User::factory()->create();
        $this->openCard($student)
            ->assertSeeText('Ближайших занятий нет')
            ->assertSeeText('Нет следующего урока');
        $this->assertDatabaseCount('support_conversations', 0);
    }

    public function test_card_shows_existing_results_instead_of_empty_messages(): void
    {
        $student = User::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::factory()->create();
        $group->courses()->attach($course);
        $student->groups()->attach($group);
        Schedule::withoutEvents(fn () => Schedule::create([
            'group_id' => $group->id, 'course_id' => $course->id, 'title' => 'Учебный семинар',
            'start' => now()->addDay(), 'end' => now()->addDay()->addHour(),
        ]));
        Lesson::factory()->for($course)->create(['title' => 'Учебная глава', 'is_published' => true, 'is_free' => true]);

        $this->openCard($student)
            ->assertSeeText('Учебный семинар')->assertSeeText('Учебная глава')
            ->assertDontSeeText('Ближайших занятий нет')->assertDontSeeText('Нет следующего урока');
    }

    public function test_partial_context_without_learning_results_does_not_claim_to_have_checked_them(): void
    {
        $student = User::factory()->create();
        $info = app(HelpdeskStudentContextService::class)->forUser($student);
        unset($info['next_schedule'], $info['next_lesson']);

        $this->view('filament.pages.partials.student-info-modal', ['info' => $info])
            ->assertDontSeeText('Ближайшее занятие')->assertDontSeeText('Следующий урок')
            ->assertDontSeeText('Ближайших занятий нет')->assertDontSeeText('Нет следующего урока');
    }

    private function openCard(User $student): Testable
    {
        return Livewire::test(Helpdesk::class)
            ->set('activeUserId', $student->id)
            ->call('openStudentInfo')
            ->assertSeeText('Активные группы');
    }
}
