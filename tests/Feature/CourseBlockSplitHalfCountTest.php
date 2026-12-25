<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\CourseBlockParticipants;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Payment;
use App\Models\User;
use App\Services\CourseBlockParticipantsReport;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseBlockSplitHalfCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_halves_count_as_one_whole_block_in_the_summary_and_student_rows(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $course = Course::factory()->create(['title' => 'Учебный поток', 'is_active' => true]);
        CourseBlock::create(['course_id' => $course->id, 'number' => 1, 'title' => 'Проверочный блок']);
        $group = Group::create(['name' => 'Учебная группа']);
        $course->groups()->attach($group);
        [$both, $first, $second] = User::factory()->count(3)->create();
        $group->users()->attach([$both->id, $first->id, $second->id]);
        $pay = fn (User $student, string $tariff, string $status = 'paid') => Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id, 'course_id' => $course->id, 'amount' => 100,
            'tariff' => $tariff, 'status' => $status,
        ]));
        $pay($both, 'block_1_h1');
        $pay($both, 'block_1_h2');
        $pay($first, 'block_1_h1');
        $pay($first, 'block_1_h1');
        $pay($first, 'block_1_h2', 'pending');
        $pay($second, 'block_1_h2');

        $report = app(CourseBlockParticipantsReport::class)->forCourse($course);
        $students = collect($report['students'])->keyBy('id');
        $this->assertSame('whole', $students[$both->id]['blocks'][1]);
        $this->assertSame('half1', $students[$first->id]['blocks'][1]);
        $this->assertSame('half2', $students[$second->id]['blocks'][1]);
        $this->assertSame(3, $report['paid_any']);

        $response = $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]))
            ->get(CourseBlockParticipants::getUrl())->assertOk();
        $row = (new Crawler($response->getContent()))
            ->filterXPath('//tbody/tr[td[1][contains(., "Проверочный блок")]]')->first();
        $this->assertSame('1', $row->filter('td')->eq(2)->text());
        $this->assertSame('2', $row->filter('td')->eq(3)->text());
        $this->assertSame('2', $row->filter('td')->eq(4)->text());
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
