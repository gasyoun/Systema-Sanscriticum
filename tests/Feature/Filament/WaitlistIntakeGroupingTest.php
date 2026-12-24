<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\WaitlistEntryResource;
use App\Models\Intake;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class WaitlistIntakeGroupingTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_named_intakes_render_as_two_sections_without_changing_label_order(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $first = Intake::create(['label' => 'Сентябрь 2027', 'target_year' => 2027, 'target_month' => 9]);
        $second = Intake::create(['label' => 'Сентябрь 2027', 'target_year' => 2027, 'target_month' => 9]);
        $other = Intake::create(['label' => 'Апрель 2027', 'target_year' => 2027, 'target_month' => 4]);

        $fixtures = [
            ['Первая заявка первого набора', $first->id],
            ['Заявка второго набора', $second->id],
            ['Вторая заявка первого набора', $first->id],
            ['Заявка апрельского набора', $other->id],
            ['Заявка без привязки', null],
        ];
        foreach ($fixtures as [$name, $intakeId]) {
            WaitlistEntry::create(['name' => $name, 'intake_id' => $intakeId]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(WaitlistEntryResource::getUrl('index', panel: 'admin'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        foreach ($fixtures as [$name]) {
            $response->assertSeeText($name);
        }
        $crawler = new Crawler($response->getContent());
        $headers = $crawler->filter('.fi-ta-group-header h4')
            ->each(fn (Crawler $heading): string => $heading->text());

        $this->assertSame([
            'Набор: Без набора',
            'Набор: Апрель 2027 · №'.$other->id,
            'Набор: Сентябрь 2027 · №'.$first->id,
            'Набор: Сентябрь 2027 · №'.$second->id,
        ], $headers);

        $normalized = collect($queries)->pluck('query')->map(
            fn (string $sql): string => strtolower(str_replace(['"', chr(96)], '', $sql)),
        );
        $this->assertCount(1, $normalized->filter(fn (string $sql): bool => str_contains(
            $sql, ' from intakes where intakes.id in ',
        )));
        $this->assertFalse($normalized->contains(fn (string $sql): bool => str_contains(
            $sql, ' from intakes where intakes.id = ? limit 1',
        )));
    }
}
