<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\StudentAvailabilityController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use ReflectionMethod;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class StudentAvailabilitySaveNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_availability_save_redirect_notice_is_rendered_by_read_only_get(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        config(['features.availability_windows' => true, 'features.cabinet_hybrid' => false, 'features.cabinet_tour' => false]);
        $this->withoutVite();
        $student = User::factory()->create(['name' => 'Синтетический ученик']);
        Redis::shouldReceive('set')->with('activity:throttled:'.$student->id, '1', 'EX', 60, 'NX')->andReturn(false);
        $method = new ReflectionMethod(StudentAvailabilityController::class, 'store');
        $source = implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        // Read the exact redirect contract without invoking any write route.
        self::assertSame(1, preg_match("~return\\s+redirect\\(\\)->route\\('student\\.availability'\\)\\s*->with\\('([^']+)',\\s*'([^']+)'\\);~u", $source, $flash));
        self::assertSame('Окна доступности сохранены.', $flash[2]);
        $key = $flash[1];
        $message = $flash[2];
        $response = $this->actingAs($student)->withSession([$key => $message])->get(route('student.availability'))->assertOk()->assertViewIs('student.availability');
        $page = new Crawler($response->getContent());
        self::assertCount(112, $page->filter('[name^="days["]'));
        $notice = $page->filter('[role="status"]')->reduce(fn (Crawler $status) => str_contains($status->text(), $message));
        self::assertCount(1, $notice, 'The availability save redirect must render its confirmation exactly once.');
        self::assertCount(1, $notice->filter('button[aria-label="Закрыть"]'));
        self::assertSame('success', $key);
        $this->assertDatabaseCount('student_availability_windows', 0);
        $this->assertDatabaseCount('activity_events', 0);
        $this->assertDatabaseCount('user_sessions', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }
}
