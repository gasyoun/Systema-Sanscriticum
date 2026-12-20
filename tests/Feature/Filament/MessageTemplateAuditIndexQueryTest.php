<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\MessageTemplate;
use App\Models\MessageTemplateAudit;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class MessageTemplateAuditIndexQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_trace_renders_author_emails_with_one_batched_lookup(): void
    {
        config()->set('features.crm_cockpit', true);
        $viewer = User::factory()->create(['role' => Roles::MANAGER]);
        $template = MessageTemplate::factory()->createQuietly(['title' => 'Тестовый шаблон']);
        $editors = User::factory()->count(8)->create(['role' => Roles::MANAGER]);
        foreach ($editors as $i => $editor) {
            MessageTemplateAudit::create([
                'message_template_id' => $template->id,
                'admin_id' => $editor->id,
                'admin_name' => 'Сохранённое имя '.($i + 1),
                'action' => MessageTemplateAudit::ACTION_UPDATED,
                'changes' => ['title' => ['до', 'после']],
                'created_at' => now()->subMinutes($i + 1),
            ]);
        }
        MessageTemplateAudit::create([
            'message_template_id' => $template->id,
            'admin_id' => null,
            'admin_name' => 'Система',
            'action' => MessageTemplateAudit::ACTION_CREATED,
            'changes' => ['title' => 'Системная запись'],
            'created_at' => now(),
        ]);

        Livewire::withoutLazyLoading();
        $this->actingAs($viewer);
        DB::enableQueryLog();
        try {
            $response = $this->get("/admin/message-templates/{$template->id}/edit");
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertOk()
            ->assertSee('История изменений')
            ->assertSee('Системная запись')
            ->assertSee('Название: до → после')
            ->assertSeeInOrder(['Сохранённое имя 1', 'Сохранённое имя 8']);
        foreach ($editors as $editor) {
            $response->assertSee($editor->email);
        }

        $editorIds = $editors->modelKeys();
        $editorReads = [];
        foreach ($queries as $query) {
            $sql = str_replace(['"', '`'], '', strtolower($query['query']));
            if (! preg_match('/^select .+ from users where users\.id\s*(?:=|in)\s*(.+)$/', $sql, $match)) {
                continue;
            }

            preg_match_all('/\b\d+\b/', explode(')', $match[1], 2)[0], $inlineIds);
            $queriedIds = array_map('intval', array_merge($inlineIds[0], $query['bindings']));
            if (array_intersect($queriedIds, $editorIds) !== []) {
                $editorReads[] = $sql;
            }
        }

        $this->assertCount(1, $editorReads, implode(PHP_EOL, $editorReads));
        $this->assertStringStartsWith('select id, email from users', $editorReads[0]);
    }
}
