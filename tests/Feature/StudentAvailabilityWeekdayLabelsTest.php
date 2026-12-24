<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class StudentAvailabilityWeekdayLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekdays_are_visible_in_russian_without_changing_the_form_keys(): void
    {
        Http::preventStrayRequests();
        config(['features.availability_windows' => true]);
        $student = User::factory()->create();

        $response = $this->actingAs($student)->get('/dvaram/availability')->assertOk();
        $page = new Crawler($response->getContent());
        $form = $page->filter('form[action="'.route('student.availability.store').'"]');
        $this->assertCount(1, $form);
        $this->assertSame('POST', $form->attr('method'));
        $this->assertCount(112, $form->filter('[name^="days["]'));

        foreach ([
            'MO' => ['Пн', 'Понедельник'],
            'TU' => ['Вт', 'Вторник'],
            'WE' => ['Ср', 'Среда'],
            'TH' => ['Чт', 'Четверг'],
            'FR' => ['Пт', 'Пятница'],
            'SA' => ['Сб', 'Суббота'],
            'SU' => ['Вс', 'Воскресенье'],
        ] as $day => [$short, $full]) {
            foreach ([0, 1] as $slot) {
                $control = $form->filter('input[name="days['.$day.']['.$slot.'][enabled]"]');
                $this->assertCount(1, $control);
                $this->assertSame($full.', интервал '.($slot + 1).': Включить интервал', $control->attr('aria-label'));
                $visibleLabel = $control->ancestors()->filter('label')->first()->filter('span');
                $this->assertSame($slot === 0 ? $short : '', $visibleLabel->text(), "Visible weekday label for {$day}.");
            }
        }

        $this->assertDatabaseCount('student_availability_windows', 0);
    }
}
