<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ZapisiBot\ZapisiPolls;
use App\Models\Group;
use App\Models\TelegramPoll;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ZapisiPollListReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_counts_voters_without_loading_answer_records(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['features.telegram_zapisi_bot' => false]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => Roles::ADMIN]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $group = Group::create(['name' => 'Учебная группа', 'telegram_chat_id' => '-100555']);
        $makePoll = fn (string $question): TelegramPoll => TelegramPoll::create([
            'group_id' => $group->id,
            'chat_id' => $group->telegram_chat_id,
            'question' => $question,
            'options' => ['Ответ A', 'Ответ B'],
            'allows_multiple' => true,
            'status' => TelegramPoll::STATUS_CLOSED,
        ]);
        $mixed = $makePoll('Учебный опрос с голосами');
        $withdrawn = $makePoll('Учебный опрос с отозванным голосом');
        $empty = $makePoll('Учебный опрос без ответов');

        foreach ([[0], [0, 1], []] as $i => $options) {
            $mixed->answers()->create(['telegram_user_id' => 100 + $i, 'option_ids' => $options]);
        }
        $withdrawn->answers()->create(['telegram_user_id' => 103, 'option_ids' => []]);

        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $this->get(ZapisiPolls::getUrl())
                ->assertOk()
                ->assertSee($mixed->question)
                ->assertSee($withdrawn->question)
                ->assertSee($empty->question);

            $queries = collect(DB::getQueryLog())->pluck('query')->map(
                fn (string $sql): string => str_replace(['"', chr(96)], '', strtolower($sql)),
            );
            $this->assertFalse($queries->contains(fn (string $sql): bool => preg_match(
                '/^\s*select\s+\*\s+from\s+telegram_poll_answers\b/i',
                $sql,
            ) === 1), 'The list should not load full answer records.');
            $this->assertTrue($queries->contains(fn (string $sql): bool => str_contains($sql, ' as voters')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        Livewire::test(ZapisiPolls::class)
            ->assertTableColumnStateSet('voters', 2, (string) $mixed->getKey())
            ->assertTableColumnStateSet('voters', 0, (string) $withdrawn->getKey())
            ->assertTableColumnStateSet('voters', 0, (string) $empty->getKey());
        Queue::assertNothingPushed();
    }
}
