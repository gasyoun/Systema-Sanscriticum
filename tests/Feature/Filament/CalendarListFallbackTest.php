<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\CalendarPage;
use App\Filament\Resources\ScheduleResource;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CalendarListFallbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_calendar_links_to_schedule_without_javascript(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'filament-calendar@example.test']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $scheduleUrl = ScheduleResource::getUrl('index');

        $response = $this->get(CalendarPage::getUrl())->assertOk()->assertSeeText('Календарь расписания');
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $links = $xpath->query('//main//a[normalize-space(.)="Список занятий"]');

        $this->assertCount(1, $links);
        $this->assertSame($scheduleUrl, $links->item(0)->getAttribute('href'));
        $this->assertSame('Для календаря нужен JavaScript. Занятия можно посмотреть списком.', $xpath->evaluate('normalize-space(//main//noscript)'));
        $this->assertSame(1, $xpath->query('//main//*[contains(concat(" ", normalize-space(@class), " "), " filament-fullcalendar ")]')->length);
        $this->get($scheduleUrl)->assertOk();
        $this->assertDatabaseCount('schedules', 0);
    }
}
