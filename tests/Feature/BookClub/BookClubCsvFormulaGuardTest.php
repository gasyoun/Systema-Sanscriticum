<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Filament\Resources\BookClubOrderResource\Pages\ListBookClubOrders;
use App\Models\Book;
use App\Models\BookClubOrder;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class BookClubCsvFormulaGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_export_neutralizes_a_formula_shaped_recipient_name(): void
    {
        $this->enableBookClub();
        $this->order('=1+1');

        $csv = $this->adminExport();

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(';=1+1;', $csv);
        $this->assertStringContainsString("'+79001234567", $csv);
    }

    public function test_admin_export_keeps_an_ordinary_recipient_name_unchanged(): void
    {
        $this->enableBookClub();
        $this->order('Иванов Иван');

        $csv = $this->adminExport();

        $this->assertStringContainsString('Иванов Иван', $csv);
        $this->assertStringNotContainsString("'Иванов Иван", $csv);
    }

    public function test_shipment_export_neutralizes_a_formula_shaped_recipient_name(): void
    {
        $this->order('=1+1');
        $out = storage_path('app/testing-book-club-formula-guard');
        File::deleteDirectory($out);

        $this->artisan('book-club:export-shipment', [
            '--country' => 'pickup',
            '--out' => $out,
        ])->assertExitCode(0);

        $csv = File::get($out.'/pickup.csv');
        File::deleteDirectory($out);

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(',=1+1,', $csv);
        $this->assertStringContainsString("'+79001234567", $csv);
    }

    public function test_shipment_export_keeps_an_ordinary_recipient_name_unchanged(): void
    {
        $this->order('Иванов Иван');
        $out = storage_path('app/testing-book-club-formula-plain');
        File::deleteDirectory($out);

        $this->artisan('book-club:export-shipment', [
            '--country' => 'pickup',
            '--out' => $out,
        ])->assertExitCode(0);

        $csv = File::get($out.'/pickup.csv');
        File::deleteDirectory($out);

        $this->assertStringContainsString('Иванов Иван', $csv);
        $this->assertStringNotContainsString("'Иванов Иван", $csv);
    }

    private function enableBookClub(): void
    {
        config(['features.book_club_shop' => true, 'features.book_club_delivery' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function order(string $recipient): BookClubOrder
    {
        $book = Book::query()->where('slug', 'shkolnye-lekcii')->firstOrFail();

        return BookClubOrder::create([
            'mode' => BookClubOrder::MODE_PICKUP,
            'status' => BookClubOrder::STATUS_PAID,
            'book_id' => $book->id,
            'books_count' => 1,
            'recipient_name' => $recipient,
            'phone' => '+79001234567',
            'planeta_email' => 'backer@example.test',
            'amount' => 1000,
            'delivery_amount' => 0,
        ]);
    }

    private function adminExport(): string
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $component = Livewire::actingAs($admin)
            ->test(ListBookClubOrders::class)
            ->callAction('exportCsv');

        return base64_decode((string) ($component->effects['download']['content'] ?? ''));
    }
}
