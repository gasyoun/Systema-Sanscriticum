<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\AccountantMasteryQuiz;
use App\Filament\Pages\CabinetMasteryQuiz;
use App\Filament\Pages\CuratorDeepMasteryQuiz;
use App\Filament\Pages\TeacherMasteryQuiz;
use App\Models\CabinetMasteryAttempt;
use App\Models\User;
use App\Support\CabinetMastery;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class MasteryQuizResultStateTest extends TestCase
{
    use RefreshDatabase;

    public static function pages(): array
    {
        return [
            'teacher' => [TeacherMasteryQuiz::class, CabinetMastery::AUDIENCE_TEACHER, Roles::ADMIN],
            'curator' => [CabinetMasteryQuiz::class, CabinetMastery::AUDIENCE_CURATOR, Roles::ADMIN],
            'deep curator' => [CuratorDeepMasteryQuiz::class, CabinetMastery::AUDIENCE_CURATOR_DEEP, Roles::ADMIN],
            'accountant' => [AccountantMasteryQuiz::class, CabinetMastery::AUDIENCE_ACCOUNTANT, Roles::ACCOUNTANT],
        ];
    }

    #[DataProvider('pages')]
    public function test_feedback_tracks_the_graded_answers_without_losing_a_new_selection(string $pageClass, string $audience, string $role): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['cabinet_mastery.'.$audience => [
            'title' => 'Синтетическая проверка', 'intro' => 'Учебный пример', 'pass' => 2,
            'questions' => [
                ['id' => 'fixture_one', 'prompt' => 'Первый вопрос', 'options' => ['a' => 'Альфа', 'b' => 'Бета'], 'correct' => 'a', 'why' => 'Учебное пояснение'],
                ['id' => 'fixture_two', 'prompt' => 'Второй вопрос', 'options' => ['a' => 'Гамма', 'b' => 'Дельта'], 'correct' => 'a', 'why' => 'Учебное пояснение 2'],
            ],
        ]]);
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);

        $component = Livewire::test($pageClass)
            ->set('answers', ['fixture_one' => 'a', 'fixture_two' => 'a'])
            ->call('submit')->assertHasNoErrors()->assertSet('result.score', 2);
        $this->assertDatabaseCount('cabinet_mastery_attempts', 1);
        $before = CabinetMasteryAttempt::sole();
        $this->assertSame(['fixture_one' => 'a', 'fixture_two' => 'a'], $before->answers);

        // The radio binding is deferred. The displayed feedback must compare
        // the live local selection to the already graded answers, not simply
        // depend on whether the server has returned any result before.
        $graded = new Crawler($component->html());
        $root = $graded->filter('.fi-page[x-data]');
        $this->assertCount(1, $root);
        $this->assertStringContainsString('$wire.result?.details.every(row => $wire.answers[row.id] === row.given)', $root->attr('x-data'));
        $this->assertCount(1, $graded->filter('div[x-show="resultMatches"]'));
        $this->assertCount(2, $graded->filter('fieldset p[x-show="resultMatches"]'));
        $this->assertSame('Ответы изменены. Проверьте их ещё раз.', $graded->filter('p[role="status"][x-show="!resultMatches"]')->text());
        $this->assertCount(4, $graded->filter('fieldset input[type="radio"][wire\\:model]:not([disabled])'));

        // Changing an answer is not another completed attempt. Submitting it
        // deliberately scores the new selection and keeps the original row.
        $component->set('answers.fixture_one', 'b')
            ->assertSet('result.details.0.given', 'a')
            ->assertSet('answers.fixture_one', 'b');
        $this->assertDatabaseCount('cabinet_mastery_attempts', 1);
        $component->call('submit')->assertHasNoErrors()
            ->assertSet('result.score', 1)->assertSet('result.details.0.given', 'b');
        $this->assertDatabaseCount('cabinet_mastery_attempts', 2);
        $newAttempt = CabinetMasteryAttempt::query()->where('score', 1)->sole();
        $this->assertSame(['fixture_one' => 'b', 'fixture_two' => 'a'], $newAttempt->answers);
        $this->assertSame($audience, $newAttempt->audience);
        $this->assertSame($user->id, $newAttempt->user_id);
        $this->assertSame(['fixture_one' => 'a', 'fixture_two' => 'a'], $before->fresh()->answers);
        $component->call('resetQuiz')->assertSet('answers', [])->assertSet('result', null);
        $this->assertDatabaseCount('cabinet_mastery_attempts', 2);

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
