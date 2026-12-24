<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H1680 — flag-ON half of the cabinet skill-drill strip contract. Routes
 * are registered at boot from config('features.games_skill_drills'), so the
 * override must be set via env vars BEFORE the app boots (same technique as
 * SrsFlagOverrideTest) — a runtime config() call in the test body is too late.
 */
class SkillDrillsCabinetFlagOnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        putenv('GAMES_SKILL_DRILLS=true');
        $_ENV['GAMES_SKILL_DRILLS'] = 'true';
        $_SERVER['GAMES_SKILL_DRILLS'] = 'true';

        if ($this->name() === 'cards_link_is_omitted_when_srs_is_off') {
            putenv('SRS_ENABLED=false');
            $_ENV['SRS_ENABLED'] = $_SERVER['SRS_ENABLED'] = 'false';
        } elseif ($this->name() === 'cards_link_targets_review_when_srs_is_on') {
            putenv('SRS_ENABLED=true');
            $_ENV['SRS_ENABLED'] = $_SERVER['SRS_ENABLED'] = 'true';
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('GAMES_SKILL_DRILLS');
        unset($_ENV['GAMES_SKILL_DRILLS'], $_SERVER['GAMES_SKILL_DRILLS']);
        if (in_array($this->name(), [
            'cards_link_is_omitted_when_srs_is_off',
            'cards_link_targets_review_when_srs_is_on',
        ], true)) {
            putenv('SRS_ENABLED');
            unset($_ENV['SRS_ENABLED'], $_SERVER['SRS_ENABLED']);
        }

        parent::tearDown();
    }

    #[Test]
    public function route_is_reachable_when_flag_on_and_distinct_from_srs_review(): void
    {
        $this->assertTrue(config('features.games_skill_drills'));
        $this->actingAs(User::factory()->create());

        $response = $this->get('/dvaram/skill-drills');
        $response->assertOk();
        $response->assertSee('/lila/', false);

        $this->assertSame('/dvaram/skill-drills', parse_url(route('student.skill-drills'), PHP_URL_PATH));
        $this->assertNotSame('/dvaram/koloda', parse_url(route('student.skill-drills'), PHP_URL_PATH));

        $main = (new Crawler($response->getContent()))->filter('main');
        $notice = $main->filter('#skill-drills-new-tab-note');
        $this->assertCount(1, $notice);
        $this->assertSame('Тренажеры открываются в новой вкладке.', $notice->text());

        $cards = $main->filter('a[href^="/lila/"]');
        $this->assertSame([
            '/lila/sort/vowel-length/',
            '/lila/match/iast-cyrillic/',
            '/lila/match/kochergina-l1/',
            '/lila/roots/top-25/',
            '/lila/ligatures/top-10/',
            '/lila/cloze/root-rank/',
        ], $cards->each(fn (Crawler $link): ?string => $link->attr('href')));
        $cards->each(function (Crawler $link): void {
            $this->assertSame('_blank', $link->attr('target'));
            $this->assertSame('noopener', $link->attr('rel'));
            $this->assertSame('skill-drills-new-tab-note', $link->attr('aria-describedby'));
        });
    }

    #[Test]
    #[RunInSeparateProcess]
    public function cards_link_is_omitted_when_srs_is_off(): void
    {
        $this->assertTrue(config('features.games_skill_drills'));
        $this->assertFalse(config('srs.enabled'));
        $this->assertFalse(app('router')->has('student.srs'));
        $response = $this->actingAs(User::factory()->create())->get('/dvaram/skill-drills')->assertOk();
        $response->assertSee('/lila/', false);
        $intro = (new Crawler($response->getContent()))
            ->filterXPath('//p[contains(normalize-space(.), "Быстрая практика по конкретному навыку")]');
        $this->assertSame(1, $intro->count());
        $this->assertSame(0, $intro->filter('a')->count());
        $this->assertSame('Быстрая практика по конкретному навыку — не карточки на повторение, а короткие раунды: соотнести, отсортировать, вставить пропуск.', $intro->text());
    }

    #[Test]
    #[RunInSeparateProcess]
    public function cards_link_targets_review_when_srs_is_on(): void
    {
        $this->assertTrue(config('features.games_skill_drills'));
        $this->assertTrue(config('srs.enabled'));
        $this->assertTrue(app('router')->has('student.srs'));
        $response = $this->actingAs(User::factory()->create())->get('/dvaram/skill-drills')->assertOk();
        $response->assertSee('/lila/', false);
        $intro = (new Crawler($response->getContent()))
            ->filterXPath('//p[contains(normalize-space(.), "Быстрая практика по конкретному навыку")]');
        $this->assertSame(1, $intro->filter('a')->count());
        $this->assertSame('Карточки', $intro->filter('a')->text());
        $this->assertSame(route('student.srs'), $intro->filter('a')->attr('href'));
        $this->assertSame('Быстрая практика по конкретному навыку — не карточки на повторение (для этого есть Карточки), а короткие раунды: соотнести, отсортировать, вставить пропуск.', $intro->text());
    }

    #[Test]
    public function guest_is_redirected(): void
    {
        $this->get('/dvaram/skill-drills')->assertRedirect();
    }
}
