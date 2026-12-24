<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseWaitlistItemResource;
use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CourseWaitlistHeartsReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_reads_heart_counts_with_the_list_and_preserves_slug_counts(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $studentA = User::factory()->create();
        $studentB = User::factory()->create();
        $course = Course::factory()->create();
        foreach ([
            ['hearts-alpha', 'Проверочный курс А'],
            ['hearts-beta', 'Проверочный курс Б'],
            ['hearts-empty', 'Проверочный курс В'],
        ] as $rank => [$slug, $title]) {
            CourseWaitlistItem::create([
                'slug' => $slug,
                'course_title' => $title,
                'teacher_name' => 'Преподаватель фикстуры',
                'sort_order' => $rank,
            ]);
        }
        foreach ([
            [$studentA->id, null, 'hearts-alpha'],
            [$studentB->id, null, 'hearts-alpha'],
            [$studentA->id, null, 'hearts-beta'],
            [$studentA->id, null, 'hearts-other'],
            [$studentB->id, $course->id, null],
        ] as [$userId, $courseId, $slug]) {
            CourseFavorite::create(['user_id' => $userId, 'course_id' => $courseId, 'waitlist_slug' => $slug]);
        }

        $this->actingAs($manager);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(CourseWaitlistItemResource::getUrl(panel: 'admin'))->assertOk();
            $queries = array_map(
                static fn (array $entry): string => strtolower(str_replace(['"', chr(96)], '', $entry['query'])),
                DB::getQueryLog(),
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $counts = [];
        foreach ($xpath->query('//tr[td[contains(@class, "fi-table-cell-hearts")]]') as $row) {
            $title = $xpath->evaluate('normalize-space(./td[contains(@class, "fi-table-cell-course-title")])', $row);
            $counts[$title] = $xpath->evaluate('normalize-space(./td[contains(@class, "fi-table-cell-hearts")])', $row);
        }
        $this->assertSame(['Проверочный курс А' => '2', 'Проверочный курс Б' => '1', 'Проверочный курс В' => '0'], $counts);

        $heartReads = array_values(preg_grep('/\bfrom course_favorites\b/', $queries));
        $this->assertCount(1, $heartReads);
        $this->assertStringContainsString('from course_waitlist_items', $heartReads[0]);
    }
}
