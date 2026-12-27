<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\GroupResource\Pages\ListGroups;
use App\Models\Group;
use App\Models\User;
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

final class GroupVacationFormTest extends TestCase
{
    use RefreshDatabase;

    public static function actions(): array
    {
        return [
            'create group' => [true, 'mountedActionsData.0'],
            'edit group' => [false, 'mountedTableActionsData.0'],
        ];
    }

    #[DataProvider('actions')]
    public function test_vacation_resume_date_is_available_before_saving_the_toggle(bool $creating, string $path): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));

        $name = 'Группа 900001';
        $group = $creating ? null : Group::factory()->create(['name' => $name, 'is_on_vacation' => false]);
        $modal = Livewire::test(ListGroups::class);
        if ($creating) {
            $modal->mountAction('create')->setActionData(['name' => $name]);
        } else {
            $modal->mountTableAction('edit', $group);
        }

        $page = new Crawler($modal->html());
        $toggle = $page->filter('button[id="'.$path.'.is_on_vacation"]');
        $dateField = 'input[id="'.$path.'.vacation_resume_date"]';
        $this->assertCount(1, $toggle);
        $this->assertCount(0, $page->filter($dateField));
        // A server-side state update alone would pass with a deferred toggle.
        // Ensure the actual rendered switch requests Livewire to update on click.
        $this->assertStringContainsString('$wire.$entangle(\''.$path.'.is_on_vacation\', true)', $toggle->attr('x-data'));

        $modal->set($path.'.is_on_vacation', true);
        $this->assertCount(1, (new Crawler($modal->html()))->filter($dateField));
        $this->assertDatabaseCount('groups', $creating ? 0 : 1);
        if ($group !== null) {
            $this->assertFalse($group->fresh()->is_on_vacation);
            $this->assertNull($group->fresh()->vacation_resume_date);
        }

        $modal->set($path.'.vacation_resume_date', '2027-01-21');
        $modal->set($path.'.is_on_vacation', false);
        $this->assertCount(0, (new Crawler($modal->html()))->filter($dateField));
        $modal->set($path.'.is_on_vacation', true);
        $this->assertCount(1, (new Crawler($modal->html()))->filter($dateField));
        $modal->assertSet($path.'.vacation_resume_date', '2027-01-21');

        if ($creating) {
            $modal->callMountedAction()->assertHasNoActionErrors();
        } else {
            $modal->callMountedTableAction()->assertHasNoTableActionErrors();
        }
        $saved = Group::query()->where('name', $name)->sole();
        $this->assertTrue($saved->is_on_vacation);
        $this->assertSame('2027-01-21', $saved->vacation_resume_date->toDateString());
        $this->assertFalse($saved->isOnVacationWithUnknownResume());
        $this->assertDatabaseCount('groups', 1);
        $reopened = Livewire::test(ListGroups::class)->mountTableAction('edit', $saved)
            ->assertTableActionDataSet(['is_on_vacation' => true]);
        $this->assertSame('2027-01-21', substr((string) $reopened->get('mountedTableActionsData.0.vacation_resume_date'), 0, 10));
        $this->assertCount(1, (new Crawler($reopened->html()))->filter('input[id="mountedTableActionsData.0.vacation_resume_date"]'));

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
