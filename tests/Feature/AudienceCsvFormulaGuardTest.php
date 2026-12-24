<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportContact;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\ClubDmWave;
use App\Services\Telegram\MadelineClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AudienceCsvFormulaGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/telegram-folder-audience'));
        File::deleteDirectory(storage_path('app/testing/audience-formula-guard'));
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_telegram_folder_export_neutralizes_a_formula_shaped_name(): void
    {
        $this->fakeFolderClient('=1+1');

        $this->artisan('telegram-folder:audience', ['folder' => 'Кашмир'])->assertSuccessful();

        $csv = $this->folderCsv();
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(';=1+1;', $csv);
    }

    public function test_telegram_folder_export_keeps_an_ordinary_name_unchanged(): void
    {
        $this->fakeFolderClient('Анна');

        $this->artisan('telegram-folder:audience', ['folder' => 'Кашмир'])->assertSuccessful();

        $csv = $this->folderCsv();
        $this->assertStringContainsString('Анна', $csv);
        $this->assertStringNotContainsString("'Анна", $csv);
    }

    public function test_club_wave_prepare_neutralizes_a_formula_shaped_name(): void
    {
        $this->prepareClubWave('=1+1');

        $cohort = File::get(storage_path('app/testing/audience-formula-guard/cohort.csv'));
        $this->assertStringContainsString("'=1+1", $cohort);
        $this->assertStringNotContainsString(',=1+1', $cohort);
    }

    public function test_club_wave_prepare_keeps_an_ordinary_name_unchanged(): void
    {
        $this->prepareClubWave('Иванов Иван');

        $cohort = File::get(storage_path('app/testing/audience-formula-guard/cohort.csv'));
        $this->assertStringContainsString('Иванов Иван', $cohort);
        $this->assertStringNotContainsString("'Иванов Иван", $cohort);
    }

    private function fakeFolderClient(string $firstName): void
    {
        $client = new class($firstName)
        {
            public object $messages;

            public object $users;

            public function __construct(string $firstName)
            {
                $this->messages = new class
                {
                    public function getDialogFilters(): array
                    {
                        return ['_' => 'messages.dialogFilters', 'filters' => [[
                            '_' => 'dialogFilter',
                            'id' => 7,
                            'title' => ['_' => 'textWithEntities', 'text' => 'Кашмир', 'entities' => []],
                            'pinned_peers' => [],
                            'include_peers' => [
                                ['_' => 'inputPeerUser', 'user_id' => 1, 'access_hash' => 11],
                            ],
                            'exclude_peers' => [],
                        ]]];
                    }
                };
                $this->users = new class($firstName)
                {
                    public function __construct(private string $firstName) {}

                    public function getUsers(array $params): array
                    {
                        return array_map(fn (array $input): array => [
                            '_' => 'user',
                            'id' => $input['user_id'],
                            'first_name' => $this->firstName,
                            'username' => 'folder-user',
                        ], $params['id']);
                    }
                };
            }
        };

        $this->app->instance(MadelineClientFactory::class, new class($client) extends MadelineClientFactory
        {
            public function __construct(private object $fake) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function open(?string $clientClass = null, ?string $sessionPath = null): object
            {
                return $this->fake;
            }
        });
    }

    private function folderCsv(): string
    {
        $files = File::files(storage_path('app/telegram-folder-audience'));
        $this->assertCount(1, $files);

        return File::get($files[0]->getPathname());
    }

    private function prepareClubWave(string $name): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $course = Course::factory()->create(['slug' => 'audience-club-wave', 'is_active' => true]);
        $club = Course::factory()->create(['slug' => 'club', 'is_active' => true]);
        Tariff::factory()->create([
            'course_id' => $club->id,
            'price' => 2000,
            'is_active' => true,
            'membership_months' => 1,
            'membership_tier' => 'club',
        ]);
        $support = TelegramSupportAccount::create([
            'name' => 'support',
            'session_path' => 'storage/app/testing/support-session',
            'is_enabled' => true,
        ]);
        $base = storage_path('app/testing/audience-formula-guard');
        File::deleteDirectory($base);
        config([
            'club_dm.enabled' => true,
            'club_dm.months' => 6,
            'club_dm.account_name' => 'support',
            'club_dm.cohort_path' => $base.'/cohort.csv',
            'club_dm.state_path' => $base.'/state.json',
            'club_dm.excluded_path' => $base.'/excluded.csv',
            'membership.club.course_slug' => 'club',
        ]);

        $user = User::factory()->create([
            'name' => $name,
            'wants_messenger_announcements' => true,
        ]);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 5000,
            'tariff' => 'full',
            'status' => 'paid',
            'is_conditional' => false,
        ]);
        $chat = TelegramSupportChat::create([
            'telegram_chat_id' => 200000 + $user->id,
            'linked_user_id' => $user->id,
            'type' => 'private',
            'first_seen_at' => now()->subDays(10),
            'last_message_at' => now()->subDay(),
        ]);
        $contact = TelegramSupportContact::create([
            'telegram_user_id' => 200000 + $user->id,
            'telegram_support_chat_id' => $chat->id,
            'linked_user_id' => $user->id,
            'name' => $user->name,
            'first_seen_at' => now()->subDays(10),
            'first_inbound_at' => now()->subDays(10),
        ]);
        TelegramSupportMessage::create([
            'telegram_support_account_id' => $support->id,
            'telegram_support_chat_id' => $chat->id,
            'telegram_support_contact_id' => $contact->id,
            'telegram_chat_id' => $chat->telegram_chat_id,
            'telegram_message_id' => 500001,
            'direction' => 'incoming',
            'role' => 'user',
            'text' => 'Намасте!',
            'sent_at' => now()->subDay(),
        ]);

        app(ClubDmWave::class)->prepare();
    }
}
