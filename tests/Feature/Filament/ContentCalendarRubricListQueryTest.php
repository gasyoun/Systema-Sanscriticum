<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ContentCalendarRubricResource;
use App\Models\ContentCalendarRubric;
use App\Models\ContentCalendarSlot;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContentCalendarRubricListQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_loads_queue_aggregates_without_separate_queries_for_each_rubric(): void
    {
        Http::preventStrayRequests();
        config(['features.content_calendar' => true]);
        $this->travelTo(Carbon::parse('2030-01-15 12:00:00', 'Europe/Moscow'));

        for ($i = 1; $i <= 8; $i++) {
            $rubric = ContentCalendarRubric::query()->create([
                'name' => 'Учебная рубрика '.$i,
                'schedule' => [['days' => [2], 'time' => '18:00']],
            ]);
            if ($i % 2 === 1) {
                $this->insertSlots($rubric->id);
            }
        }

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(ContentCalendarRubricResource::getUrl('index'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $this->assertSame(8, $xpath->query('//table/tbody/tr[td[contains(@class, "fi-table-cell-queue")]]')->length);

        $populated = ['queue' => '2', 'drafts' => '3', 'queue-until' => '18.01.2030 17:00', 'next-free' => '22.01.2030 18:00'];
        $empty = ['queue' => '0', 'drafts' => '0', 'queue-until' => 'очередь пуста', 'next-free' => '15.01.2030 18:00'];
        foreach ([1 => $populated, 2 => $empty, 7 => $populated, 8 => $empty] as $i => $expected) {
            $row = '//table/tbody/tr[td[contains(@class, "fi-table-cell-name") and normalize-space(.) = "Учебная рубрика '.$i.'"]]';
            foreach ($expected as $column => $text) {
                $this->assertSame($text, $xpath->evaluate('normalize-space(string('.$row.'/td[contains(concat(" ", normalize-space(@class), " "), " fi-table-cell-'.$column.' ")]))'));
            }
        }

        $standaloneSlotAggregates = array_filter($queries, static function (array $query): bool {
            $sql = str_replace(['"', chr(96)], '', $query['query']);

            return preg_match('/^select (?:count\(\*\)|max\(publish_at\)) as aggregate from content_calendar_slots\b/i', $sql) === 1;
        });
        $this->assertCount(0, $standaloneSlotAggregates);
    }

    private function insertSlots(int $rubricId): void
    {
        $slots = [
            [ContentCalendarSlot::STATUS_SCHEDULED, '2030-01-14 17:00:00'],
            [ContentCalendarSlot::STATUS_SCHEDULED, '2030-01-15 12:00:00'],
            [ContentCalendarSlot::STATUS_SCHEDULED, '2030-01-15 18:00:00'],
            [ContentCalendarSlot::STATUS_SCHEDULED, '2030-01-18 17:00:00'],
            [ContentCalendarSlot::STATUS_SCHEDULED, null],
            [ContentCalendarSlot::STATUS_PUBLISHED, '2030-01-20 17:00:00'],
            [ContentCalendarSlot::STATUS_CANCELED, '2030-01-22 18:00:00'],
            [ContentCalendarSlot::STATUS_DRAFT, null],
            [ContentCalendarSlot::STATUS_KEPT, null],
            [ContentCalendarSlot::STATUS_EMPTY, null],
        ];

        DB::table('content_calendar_slots')->insert(array_map(fn (array $slot) => [
            'rubric_id' => $rubricId,
            'slot_date' => substr($slot[1] ?? '2030-01-15', 0, 10),
            'status' => $slot[0],
            'publish_at' => $slot[1],
        ], $slots));
    }
}
