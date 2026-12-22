<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\StudentAvailabilityWindowResource;
use App\Filament\Resources\StudentAvailabilityWindowResource\Pages\ListStudentAvailabilityWindows;
use App\Models\StudentAvailabilityWindow;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class StudentAvailabilityRecurrenceListTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_list_distinguishes_cycle_from_weekly_window_with_the_same_rrule(): void
    {
        config(['features.availability_windows' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        foreach ([
            ['Тестовый недельный режим', StudentAvailabilityWindow::REPEAT_WEEKLY],
            ['Тестовый циклический режим', StudentAvailabilityWindow::REPEAT_CYCLE],
        ] as [$name, $mode]) {
            StudentAvailabilityWindow::create([
                'user_id' => User::factory()->create(['name' => $name])->getKey(),
                'source' => StudentAvailabilityWindow::SOURCE_CURATOR,
                'kind' => StudentAvailabilityWindow::KIND_ALLOW,
                'rrule' => 'FREQ=WEEKLY;BYDAY=SA',
                'repeat_mode' => $mode,
                'cycle_on_days' => 3,
                'cycle_off_days' => 2,
                'anchor_date' => $mode === StudentAvailabilityWindow::REPEAT_CYCLE ? '2026-12-01' : null,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
                'tzid' => 'Asia/Kolkata',
            ]);
        }
        $html = $this->get(StudentAvailabilityWindowResource::getUrl('index', panel: 'admin'))->assertOk()
            ->getContent();
        $document = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        $xpath = new DOMXPath($document);

        foreach ([
            ['Тестовый недельный режим', 'Каждую неделю'],
            ['Тестовый циклический режим', 'Цикл: можно 3 дн., нельзя 2 дн.'],
        ] as [$name, $label]) {
            $rows = $xpath->query("//tr[.//text()[normalize-space(.)='{$name}']]");
            $this->assertSame(1, $rows->length);
            $text = $rows->item(0)->textContent;
            $this->assertStringContainsString('FREQ=WEEKLY;BYDAY=SA', $text);
            $this->assertStringContainsString('Asia/Kolkata', $text);
            $this->assertStringContainsString('09:00', $text);
            $this->assertStringContainsString($label, $text);
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(ListStudentAvailabilityWindows::class);
        $records = $component->instance()->getTableRecords();
        $this->assertCount(2, $records);
        foreach ($records as $record) {
            $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($record->user->getAttributes()));
            // Individual action resolution still reads the normal unprojected record.
            $resolved = $component->instance()->getTableRecord((string) $record->id);
            $this->assertSame($record->user->name, $resolved->user->name);
            $this->assertArrayHasKey('email', $resolved->user->getAttributes());
            $this->assertSame($record->getAttributes(), $resolved->getAttributes());
        }
        $this->assertDatabaseCount('student_availability_windows', 2);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
