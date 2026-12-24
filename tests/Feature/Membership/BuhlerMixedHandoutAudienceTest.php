<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;

/** Role-level regression for the legacy mixed pupil/staff cabinet document. */
final class BuhlerMixedHandoutAudienceTest extends MembershipTestCase
{
    private const MIXED = 'buhler-metodichka-buhler-v1-uprazhneniia-2026';

    private const HEADING = 'Ключи ⟦MG-виза⟧';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'features.membership_three_tier_offer' => true,
            'features.membership_tiered' => true,
            'features.membership_advanced_features' => true,
            'features.membership_top' => true,
        ]);

        $pupil = User::factory()->create();
        $this->payClub($pupil, 1, MembershipTier::Club);
        $this->actingAs($pupil);
    }

    public function test_pupil_index_data_never_contains_mixed_document_staff_section(): void
    {
        $grouped = $this->get('/dvaram/metodichki')->assertOk()->viewData('grouped');

        $mixed = collect($grouped)->collapse()->firstWhere('slug', self::MIXED);

        $this->assertFalse(
            $this->hasStaffSection((string) ($mixed['markdown'] ?? '')),
            'The student index must not receive the staff-only section in its view data.',
        );
    }

    public function test_pupil_search_does_not_index_staff_section(): void
    {
        $grouped = $this->get('/dvaram/metodichki?q='.rawurlencode(self::HEADING))
            ->assertOk()->viewData('grouped');

        $this->assertFalse(
            collect($grouped)->collapse()->contains('slug', self::MIXED),
            'Searching an exact staff-section heading must not reveal a match for the mixed document.',
        );
    }

    public function test_pupil_direct_detail_either_hides_mixed_document_or_renders_only_a_safe_split(): void
    {
        $response = $this->get('/dvaram/metodichki/'.self::MIXED);

        if ($response->getStatusCode() === 404) {
            $response->assertNotFound();

            return;
        }

        $response->assertOk();

        $this->assertFalse(
            $this->hasStaffSection((string) ($response->viewData('doc')['markdown'] ?? ''))
                || $this->hasStaffSection((string) $response->getContent()),
            'The direct pupil route must neither pass nor render the original mixed staff section.',
        );
    }

    private function hasStaffSection(string $content): bool
    {
        $normalize = static function (string $text): string {
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = str_replace(['**', '__', '*', '`'], '', $text);

            return preg_replace('/\s+/u', ' ', trim($text)) ?? '';
        };

        $observed = $normalize($content);
        if (str_contains($observed, self::HEADING)) {
            return true;
        }

        // Read probes from the existing source; no answer text is included in the test
        // or printed on failure. This also catches deleting just the heading.
        $payload = json_decode(file_get_contents(resource_path('data/metodichki.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = collect($payload['items'])->firstWhere('slug', self::MIXED)['markdown'] ?? '';
        $parts = explode('## '.self::HEADING, $source, 2);
        $section = preg_split('/^## /m', $parts[1] ?? '', 2)[0] ?? '';
        foreach (preg_split('/\R{2,}/', trim($section)) ?: [] as $paragraph) {
            $probe = $normalize($paragraph);
            if (mb_strlen($probe) >= 65 && str_contains($observed, $probe)) {
                return true;
            }
        }

        return false;
    }

    public function test_temporary_containment_removes_exactly_one_catalog_entry(): void
    {
        $payload = json_decode(file_get_contents(resource_path('data/metodichki.json')), true, 512, JSON_THROW_ON_ERROR);
        $all = collect($payload['items'])->pluck('slug')->sort()->values();
        $this->assertSame(1, $all->filter(fn (string $slug): bool => $slug === self::MIXED)->count());
        $expected = $all->reject(fn (string $slug): bool => $slug === self::MIXED)->values();

        $index = $this->get('/dvaram/metodichki')->assertOk()->assertViewHas('totalCount', $expected->count());
        $actual = collect($index->viewData('grouped'))->collapse()->pluck('slug')->sort()->values();
        $this->assertTrue($expected->all() === $actual->all(), 'Containment must leave all other catalog entries in place.');
        $this->get('/dvaram/metodichki/'.self::MIXED)->assertNotFound();
    }

    public function test_unrelated_reference_and_other_buhler_companion_remain_available(): void
    {
        $this->get('/dvaram/metodichki/buhler-metodichka-buhler-companion-2026')->assertOk();
        $this->get('/dvaram/metodichki/kochergina-metodichka-kochergina-companion-2026')->assertOk();
        $this->get('/dvaram/kosha?q=dharma')->assertOk();
    }
}
