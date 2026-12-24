<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\LandingPage;
use App\Models\Lesson;
use App\Support\MarathonLandingCopy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class IntroNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_promised_sample_opens_a_public_lesson_instead_of_the_catalog_when_no_preview_is_pinned(): void
    {
        $free = route('beginner-pilot.show');
        $catalog = $this->get(route('shop.index'))->assertOk();
        $start = $this->get(route('shop.start'))->assertOk();

        $this->assertAnchor($catalog, '#ceny', 'Смотреть пример урока', $free);
        $this->assertAnchor($start, '[data-analytics="product-ladder"]', 'Смотреть пример урока', $free);
        $this->assertSame($free, $start->viewData('quiz')['results']['try']['ctas'][0]['url']);
        $this->assertSame(route('shop.index'), $start->viewData('quiz')['results']['try']['ctas'][1]['url']);

        $lesson = Lesson::factory()->for(Course::factory())->free()->create(['rutube_url' => 'https://rutube.ru/play/embed/intro-test/']);
        config(['beginner_pilot.preview_lesson_id' => $lesson->id]);
        $this->get($free)->assertOk()
            ->assertSee($lesson->rutube_url, false)
            ->assertSee('href="'.route('marathon.show').'#marathon-form"', false);
    }

    public function test_existing_published_course_preview_remains_the_destination(): void
    {
        $course = Course::factory()->create(['is_visible' => true]);
        Lesson::factory()->for($course)->create(['is_published' => true, 'is_preview' => true]);

        $preview = route('shop.course.preview', $course->slug);
        $this->assertAnchor($this->get(route('shop.index'))->assertOk(), '#ceny', 'Смотреть пример урока', $preview);
        $this->get($preview)->assertOk();
    }

    public function test_listed_beginner_consultation_has_a_direct_link_and_no_stale_three_day_promise(): void
    {
        $legacy = $this->landing((string) config('marathon.landing_slug'));
        $january = $this->landing((string) config('marathon.january_landing_slug'));

        $page = $this->get('/')->assertOk();
        $this->assertAnchor($page, '#all-courses', 'Начать бесплатно', route('marathon.show').'#marathon-form');
        $this->assertAnchor($page, '#all-courses', $january->title, route('promo.show', $january->slug));
        $card = (new Crawler($page->getContent()))->filter('#all-courses')->selectLink('Начать бесплатно');
        $this->assertStringContainsString('Два коротких занятия', $card->text());
        $this->assertStringNotContainsString($legacy->description, $card->text());
    }

    public function test_only_the_active_legacy_intro_redirects_to_the_form_and_keeps_attribution(): void
    {
        $beginner = $this->landing((string) config('marathon.landing_slug'));
        $january = $this->landing((string) config('marathon.january_landing_slug'));
        $query = ['utm_source' => 'intro-test', 'utm_campaign' => 'legacy-share', 'skin' => 'c'];

        $this->get(route('promo.show', ['slug' => $beginner->slug, ...$query]))
            ->assertStatus(302)
            ->assertRedirect(route('marathon.show', $query).'#marathon-form');
        $this->get(route('promo.show', $january->slug))->assertOk();

        $beginner->update(['is_active' => false]);
        cache()->forget('promo_page_'.$beginner->slug);
        $this->get(route('promo.show', $beginner->slug))->assertNotFound();
    }

    public function test_intro_form_anchor_exists_for_each_supported_layout_without_opening_the_paid_choice(): void
    {
        config(['marathon.schedule_id' => null]);
        foreach (['a', 'b', 'c', 'd'] as $skin) {
            $response = $this->get(route('marathon.show', ['skin' => $skin]))->assertOk()
                ->assertSee('Сейчас доступно бесплатное введение.')
                ->assertDontSee('name="track" value="paid"', false);

            $form = (new Crawler($response->getContent()))->filter('form#marathon-form');
            $this->assertCount(1, $form, "The public form anchor is missing or duplicated for skin {$skin}.");
            $this->assertSame(route('marathon.register'), $form->attr('action'));
            $this->assertCount(1, $form->filter('input#marathon-contact'));
        }
    }

    public function test_january_promo_signup_opens_the_january_form(): void
    {
        Http::preventStrayRequests();
        $january = LandingPage::create(MarathonLandingCopy::forJanuaryLandingPage());
        $query = ['utm_source' => 'catalog', 'utm_campaign' => 'deva', 'click_id' => 'fixture-click'];
        $promo = $this->get(route('promo.show', ['slug' => $january->slug, ...$query]))->assertOk();

        $link = (new Crawler($promo->getContent()))->filter('.builder-sections')->selectLink('Записаться');
        $this->assertCount(1, $link, 'The January promo CTA must work as a link without an Alpine event.');
        $href = $link->attr('href');
        $this->assertSame(route('marathon.january.show', $query).'#marathon-form', $href);
        $promo->assertDontSee("\$dispatch('open-order-form')", false);

        [$url] = explode('#', $href, 2);
        $formPage = $this->get($url)->assertOk();
        $form = (new Crawler($formPage->getContent()))->filter('form#marathon-form');
        $this->assertCount(1, $form);
        $this->assertSame(route('marathon.january.register'), $form->attr('action'));
        $this->assertCount(1, $form->filter('input#marathon-contact'));
    }

    public function test_other_promo_heroes_keep_their_order_form_button(): void
    {
        Http::preventStrayRequests();
        $ordinary = $this->landing('ordinary-webinar');
        $promo = $this->get(route('promo.show', $ordinary->slug))->assertOk();

        $button = (new Crawler($promo->getContent()))->filter('.builder-sections button[type="button"]');
        $this->assertCount(1, $button);
        $promo->assertSee("\$dispatch('open-order-form')", false);
    }

    private function assertAnchor(TestResponse $response, string $scope, string $label, string $href): void
    {
        $link = (new Crawler($response->getContent()))->filter($scope)->selectLink($label);
        $this->assertCount(1, $link);
        $this->assertSame($href, $link->attr('href'));
    }

    private function landing(string $slug): LandingPage
    {
        return LandingPage::create([
            'slug' => $slug,
            'title' => 'Лендинг '.$slug,
            'description' => 'Три дня и живая встреча.',
            'button_text' => 'Записаться',
            'webinar_label' => 'Бесплатный вебинар',
            'is_active' => true,
            'is_listed' => true,
            'content' => [['type' => 'hero_block', 'data' => ['title' => 'Вводный лендинг']]],
        ]);
    }
}
