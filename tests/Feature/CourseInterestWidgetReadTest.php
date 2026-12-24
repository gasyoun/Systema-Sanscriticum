<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseInterestRequestResource;
use App\Filament\Widgets\CourseInterestByCourseWidget;
use App\Models\Course;
use App\Models\CourseInterestRequest;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CourseInterestWidgetReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_widget_reads_one_grouped_interest_aggregate_with_the_same_counters(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $course = Course::factory()->create(['title' => 'Учебный курс', 'revive_threshold' => 2]);
        $transfer = Course::factory()->create(['title' => 'Только переводы']);
        $empty = Course::factory()->create(['title' => 'Без заявок']);
        foreach ([
            CourseInterestRequest::INTENT_JOIN,
            CourseInterestRequest::INTENT_JOIN,
            CourseInterestRequest::INTENT_RECORDING,
            CourseInterestRequest::INTENT_REVIVE,
            CourseInterestRequest::INTENT_REVIVE,
            CourseInterestRequest::INTENT_TRANSFER,
        ] as $intent) {
            CourseInterestRequest::create([
                'course_id' => $course->id,
                'intent' => $intent,
                'status' => CourseInterestRequest::STATUS_DONE,
            ]);
        }
        CourseInterestRequest::create([
            'course_id' => $transfer->id,
            'intent' => CourseInterestRequest::INTENT_TRANSFER,
        ]);
        CourseInterestRequest::create([
            'course_title' => 'Анонс без карточки',
            'intent' => CourseInterestRequest::INTENT_JOIN,
        ]);

        $this->get(CourseInterestRequestResource::getUrl('index'))->assertOk();

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $widget = Livewire::test(CourseInterestByCourseWidget::class)
                ->assertSuccessful()
                ->assertCanSeeTableRecords([$course, $transfer])
                ->assertCanNotSeeTableRecords([$empty])
                ->assertSee('Порог достигнут!')
                ->assertDontSee('Анонс без карточки');
            $query = collect(DB::getQueryLog())->pluck('query')->first(
                fn (string $sql): bool => str_contains(strtolower($sql), 'join_count')
                    && str_contains(strtolower($sql), 'course_interest_requests'),
            );
            $this->assertIsString($query);

            $normalized = strtolower(str_replace(['"', '`'], '', $query));
            $this->assertStringContainsString(
                'select courses.id, courses.title, courses.revive_threshold, interest_counts.join_count, interest_counts.recording_count, interest_counts.revive_count',
                $normalized,
            );
            $this->assertStringNotContainsString('courses.*', $normalized);
            $this->assertSame(1, preg_match_all('/\bfrom\s+["\x60]?course_interest_requests\b/i', $query));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $key = (string) $course->getKey();
        $widget->assertTableColumnStateSet('join_count', 2, $key)
            ->assertTableColumnStateSet('recording_count', 1, $key)
            ->assertTableColumnStateSet('revive_count', 2, $key)
            ->assertTableColumnStateSet('interests_total', '5', $key)
            ->assertTableColumnStateSet('interests_total', '0', (string) $transfer->getKey());

        Queue::assertNothingPushed();
    }
}
