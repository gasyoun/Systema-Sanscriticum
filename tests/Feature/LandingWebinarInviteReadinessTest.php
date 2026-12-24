<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\LandingPageResource\Pages\ListLandingPages;
use App\Models\LandingPage;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Готовность лендинга к шагам n8n-бота webinar_invite / webinar_recording:
 * шаг применим, только если у лендинга заполнена ссылка (см. LeadStepMailer).
 * В таблице «Лендинги» готовность видна колонками, без открытия карточки.
 */
class LandingWebinarInviteReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function landing(array $overrides = []): LandingPage
    {
        return LandingPage::create(array_merge([
            'title' => 'L',
            'slug' => 'l-'.uniqid(),
            'is_active' => true,
        ], $overrides));
    }

    /** @test */
    public function invite_ready_when_webinar_url_filled(): void
    {
        $landing = $this->landing(['webinar_url' => 'https://zoom.us/j/1']);

        $this->assertTrue($landing->canSendWebinarInvite());
    }

    /** @test */
    public function invite_not_ready_without_webinar_url(): void
    {
        $this->assertFalse($this->landing()->canSendWebinarInvite());
        $this->assertFalse($this->landing(['webinar_url' => ''])->canSendWebinarInvite());
    }

    /** @test */
    public function recording_ready_only_with_recording_url(): void
    {
        $ready = $this->landing(['webinar_recording_url' => 'https://rutube.ru/v/1']);
        $empty = $this->landing(['webinar_recording_url' => '']);

        $this->assertTrue($ready->canSendWebinarRecording());
        $this->assertFalse($empty->canSendWebinarRecording());
        $this->assertFalse($this->landing()->canSendWebinarRecording());
    }

    public function test_index_projects_readiness_fields_but_action_lookup_loads_full_landing(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $largeContent = [['type' => 'hero_block', 'data' => ['title' => str_repeat('Synthetic fixture ', 2000)]]];
        $landings = [];
        for ($i = 1; $i <= 8; $i++) {
            $landings[] = $this->landing([
                'title' => 'Fixture landing '.$i,
                'slug' => 'fixture-landing-'.$i,
                'content' => $largeContent,
                'description' => str_repeat('Synthetic description ', 500),
                'is_active' => $i % 2 === 0,
                'is_listed' => $i % 3 === 0,
                'webinar_url' => $i % 2 === 0 ? 'https://example.test/fixture-invite' : null,
                'webinar_recording_url' => $i % 3 === 0 ? 'https://example.test/fixture-recording' : '',
            ])->fresh();
        }

        DB::enableQueryLog();
        try {
            $this->get('/admin/landing-pages')->assertOk()
                ->assertSeeInOrder(['Fixture landing 1', 'Fixture landing 8'])
                ->assertSeeText('Инвайт готов')
                ->assertSeeText('Запись готова')
                ->assertSee('/promo/fixture-landing-1')
                ->assertSeeText('Дублировать');
            $selects = collect(DB::getQueryLog())->pluck('query')->filter(
                fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
                    && preg_match('/from [`"]landing_pages[`"]/i', $sql) === 1,
            );
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(2, $selects);
        $this->assertFalse($selects->contains(fn (string $sql): bool => preg_match('/select (?:[`"]landing_pages[`"]\.)?\*/i', $sql) === 1));

        $component = Livewire::test(ListLandingPages::class)->instance();
        $rows = $component->getTableRecords()->getCollection();
        $this->assertSame(collect($landings)->pluck('id')->all(), $rows->modelKeys());
        foreach ($landings as $landing) {
            $row = $rows->find($landing->id);
            $this->assertEqualsCanonicalizing([
                'id', 'title', 'slug', 'is_active', 'is_listed', 'webinar_url', 'webinar_recording_url',
            ], array_keys($row->getAttributes()));
            $this->assertSame($landing->title, $row->title);
            $this->assertSame($landing->slug, $row->slug);
            $this->assertSame($landing->is_active, $row->is_active);
            $this->assertSame($landing->is_listed, $row->is_listed);
            $this->assertSame($landing->canSendWebinarInvite(), $row->canSendWebinarInvite());
            $this->assertSame($landing->canSendWebinarRecording(), $row->canSendWebinarRecording());
            // Replicate and edit resolve the full record, not the paginated row.
            $this->assertSame($landing->getAttributes(), $component->getTableRecord((string) $landing->id)->getAttributes());
        }
        $component->selectedTableRecords = [(string) $landings[0]->id];
        $this->assertSame($landings[0]->getAttributes(), $component->getSelectedTableRecords()->first()->getAttributes());
        $this->assertSame(8, LandingPage::count());

        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
