<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramSupport;

use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportContact;
use App\Services\TelegramSupport\SupportContactUserAutoLinker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SupportQueryCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_linker_checks_each_user_column_once_for_many_contacts(): void
    {
        foreach ([7101, 7102, 7103, 7104] as $id) {
            $chat = TelegramSupportChat::create(['telegram_chat_id' => $id, 'type' => 'private']);
            TelegramSupportContact::create([
                'telegram_support_chat_id' => $chat->id,
                'telegram_user_id' => $id,
                'username' => 'unknown_'.$id,
            ]);
        }

        Schema::partialMock()
            ->shouldReceive('hasColumn')
            ->twice()
            ->andReturnTrue();

        $result = app(SupportContactUserAutoLinker::class)->linkUnlinkedContacts();

        $this->assertSame(0, $result['linked']);
    }

    public function test_pending_reply_lookup_has_its_index(): void
    {
        $this->assertTrue(Schema::hasIndex(
            'telegram_support_messages',
            ['direction', 'telegram_message_id'],
        ));
    }
}
