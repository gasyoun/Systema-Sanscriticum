<?php

declare(strict_types=1);

namespace Tests\Feature\RecallPilot;

use App\Support\CourseReadingPacks;
use Tests\TestCase;

/**
 * H8792 — integrity of the REAL four-verse pack the pilot reads.
 *
 * The pack is authored from the confirmed lesson-86 handout, not derived from
 * kosha. These assertions keep it honest: four verses, every token resolvable to
 * a lemma and a Russian gloss, Devanagari present, and an explicit record that
 * its correspondence to MBh 3.50 is NOT established.
 */
class NalaPilotPackTest extends TestCase
{
    /** @test */
    public function the_pilot_pack_carries_the_four_confirmed_verses(): void
    {
        config(['cohort_courses.nala-reading.packs' => ['nala-12-4-7']]);

        $this->assertTrue(CourseReadingPacks::offers('nala-reading', 'nala-12-4-7'));

        $pack = CourseReadingPacks::read('nala-12-4-7');

        $this->assertSame('nala-12-4-7', $pack['slug']);
        $this->assertCount(4, $pack['sentences']);
        $this->assertSame(['4', '5', '6', '7'], array_column($pack['sentences'], 'n'));
        $this->assertSame(51, $pack['stats']['tokens']);

        foreach ($pack['sentences'] as $sentence) {
            $this->assertNotEmpty($sentence['deva'], 'Devanagari line is required');
            $this->assertNotEmpty($sentence['text'], 'IAST source line is required');
            $this->assertNotEmpty($sentence['tokens']);

            foreach ($sentence['tokens'] as $token) {
                foreach (['form', 'lemma', 'slp1', 'gloss'] as $field) {
                    $this->assertNotEmpty($token[$field] ?? null, "token field {$field} is required");
                }
                $this->assertNotEmpty($token['gloss_ru']['surface'] ?? null);
            }
        }
    }

    /** @test */
    public function the_pack_does_not_claim_a_mahabharata_3_50_correspondence(): void
    {
        $pack = CourseReadingPacks::read('nala-12-4-7');

        $this->assertSame('not established', $pack['provenance']['mbh_3_50_correspondence']);
        $this->assertStringNotContainsString('3.50', $pack['title']);
    }

    /** @test */
    public function unknown_pack_slugs_stay_unreadable(): void
    {
        $this->assertFalse(CourseReadingPacks::offers('nala-reading', 'nala-1'));

        $this->expectException(\RuntimeException::class);
        CourseReadingPacks::read('../../.env');
    }
}
