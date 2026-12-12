<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\DictionaryWordResource\Pages\ListDictionaryWords;
use App\Filament\Resources\PaymentAuditResource\Pages\ListPaymentAudits;
use App\Filament\Resources\SrsCardResource\Pages\ListSrsCards;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminListPageSizeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN, 'is_admin' => true]));
    }

    public static function listPagesProvider(): array
    {
        return [
            'ListSrsCards' => [ListSrsCards::class],
            'ListDictionaryWords' => [ListDictionaryWords::class],
            'ListPaymentAudits' => [ListPaymentAudits::class],
        ];
    }

    #[Test]
    #[DataProvider('listPagesProvider')]
    public function the_table_renders_with_exact_allowed_pagination_page_options(string $pageClass): void
    {
        $component = Livewire::test($pageClass)->assertOk();
        $options = $component->instance()->getTable()->getPaginationPageOptions();

        $this->assertSame([10, 25, 50, 100], $options);
    }

    #[Test]
    #[DataProvider('listPagesProvider')]
    public function a_stale_all_page_size_in_the_session_gets_cleared_and_renders_finite_page_size(string $pageClass): void
    {
        $sessionKey = 'tables.'.md5($pageClass).'_per_page';
        session()->put($sessionKey, 'all');

        $component = Livewire::test($pageClass)->assertOk();

        $perPage = $component->instance()->getTableRecordsPerPage();
        $this->assertContains($perPage, [10, 25, 50, 100]);
        $this->assertNull(session()->get($sessionKey));
    }
}
