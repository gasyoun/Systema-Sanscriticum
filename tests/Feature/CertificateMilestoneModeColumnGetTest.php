<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource;
use App\Filament\Resources\CourseResource\RelationManagers\CertificateMilestonesRelationManager;
use App\Models\CertificateMilestone;
use App\Models\Course;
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
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CertificateMilestoneModeColumnGetTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_table_marks_manual_milestone_as_not_automatic(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::shouldReceive('disk')->never();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $course = Course::factory()->create(['title' => 'Учебный курс для каталога шаблонов']);
        $modes = [
            ['Ручная проверочная веха', CertificateMilestone::TRIGGER_MANUAL, 'sanka', true, true, 'danger'],
            ['Автоматическая проверочная веха', CertificateMilestone::TRIGGER_BLOCK, 'gasuns', true, true, 'success'],
            ['Веха с выключенным авто', CertificateMilestone::TRIGGER_BLOCK, 'gasuns', false, true, 'danger'],
            ['Неактивная с сохранённым авто', CertificateMilestone::TRIGGER_BLOCK, 'gasuns', true, false, 'success'],
        ];
        foreach ($modes as $index => [$title, $trigger, $template, $auto, $active]) {
            $course->certificateMilestones()->create([
                'title' => $title,
                'trigger_type' => $trigger,
                'template' => $template,
                'start_block' => $trigger === CertificateMilestone::TRIGGER_BLOCK ? 2 * $index - 1 : null,
                'end_block' => $trigger === CertificateMilestone::TRIGGER_BLOCK ? 2 * $index : null,
                'auto_issue_enabled' => $auto,
                'is_active' => $active,
            ]);
        }

        $tab = array_search(CertificateMilestonesRelationManager::class, CourseResource::getRelations(), true);
        $this->assertNotFalse($tab);
        Livewire::withoutLazyLoading();

        $html = $this->get(CourseResource::getUrl('edit', [
            'record' => $course,
            'activeRelationManager' => $tab,
        ]))->assertOk()
            ->assertSeeText('Роспись: Гасунс')
            ->assertSeeText('Роспись: Санка')
            ->getContent();

        $document = new DOMDocument;
        $wasInternal = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($wasInternal);
        }
        $xpath = new DOMXPath($document);

        foreach ($modes as [$title, , , , , $color]) {
            $nodes = $xpath->query(
                "//tr[.//text()[normalize-space(.)='{$title}']]"
                    ."//td[contains(concat(' ', normalize-space(@class), ' '), ' fi-table-cell-auto-issue-enabled ')]"
                    ."//*[contains(concat(' ', normalize-space(@class), ' '), ' fi-color-{$color} ')]",
            );
            $this->assertSame(1, $nodes->length, $title);
        }
        $manual = $course->certificateMilestones()->where('trigger_type', CertificateMilestone::TRIGGER_MANUAL)->sole();
        $this->assertTrue($manual->auto_issue_enabled);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
