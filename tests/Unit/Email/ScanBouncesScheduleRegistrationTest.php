<?php

declare(strict_types=1);

namespace Tests\Unit\Email;

use App\Console\Concerns\SchedulesOvernightAndCrm;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

final class ScanBouncesScheduleRegistrationTest extends TestCase
{
    public function test_the_bounce_scan_event_is_hourly_nonoverlapping_and_single_server(): void
    {
        $eventMutex = $this->createMock(EventMutex::class);
        foreach (['create', 'exists', 'forget'] as $method) {
            $eventMutex->expects(self::never())->method($method);
        }

        $schedulingMutex = $this->createMock(SchedulingMutex::class);
        foreach (['create', 'exists'] as $method) {
            $schedulingMutex->expects(self::never())->method($method);
        }

        // Real Laravel event metadata, but no app boot and no cache or lock.
        $container = new Container;
        $container->instance(EventMutex::class, $eventMutex);
        $container->instance(SchedulingMutex::class, $schedulingMutex);
        $previousContainer = Container::getInstance();
        $previousSingleServer = Schedule::$alwaysOnOneServer;

        try {
            Container::setInstance($container);
            // A global default must not mask a missing flag on this event.
            Schedule::alwaysOnOneServer(false);
            $schedule = new Schedule;
            $registrar = new class
            {
                use SchedulesOvernightAndCrm;

                public function register(Schedule $schedule): void
                {
                    $this->scheduleOvernightMaintenance($schedule);
                }
            };

            $registrar->register($schedule);
            $events = array_values(array_filter(
                $schedule->events(),
                static fn (Event $event): bool => $event->description === 'mail-scan-bounces',
            ));

            self::assertCount(1, $events);
            $event = $events[0];

            self::assertSame('0 * * * *', $event->expression);
            self::assertTrue($event->withoutOverlapping);
            self::assertSame(10, $event->expiresAt);
            self::assertTrue($event->onOneServer);
        } finally {
            Schedule::alwaysOnOneServer($previousSingleServer);
            Container::setInstance($previousContainer);
        }
    }
}
