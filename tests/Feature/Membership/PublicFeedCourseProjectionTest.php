<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Group;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublicFeedCourseProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_feed_reads_only_course_fields_needed_for_its_json(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config([
            'features.membership_public_feed' => true,
            'features.membership_top' => false,
            'features.membership_funnel_analytics' => true,
            'membership.club.course_slug' => 'fixture-club',
            'membership.public_feed.version' => 'projection-fixture',
            'membership.public_feed.window_start' => '2031-09-01',
            'membership.public_feed.window_end' => '2031-10-31',
            'membership.public_feed.membership_launch_date' => '2031-09-01',
            'membership.private_archives.archives' => [
                'fixture' => ['offer_course_slug' => 'fixture-excluded'],
            ],
        ]);

        $courseAttributes = [
            'description' => str_repeat('synthetic description ', 500),
            'teacher_notes' => str_repeat('synthetic notes ', 500),
            'audience' => str_repeat('synthetic audience ', 500),
        ];
        $club = Course::factory()->create($courseAttributes + ['title' => 'Синтетическое членство', 'slug' => 'fixture-club']);
        $basic = Tariff::create([
            'course_id' => $club->id,
            'title' => '',
            'type' => 'full',
            'price' => 101,
            'is_active' => true,
            'membership_months' => 1,
            'membership_tier' => MembershipTier::Basic,
        ]);
        $clubTariff = Tariff::create([
            'course_id' => $club->id,
            'title' => 'Синтетический клуб',
            'type' => 'full',
            'price' => 202,
            'is_active' => true,
            'membership_months' => 3,
            'membership_tier' => MembershipTier::Club,
        ]);
        $top = Tariff::create([
            'course_id' => $club->id,
            'title' => 'Синтетический верхний',
            'type' => 'full',
            'price' => 303,
            'is_active' => true,
            'membership_months' => 1,
            'membership_tier' => MembershipTier::Top,
        ]);
        Tariff::create([
            'course_id' => $club->id,
            'title' => 'Legacy fixture',
            'type' => 'full',
            'price' => 404,
            'is_active' => true,
            'membership_months' => 1,
        ]);

        $courses = collect();
        $tariffs = collect();
        foreach (range(1, 24) as $number) {
            $course = Course::factory()->create($courseAttributes + [
                'title' => sprintf('Курс витрины %02d', $number),
                'slug' => sprintf('fixture-course-%02d', $number),
            ]);
            $group = Group::create([
                'name' => sprintf('Группа %02d', $number),
                'status' => $number === 1 ? 'active' : 'forming',
                'planned_start_date' => '2031-09-20',
                'start_date_override' => $number === 1 ? '2031-09-08' : '2031-09-15',
            ]);
            $course->groups()->attach($group->id);
            if ($number === 1) {
                // Keep the existing earliest effective start used for an eligible course.
                $course->groups()->attach(Group::create([
                    'name' => 'Более ранняя группа',
                    'status' => 'forming',
                    'planned_start_date' => '2031-08-31',
                ])->id);
            }
            $courses->push($course);
            $tariffs->push(Tariff::create([
                'course_id' => $course->id,
                'title' => 'Синтетический тариф',
                'type' => 'block',
                'block_number' => 1,
                'price' => $number + 500.5,
                'is_active' => true,
            ]));
        }

        $inactiveTariff = Tariff::create([
            'course_id' => $courses[0]->id,
            'title' => 'Inactive tariff fixture',
            'type' => 'full',
            'price' => 123,
            'is_active' => false,
        ]);

        foreach (['fixture-hidden', 'fixture-inactive', 'fixture-excluded', 'fixture-archived', 'fixture-outside'] as $slug) {
            $course = Course::factory()->create([
                'slug' => $slug,
                'is_visible' => $slug !== 'fixture-hidden',
                'is_active' => $slug !== 'fixture-inactive',
            ]);
            $course->groups()->attach(Group::create([
                'name' => 'Excluded group '.$slug,
                'status' => $slug === 'fixture-archived' ? 'archived' : 'forming',
                'planned_start_date' => $slug === 'fixture-outside' ? '2032-01-01' : '2031-09-15',
            ])->id);
            Tariff::create([
                'course_id' => $course->id,
                'title' => 'Excluded tariff fixture',
                'type' => 'full',
                'price' => 456,
                'is_active' => true,
            ]);
        }

        $retrieved = [];
        Course::retrieved(static function (Course $course) use (&$retrieved): void {
            $retrieved[] = $course->getAttributes();
        });

        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->getJson(route('membership.feed.v1'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertJsonPath('schema', 'systema.membership-commerce-feed.v1')
            ->assertJsonPath('version', 'projection-fixture')
            ->assertJsonPath('window', ['starts_on' => '2031-09-01', 'ends_on' => '2031-10-31'])
            ->assertJsonCount(26, 'offers');
        $this->assertStringContainsString('max-age=300', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $offers = collect($response->json('offers'));
        $this->assertSame(
            [$tariffs[0]->id, $basic->id, $clubTariff->id, ...$tariffs->slice(1)->pluck('id')->all()],
            $offers->pluck('tariff_id')->all(),
        );
        $first = $offers[0];
        $this->assertSame([
            'id' => 'course-'.$courses[0]->slug.'-'.$tariffs[0]->id,
            'kind' => 'course',
            'title' => $courses[0]->title,
            'course_slug' => $courses[0]->slug,
            'tariff_id' => $tariffs[0]->id,
            'tier' => null,
            'term_months' => null,
            'starts_on' => '2031-08-31',
            'status' => 'forming',
            'price_rub' => 502,
            'checkout_urls' => [
                'samskrte' => route('checkout.show', $tariffs[0]).'?source_site=samskrte&campaign=autumn-2026',
                'samskrtam' => route('checkout.show', $tariffs[0]).'?source_site=samskrtam&campaign=autumn-2026',
            ],
            'position' => $courses[0]->id,
        ], $first);
        $this->assertSame('Основной', $offers[1]['title']);
        $this->assertSame('basic', $offers[1]['tier']);
        $this->assertSame(1, $offers[1]['term_months']);
        $this->assertSame(101, $offers[1]['price_rub']);
        $this->assertSame('Синтетический клуб', $offers[2]['title']);
        $this->assertSame('club', $offers[2]['tier']);
        $this->assertSame(3, $offers[2]['term_months']);
        $this->assertSame(202, $offers[2]['price_rub']);
        $this->assertNotContains($inactiveTariff->id, $offers->pluck('tariff_id')->all());
        $this->assertNotContains($top->id, $offers->pluck('tariff_id')->all());
        $firstRead = $retrieved;
        $firstQueries = DB::getQueryLog();

        $retrieved = [];
        DB::flushQueryLog();
        config(['features.membership_top' => true]);
        $withTop = $this->getJson(route('membership.feed.v1'))->assertOk()->assertJsonCount(27, 'offers');
        $topOffers = collect($withTop->json('offers'));
        $this->assertSame(
            [$tariffs[0]->id, $basic->id, $clubTariff->id, $top->id, ...$tariffs->slice(1)->pluck('id')->all()],
            $topOffers->pluck('tariff_id')->all(),
        );
        $this->assertSame('top', $topOffers[3]['tier']);
        $this->assertSame(303, $topOffers[3]['price_rub']);
        $secondRead = $retrieved;
        $secondQueries = DB::getQueryLog();

        $retrieved = [];
        DB::flushQueryLog();
        config([
            'membership.club.course_slug' => 'missing-fixture',
            'membership.public_feed.window_start' => '2040-09-01',
            'membership.public_feed.window_end' => '2040-10-31',
        ]);
        $empty = $this->getJson(route('membership.feed.v1'))->assertOk()->assertJsonCount(0, 'offers');
        $this->assertSame([], $retrieved);
        $emptyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach (array_merge($firstQueries, $secondQueries, $emptyQueries) as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
        }

        foreach ([$firstRead, $secondRead] as $courseRows) {
            $this->assertCount(25, $courseRows);
            foreach ($courseRows as $course) {
                $this->assertSame(['id', 'title', 'slug'], array_keys($course));
            }
        }
    }
}
