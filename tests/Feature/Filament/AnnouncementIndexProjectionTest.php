<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\AnnouncementResource\Pages\ListAnnouncements;
use App\Models\Announcement;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AnnouncementIndexProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_loads_only_table_fields_and_edit_still_loads_the_message(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $body = 'SYNTHETIC-BODY '.str_repeat('synthetic sample ', 1300);
        $ids = [];
        for ($i = 1; $i <= 8; $i++) {
            $ids[] = Announcement::query()->insertGetId([
                'title' => 'Announcement Sample '.$i,
                'preview' => 'Preview',
                'content' => $body,
                'is_published' => $i % 2 === 0,
                'send_to_email' => false,
                'send_to_telegram' => false,
                'send_to_vk' => false,
                'scheduled_at' => $i % 2 === 0 ? '2027-01-03 14:00:00' : null,
                'created_at' => '2026-12-0'.$i.' 12:00:00',
            ]);
        }

        DB::enableQueryLog();
        try {
            $this->get('/admin/announcements')
                ->assertOk()
                ->assertSeeInOrder(['Announcement Sample 8', 'Announcement Sample 1'])
                ->assertSeeText('В кабинете')
                ->assertSeeText('сразу')
                ->assertSeeText('03.01.2027')
                ->assertDontSee('SYNTHETIC-BODY');
            $selects = collect(DB::getQueryLog())->pluck('query')->filter(
                fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
                    && preg_match('/from [`"]announcements[`"]/i', $sql) === 1,
            );
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(2, $selects);
        $rows = Livewire::test(ListAnnouncements::class)->instance()->getTableRecords()->getCollection();
        $this->assertSame(array_reverse($ids), $rows->modelKeys());
        foreach ($rows as $row) {
            $this->assertSame([
                'id', 'title', 'is_published', 'send_to_email', 'send_to_telegram',
                'send_to_vk', 'scheduled_at', 'created_at',
            ], array_keys($row->getAttributes()));
        }
        Livewire::test(ListAnnouncements::class)
            ->searchTable('Announcement Sample 3')
            ->assertSee('Announcement Sample 3')
            ->assertDontSee('Announcement Sample 8');
        $this->get('/admin/announcements/'.$ids[7].'/edit')
            ->assertOk()
            ->assertSee('SYNTHETIC-BODY');

        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
