<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ChatTimestamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class ChatTimestampTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Europe/Moscow']);
        Carbon::setTestNow(Carbon::parse('2030-01-02 12:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_full_and_short_labels_do_not_mutate_a_mutable_timestamp(): void
    {
        $at = Carbon::parse('2030-01-02 09:00', 'UTC');
        $original = $at->format('Y-m-d H:i:s e');
        $this->assertSame('02.01.2030 12:00', ChatTimestamp::full($at));
        $this->assertSame($original, $at->format('Y-m-d H:i:s e'));

        $this->assertSame('12:00', ChatTimestamp::label($at));
        $this->assertSame($original, $at->format('Y-m-d H:i:s e'));
    }

    public function test_immutable_timestamp_and_current_year_label_remain_unchanged(): void
    {
        $at = CarbonImmutable::parse('2030-02-03 09:00', 'UTC');
        $original = $at->format('Y-m-d H:i:s e');
        $this->assertSame('03.02, 12:00', ChatTimestamp::label($at));
        $this->assertSame('03.02.2030 12:00', ChatTimestamp::full($at));
        $this->assertSame($original, $at->format('Y-m-d H:i:s e'));
    }

    public function test_today_and_yesterday_follow_local_midnight_with_utc_timestamps(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-01-02 00:10', 'Europe/Moscow'));

        $this->assertSame('00:00', ChatTimestamp::label(Carbon::parse('2030-01-01 21:00', 'UTC')));
        $this->assertSame('вчера 23:59', ChatTimestamp::label(Carbon::parse('2030-01-01 20:59', 'UTC')));
    }

    public function test_display_formats_and_null_fallbacks_remain_unchanged(): void
    {
        $this->assertSame('вчера 12:00', ChatTimestamp::label(Carbon::parse('2030-01-01 09:00', 'UTC')));
        $this->assertSame('15.12.2029, 12:00', ChatTimestamp::label(Carbon::parse('2029-12-15 09:00', 'UTC')));
        $this->assertSame('15.12.2029 12:00', ChatTimestamp::full(Carbon::parse('2029-12-15 09:00', 'UTC')));
        $this->assertSame('', ChatTimestamp::label(null));
        $this->assertSame('', ChatTimestamp::full(null));
    }
}
