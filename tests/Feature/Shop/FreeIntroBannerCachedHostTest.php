<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\LandingPage;
use App\Models\Schedule;
use App\Support\NextIntroSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class FreeIntroBannerCachedHostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-07 12:00:00');
        // Exercise the real cache path without leaving the isolated testing stores.
        $this->app->instance('env', 'local');
        NextIntroSession::flushCache();
    }

    protected function tearDown(): void
    {
        $this->app->instance('env', 'testing');
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cached_trial_cta_uses_the_current_guest_request_origin(): void
    {
        $course = Course::factory()->create([
            'slug' => 'synthetic-intro-trial',
            'title' => 'Синтетическое пробное занятие',
            'is_visible' => true,
        ]);
        $schedule = Schedule::create([
            'title' => 'Пробный сеанс',
            'course_id' => $course->id,
            'start' => Carbon::parse('2026-08-15 19:00:00'),
        ]);
        $course->update(['trial_price' => 1000, 'trial_schedule_id' => $schedule->id]);
        // Even an earlier webinar must not displace a designated trial.
        $this->webinar();
        $this->assertWarmAndCurrentBanner('trial_schedule', route('shop.course.show', $course->slug, false), 'Пробное занятие', 'Синтетическое пробное занятие', 'Пробное занятие');
    }

    public function test_cached_webinar_cta_uses_the_current_guest_request_origin(): void
    {
        $landing = $this->webinar();
        $this->assertWarmAndCurrentBanner('landing_webinar', route('promo.show', $landing->slug, false), 'Бесплатное вводное', 'Синтетический вебинар', 'Синтетическое вводное');
    }

    public function test_missing_cached_slug_uses_current_storefront_not_the_old_absolute_url(): void
    {
        $this->webinar();
        $this->banner('http://localhost');
        $cached = Cache::get(NextIntroSession::CACHE_KEY);
        $this->assertIsArray($cached);
        $cached['landing_slug'] = null;
        $cached['cta_url'] = 'http://localhost/obsolete-webinar';
        Cache::put(NextIntroSession::CACHE_KEY, $cached, NextIntroSession::CACHE_TTL_SECONDS);

        $banner = $this->banner('https://public.example.test');
        $this->assertSame('https://public.example.test'.route('shop.index', [], false), $banner->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'));
    }

    public function test_empty_source_keeps_the_current_storefront_and_omits_date(): void
    {
        $this->banner('http://localhost');
        $banner = $this->banner('https://public.example.test');
        $this->assertSame('empty', $banner->attr('data-intro-source'));
        $this->assertSame('0', $banner->attr('data-intro-has-date'));
        $this->assertStringNotContainsString(NextIntroSession::FALLBACK_LABEL, $banner->text());
        $this->assertStringNotContainsString('Ближайшее', $banner->text());
        $this->assertStringContainsString('Смотреть курсы', $banner->text());
        $this->assertSame('https://public.example.test'.route('shop.index', [], false), $banner->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'));
    }

    public function test_a_warm_banner_switches_to_the_next_session_then_hides_its_date(): void
    {
        Carbon::setTestNow('2026-08-10 18:29:30');
        $first = $this->webinar();
        $second = LandingPage::create([
            'title' => 'Синтетический следующий вебинар',
            'slug' => 'synthetic-next-intro-webinar',
            'is_active' => true,
            'webinar_date' => Carbon::parse('2026-08-10 18:31:00'),
        ]);

        $origin = 'https://public.example.test';
        $firstPath = route('promo.show', $first->slug, false);
        $secondPath = route('promo.show', $second->slug, false);
        $this->assertSame(
            'http://localhost'.$firstPath,
            $this->banner('http://localhost')->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'),
        );

        Carbon::setTestNow('2026-08-10 18:30:00');
        $this->assertSame(
            $origin.$firstPath,
            $this->banner($origin)->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'),
        );

        Carbon::setTestNow('2026-08-10 18:30:01');
        $next = $this->banner($origin);
        $this->assertSame($origin.$secondPath, $next->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'));
        $this->assertStringContainsString($second->title, $next->text());
        $this->assertStringNotContainsString($first->title, $next->text());
        $this->assertSame($second->slug, Cache::get(NextIntroSession::CACHE_KEY)['landing_slug']);

        Carbon::setTestNow('2026-08-10 18:31:01');
        $empty = $this->banner($origin);
        $this->assertSame('empty', $empty->attr('data-intro-source'));
        $this->assertSame('0', $empty->attr('data-intro-has-date'));
        $this->assertSame($origin.route('shop.index', [], false), $empty->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'));
        $this->assertStringNotContainsString('Ближайшее', $empty->text());
    }

    private function webinar(): LandingPage
    {
        return LandingPage::create([
            'title' => 'Синтетический вебинар',
            'slug' => 'synthetic-intro-webinar',
            'is_active' => true,
            'webinar_label' => 'Синтетическое вводное',
            'webinar_date' => Carbon::parse('2026-08-10 18:30:00'),
        ]);
    }

    private function assertWarmAndCurrentBanner(string $source, string $path, string $label, string $title, string $ctaLabel): void
    {
        $warm = $this->banner('http://localhost');
        $this->assertSame('http://localhost'.$path, $warm->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'));
        $cached = Cache::get(NextIntroSession::CACHE_KEY);
        $this->assertSame($source, $cached['source']);
        $this->assertSame($ctaLabel, $cached['cta_label']);
        $current = $this->banner('https://public.example.test');
        $this->assertSame($source, $current->attr('data-intro-source'));
        $this->assertSame('1', $current->attr('data-intro-has-date'));
        $this->assertSame($warm->text(), $current->text());
        $this->assertStringContainsString($label, $current->text());
        $this->assertStringContainsString($title, $current->text());
        $this->assertStringContainsString($cached['date_label'], $current->text());
        $this->assertSame('https://public.example.test'.$path, $current->filter('[data-analytics="free-intro-banner-cta"]')->attr('href'));
        $this->assertSame($cached, Cache::get(NextIntroSession::CACHE_KEY));
    }

    private function banner(string $origin): Crawler
    {
        return (new Crawler($this->get($origin.route('shop.index', [], false))->assertOk()->getContent()))
            ->filter('[data-analytics="free-intro-banner"]');
    }
}
