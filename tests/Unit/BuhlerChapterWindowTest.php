<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Access\BuhlerChapterWindow as Window;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuhlerChapterWindowTest extends TestCase
{
    public function test_all_confirmed_frontiers_give_the_completed_prefix_and_exactly_two_future_chapters_if_available(): void
    {
        for ($frontier = 0; $frontier <= 48; $frontier++) {
            $allowed = [];
            for ($chapter = 0; $chapter <= 49; $chapter++) {
                if (Window::allows($chapter, $frontier, true, true, false, Window::PUPIL_MATERIAL, false)) {
                    $allowed[] = $chapter;
                }
            }
            self::assertSame(range(1, min(48, $frontier + 2)), $allowed, "Confirmed through {$frontier}");
        }
    }

    /** @return iterable<string, array{int,?int,bool,bool,bool,string,bool,bool}> */
    public static function decisions(): iterable
    {
        $p = Window::PUPIL_MATERIAL;
        $s = Window::SHIKSHA_SUPPLEMENT;
        yield 'group 27: XXX completed, first next (even across unpaid block)' => [31, 30, true, true, false, $p, false, true];
        yield 'group 27: second next with paid Shiksha' => [32, 30, true, true, false, $s, true, true];
        yield 'group 27: XXXIII outside preview even with Shiksha' => [33, 30, true, true, false, $s, true, false];
        yield 'finishing chapter does not grant subscription' => [30, 30, true, true, false, $s, false, false];
        yield 'partial teaching of XXXI is not a new frontier' => [33, 30, true, true, false, $p, true, false];
        yield 'gap or only meeting counts available: no known frontier' => [1, null, true, true, false, $p, true, false];
        yield 'invalid negative progression' => [1, -1, true, true, false, $p, true, false];
        yield 'invalid overly large progression' => [48, 49, true, true, false, $p, true, false];
        yield 'full course paid from ledger, no frontier required' => [48, null, true, true, true, $p, false, true];
        yield 'full course paid but no Shiksha supplement' => [48, null, true, true, true, $s, false, false];
        yield 'fully paid plus paid Shiksha supplement' => [48, null, true, true, true, $s, true, true];
        yield 'whole course refund recalculated by caller drops pupil back to preview' => [33, 30, true, true, false, $p, true, false];
        yield 'no student enrolment even if paid' => [31, 30, false, true, true, $p, true, false];
        yield 'inactive or unrelated course' => [31, 30, true, false, true, $p, true, false];
        yield 'zero cannot be a chapter' => [0, null, true, true, true, $p, true, false];
        yield 'no chapter 49' => [49, null, true, true, true, $p, true, false];
        yield 'teacher key is never pupil material' => [31, 30, true, true, true, 'teacher-key', true, false];
        yield 'finished tree is never pupil material' => [31, 30, true, true, true, 'finished-tree', true, false];
        yield 'unreviewed or unknown material' => [31, 30, true, true, true, '', true, false];
    }

    #[DataProvider('decisions')]
    public function test_policy_boundaries(
        int $chapter, ?int $frontier, bool $enrolled, bool $activeCourse, bool $fullyPaid,
        string $kind, bool $paidShiksha, bool $expected,
    ): void {
        self::assertSame($expected, Window::allows($chapter, $frontier, $enrolled, $activeCourse, $fullyPaid, $kind, $paidShiksha));
    }
}
