<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicHeroRegistrationNoteTest extends TestCase
{
    use RefreshDatabase;

    private function landing(string $slug, array $data): LandingPage
    {
        return LandingPage::create([
            'slug' => $slug,
            'title' => 'Синтетический вебинар',
            'is_active' => true,
            'content' => [['type' => 'hero_block', 'data' => [
                'title' => 'Синтетический вебинар',
                'button_text' => 'Записаться',
                ...$data,
            ]]],
        ]);
    }

    public function test_dynamic_note_does_not_invent_available_seats(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $slug = (string) config('marathon.january_landing_slug');
        $page = $this->landing($slug, ['registered_dynamic' => true, 'registered_base' => 13]);
        Lead::withoutEvents(function () use ($page): void {
            foreach ([1, 2] as $i) {
                Lead::create(['landing_page_id' => $page->id, 'name' => 'Фикстура '.$i, 'email' => "fixture{$i}@example.test", 'contact' => "fixture{$i}@example.test"]);
            }
        });
        $query = ['utm_source' => 'synthetic'];
        $response = $this->get(route('promo.show', ['slug' => $slug, ...$query]))->assertOk()
            ->assertSee('Уже зарегистрировались 15 человек')
            ->assertDontSee('Еще 5 мест доступно')
            ->assertDontSee('Места ограничены');

        $cta = (new Crawler($response->getContent()))->filter('.builder-sections')->selectLink('Записаться');
        $this->assertCount(1, $cta);
        $this->assertSame(route('marathon.january.show', $query).'#marathon-form', $cta->attr('href'));

        $other = $this->landing('fixture-exact-ten', ['registered_dynamic' => true, 'registered_base' => 20]);
        $this->get(route('promo.show', $other->slug))->assertOk()
            ->assertSee('Уже зарегистрировались 20 человек')
            ->assertDontSee('Еще 10 мест доступно')
            ->assertSee("@click.prevent=\"\$dispatch('open-order-form')\"", false);
    }

    public function test_zero_and_manual_notes_keep_editor_intent_without_default_scarcity(): void
    {
        $zero = $this->landing('fixture-zero', ['registered_dynamic' => true]);
        $manual = $this->landing('fixture-manual', ['registered_note' => 'Подтверждённая ручная подпись', 'badges' => [['text' => 'Явно заданная плашка']]]);
        $blank = $this->landing('fixture-blank', []);
        $this->get(route('promo.show', $zero->slug))->assertOk()->assertDontSee('Уже зарегистрировались')->assertDontSee('Места ограничены');
        $this->get(route('promo.show', $manual->slug))->assertOk()->assertSee('Подтверждённая ручная подпись')->assertSee('Явно заданная плашка');
        $this->get(route('promo.show', $blank->slug))->assertOk()->assertDontSee('Уже зарегистрировались')->assertDontSee('Места ограничены');
    }
}
