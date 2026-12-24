<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\IntakeResource\Pages\CreateIntake;
use App\Filament\Resources\IntakeResource\Pages\ListIntakes;
use App\Filament\Resources\WaitlistEntryResource\Pages\CreateWaitlistEntry;
use App\Filament\Resources\WaitlistEntryResource\Pages\ListWaitlistEntries;
use App\Models\Course;
use App\Models\Group;
use App\Models\Intake;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Smoke-тесты Filament модуля набора: доска (группировка по Intake, выведенные
 * колонки надёжности/блока отвала) и формы строятся без рантайм-ошибок.
 */
class WaitlistFilamentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
    }

    public function test_intake_pages_build(): void
    {
        Livewire::actingAs($this->admin())->test(ListIntakes::class)->assertOk();
        Livewire::actingAs($this->admin())->test(CreateIntake::class)->assertOk()->assertFormExists();
    }

    public function test_waitlist_board_renders_with_derived_columns(): void
    {
        // Возвратный студент с отвалом после блока 3 — прогоняем через выведенные
        // колонки надёжности/блока/прежних групп при рендере доски.
        $student = User::factory()->create(['telegram_username' => 'boardtest']);
        $course = Course::factory()->create();
        $student->courses()->attach($course->id, ['status' => 'Покинул', 'left_after_block' => 3]);
        $group = Group::create(['name' => 'Поток 7']);
        $student->groups()->attach($group->id, ['left_at' => now()->subMonth()]);

        $intake = Intake::create(['label' => 'Июль 2026', 'target_year' => 2026, 'target_month' => 7]);
        WaitlistEntry::create(['name' => 'На доске', 'telegram_username' => 'boardtest', 'intake_id' => $intake->id]);
        WaitlistEntry::create(['name' => 'Без набора', 'telegram_username' => 'orphan_handle']);

        Livewire::actingAs($this->admin())
            ->test(ListWaitlistEntries::class)
            ->assertOk()
            ->assertCanSeeTableRecords(WaitlistEntry::all());
    }

    public function test_waitlist_drop_block_filter_matches_any_historical_course_pivot(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->actingAs($this->admin());

        $firstCourse = Course::factory()->create();
        $secondCourse = Course::factory()->create();
        $group = Group::create(['name' => 'Fixture previous group']);
        $entries = [];
        foreach ([
            'Both historical blocks' => [3, 5],
            'Only block three' => [3, null],
            'Only block five' => [5, null],
            'No historical block' => [null, null],
        ] as $name => [$firstBlock, $secondBlock]) {
            $student = User::factory()->create();
            $student->groups()->attach($group->id, ['left_at' => now()->subMonth()]);
            $student->courses()->attach($firstCourse->id, ['status' => 'Покинул', 'left_after_block' => $firstBlock]);
            $student->courses()->attach($secondCourse->id, ['status' => 'Покинул', 'left_after_block' => $secondBlock]);
            $entries[] = WaitlistEntry::create(['name' => $name, 'user_id' => $student->id]);
        }
        $entries[] = WaitlistEntry::create(['name' => 'Unmatched fixture']);
        [$both, $three, $five, $none, $unmatched] = $entries;

        $this->get('/admin/waitlist-entries')
            ->assertOk()->assertSeeText('Both historical blocks')->assertSeeText('Unmatched fixture');

        Livewire::test(ListWaitlistEntries::class)
            ->assertCanSeeTableRecords($entries)
            ->filterTable('drop_block', '3')
            ->assertCanSeeTableRecords([$both, $three])
            ->assertCanNotSeeTableRecords([$five, $none, $unmatched])
            ->filterTable('drop_block', '5')
            ->assertCanSeeTableRecords([$both, $five])
            ->assertCanNotSeeTableRecords([$three, $none, $unmatched])
            ->removeTableFilter('drop_block')
            ->assertCanSeeTableRecords($entries);

        $this->assertSame(5, WaitlistEntry::count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_waitlist_create_form_builds(): void
    {
        Livewire::actingAs($this->admin())->test(CreateWaitlistEntry::class)->assertOk()->assertFormExists();
    }
}
