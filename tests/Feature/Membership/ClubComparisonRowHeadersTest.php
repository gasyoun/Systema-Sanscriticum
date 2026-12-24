<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class ClubComparisonRowHeadersTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('aiModes')]
    public function test_comparison_identifies_features_as_row_headers(bool $withAi, int $rowCount): void
    {
        Http::preventStrayRequests();
        Course::factory()->create(['slug' => (string) config('membership.club.course_slug', 'club')]);

        config([
            'features.club_membership' => true,
            'features.membership_three_tier_offer' => true,
            'features.lesson_ai' => $withAi,
        ]);

        $response = $this->get('/klub')->assertOk()->assertViewIs('shop.club-three-tier');
        $this->assertGuest();

        $page = new Crawler($response->getContent());
        $table = $page->filter('section[aria-labelledby="kl-what"] table.kl-table');
        $this->assertCount(1, $table);
        $this->assertSame(
            ['Возможность', 'Чандала', 'Шикша', 'Арий'],
            $table->filter('thead th')->each(static fn (Crawler $header): string => $header->text()),
        );

        $rows = $table->filter('tbody tr');
        $this->assertCount($rowCount, $rows);
        $features = [];
        foreach ($rows as $node) {
            $row = new Crawler($node);
            $header = $row->filter('th[scope="row"]');
            $this->assertCount(1, $header, 'A feature label must be a native row header.');
            $this->assertSame($node->firstElementChild, $header->getNode(0));
            $cells = $row->filter('td');
            $this->assertSame(['Чандала', 'Шикша', 'Арий'], $cells->extract(['data-label']));
            $features[$header->text()] = $cells->each(static fn (Crawler $cell): string => $cell->text());
        }

        $this->assertSame(['1', '3', '6'], $features['Открытые уроки других курсов — мест в месяц'] ?? []);
        $this->assertSame($withAi, array_key_exists('Пробные запросы к ИИ Сократу — один раз', $features));
    }

    /** @return array<string, array{bool, int}> */
    public static function aiModes(): array
    {
        return [
            'AI off' => [false, 8],
            'AI on' => [true, 11],
        ];
    }
}
