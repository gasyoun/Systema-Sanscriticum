<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use App\Models\VacationResumeNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VacationResumeGroupScopeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('selectors')]
    public function test_the_dry_run_counts_attendance_alerts_only_for_selected_groups(?string $selector, int $expected): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 20:00', 'Europe/Moscow'));
        Http::fake();
        Mail::fake();
        Queue::fake();
        $selected = $this->group('selected', 4, true);
        $this->group('neighbour', 4, true);
        $this->group('empty-roster', 0, false);
        $this->group('zero-attendance', 4, false);

        $options = ['--dry-run' => true];
        if ($selector !== null) {
            $options['--group'] = $selector === 'id' ? (string) $selected->getKey() : $selector;
        }

        $this->assertSame(0, Artisan::call('groups:announce-resume', $options));
        $output = Artisan::output();
        $this->assertStringContainsString('dry-run: отправок не было', $output);
        if ($expected === 0) {
            $this->assertStringNotContainsString('явка-алертов ушло бы:', $output);
        } else {
            $this->assertStringContainsString("явка-алертов ушло бы: {$expected}", $output);
        }

        $this->assertSame(0, VacationResumeNotice::query()->count());
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public static function selectors(): array
    {
        return [
            'id' => ['id', 1],
            'slug' => ['selected', 1],
            'existing group with no audience' => ['empty-roster', 0],
            'existing group with zero attendance' => ['zero-attendance', 0],
            'unknown slug' => ['does-not-exist', 0],
            'no filter' => [null, 2],
        ];
    }

    private function group(string $slug, int $rosterSize, bool $hasAttendance): Group
    {
        $group = Group::create(['name' => $slug, 'slug' => $slug, 'status' => 'active']);
        $previousStart = now()->subDays(30);
        $resumeStart = now()->subDay();
        Schedule::create(['group_id' => $group->id, 'title' => 'Lesson', 'start' => $previousStart, 'end' => $previousStart->copy()->addHour()]);
        $resume = Schedule::create(['group_id' => $group->id, 'title' => 'Lesson', 'start' => $resumeStart, 'end' => $resumeStart->copy()->addHour()]);

        for ($i = 0; $i < $rosterSize; $i++) {
            $user = User::factory()->create();
            $user->activeGroups()->attach($group->id);
            if ($hasAttendance && $i === 0) {
                $resume->attendances()->create([
                    'user_id' => $user->id,
                    'zoom_participant_uuid' => 'uuid-'.$user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'joined_at' => $resumeStart,
                    'duration_seconds' => 3600,
                ]);
            }
        }

        return $group;
    }
}
