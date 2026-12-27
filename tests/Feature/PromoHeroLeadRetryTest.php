<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PromoHeroLeadRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.newsletter_subscribe' => true]);
    }

    private function fixture(bool $minimal, bool $secondHero = false): string
    {
        $landing = LandingPage::create([
            'title' => 'Синтетический лендинг',
            'slug' => 'hero-lead-retry-fixture',
            'is_active' => true,
            'content' => [
                ['type' => 'new_hero_with_form', 'data' => [
                    'title' => 'Тестовая форма',
                    'form_minimal' => $minimal,
                    'min_tg_label' => 'Telegram',
                ]],
                ...($secondHero ? [['type' => 'new_hero_with_form', 'data' => ['title' => 'Вторая форма']]] : []),
                ['type' => 'form_block', 'data' => []],
            ],
        ]);

        return '/'.$landing->slug;
    }

    private function hero(Crawler $page): Crawler
    {
        return $page->filterXPath('//*[@x-data and contains(@x-data,"loaded: false, isMobileFormOpen:")]');
    }

    private function assertNoDelivery(): void
    {
        $this->assertSame(0, Lead::count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_invalid_hero_application_reopens_its_form_with_previous_input(bool $minimal): void
    {
        $url = $this->fixture($minimal);
        $values = [
            'contact' => '+1 202 555 0119',
            'email' => 'learner@school',
            'social' => 'Тест < & >',
        ];
        if (! $minimal) {
            $values['name'] = 'Тестовый слушатель';
        }

        $first = new Crawler($this->get($url)->assertOk()->getContent());
        $form = $this->hero($first)->filter('form')->form();
        $form->setValues($values + ['pd_consent' => '1']);
        $this->from($url)->post($form->getUri(), $form->getPhpValues())
            ->assertRedirect($url)
            ->assertSessionHasErrors('email', null, 'promo_hero_lead')
            ->assertSessionDoesntHaveErrors('email');
        $message = session('errors')->getBag('promo_hero_lead')->first('email');

        $retry = new Crawler($this->get($url)->assertOk()->getContent());
        $hero = $this->hero($retry);
        $returned = $hero->filter('form')->form()->getPhpValues();

        $this->assertStringContainsString('isMobileFormOpen: true', $hero->attr('x-data'));
        foreach ($values as $field => $value) {
            $this->assertSame($value, $returned[$field]);
        }
        $this->assertStringContainsString($message, $hero->filter('[role="alert"]')->text());
        $popup = $retry->filter('[data-analytics="newsletter-subscribe-popup"]');
        $this->assertStringContainsString('hasErrors: false', $popup->attr('x-data'));
        $this->assertStringNotContainsString($message, $popup->text());
        $this->assertNoDelivery();
    }

    public function test_only_the_submitted_hero_instance_reopens(): void
    {
        $url = $this->fixture(false, true);
        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $forms = $this->hero($page)->filter('form');
        $this->assertCount(2, $forms);
        $this->assertNotSame(
            $forms->eq(0)->form()->get('lead_form_instance')->getValue(),
            $forms->eq(1)->form()->get('lead_form_instance')->getValue(),
        );
        $form = $forms->eq(1)->form([
            'name' => 'Второй слушатель',
            'contact' => '+1 202 555 0119',
            'email' => 'learner@school',
            'pd_consent' => '1',
        ]);
        $this->from($url)->post($form->getUri(), $form->getPhpValues())
            ->assertRedirect($url)
            ->assertSessionHasErrors('email', null, 'promo_hero_lead');
        $heroes = $this->hero(new Crawler($this->get($url)->assertOk()->getContent()));
        $this->assertStringContainsString('isMobileFormOpen: false', $heroes->eq(0)->attr('x-data'));
        $this->assertStringContainsString('isMobileFormOpen: true', $heroes->eq(1)->attr('x-data'));
        $this->assertSame('', $heroes->eq(0)->filter('form')->form()->get('name')->getValue());
        $this->assertSame('Второй слушатель', $heroes->eq(1)->filter('form')->form()->get('name')->getValue());
        $this->assertNoDelivery();
    }

    public function test_another_lead_form_still_uses_default_errors_without_prefilling_the_hero(): void
    {
        $url = $this->fixture(false);
        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $form = $page->filter('#order-form-anchor form')->form([
            'name' => 'Другой ввод',
            'contact' => '+1 202 555 0119',
            'email' => 'other@school',
            'pd_consent' => '1',
        ]);
        $this->from($url)->post($form->getUri(), $form->getPhpValues())
            ->assertRedirect($url)
            ->assertSessionHasErrors('email')
            ->assertSessionDoesntHaveErrors('email', null, 'promo_hero_lead');
        $retry = new Crawler($this->get($url)->assertOk()->getContent());
        $hero = $this->hero($retry);
        $this->assertStringContainsString('isMobileFormOpen: false', $hero->attr('x-data'));
        $this->assertCount(0, $hero->filter('[role="alert"]'));
        foreach (['name', 'contact', 'email', 'social'] as $field) {
            $this->assertSame('', $hero->filter('form')->form()->get($field)->getValue());
        }
        $this->assertNoDelivery();
    }

    public function test_newsletter_popup_still_displays_its_own_validation_error(): void
    {
        $url = $this->fixture(false);
        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $form = $page->filter('[data-analytics="newsletter-subscribe-popup"] form')->form([
            'email' => 'newsletter@school',
            'pd_consent' => '1',
            'is_promo_agreed' => '1',
        ]);
        $this->from($url)->post($form->getUri(), $form->getPhpValues())
            ->assertRedirect($url)
            ->assertSessionHasErrors('email')
            ->assertSessionDoesntHaveErrors('email', null, 'promo_hero_lead');
        $message = session('errors')->first('email');
        $retry = new Crawler($this->get($url)->assertOk()->getContent());
        $popup = $retry->filter('[data-analytics="newsletter-subscribe-popup"]');
        $this->assertStringContainsString('hasErrors: true', $popup->attr('x-data'));
        $this->assertStringContainsString($message, $popup->text());
        $hero = $this->hero($retry);
        $this->assertStringContainsString('isMobileFormOpen: false', $hero->attr('x-data'));
        $this->assertCount(0, $hero->filter('[role="alert"]'));
        $this->assertSame('', $hero->filter('form')->form()->get('email')->getValue());
        $this->assertNoDelivery();
    }
}
