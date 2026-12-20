<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Filament\Resources\MessageTemplateResource;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessageTemplateDripStepListTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_list_displays_only_applicable_drip_steps(): void
    {
        config(['features.crm_cockpit' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::shouldReceive('disk')->never();
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $cases = [
            ['Учебный шаблон поддержки', MessageTemplate::CATEGORY_SUPPORT, MessageTemplate::DOZHIM_STEP_DAY3, true, '—'],
            ['Учебный шаблон дожима', MessageTemplate::CATEGORY_DOZHIM, MessageTemplate::DOZHIM_STEP_DAY3, true, 'День 3'],
            ['Учебный шаблон без шага', MessageTemplate::CATEGORY_DOZHIM, null, true, '—'],
            ['Учебный шаблон выключен', MessageTemplate::CATEGORY_DOZHIM, MessageTemplate::DOZHIM_STEP_DAY7, false, 'День 7'],
        ];
        foreach ($cases as [$title, $category, $step, $active]) {
            MessageTemplate::create([
                'title' => $title,
                'body' => 'Только синтетические данные для таблицы.',
                'category' => $category,
                'dozhim_step' => $step,
                'is_active' => $active,
            ]);
        }
        $html = $this->get(MessageTemplateResource::getUrl('index', [
            'tableSearch' => 'Учебный шаблон',
        ], panel: 'admin'))->assertOk()->getContent();

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);

        foreach ($cases as [$title, , , , $expected]) {
            $cells = $xpath->query(
                "//tr[.//text()[normalize-space(.)='{$title}']]"
                    ."//td[contains(concat(' ', normalize-space(@class), ' '), ' fi-table-cell-dozhim-step ')]",
            );
            $this->assertSame(1, $cells->length, $title);
            $this->assertSame($expected, trim($cells->item(0)->textContent), $title);
        }
        $this->assertDatabaseHas('message_templates', [
            'title' => 'Учебный шаблон поддержки',
            'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY3,
        ]);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
