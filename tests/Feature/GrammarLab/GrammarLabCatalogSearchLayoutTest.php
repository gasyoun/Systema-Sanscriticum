<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class GrammarLabCatalogSearchLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_search_reserves_space_for_its_submit_button(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config(['features.grammar_lab' => true, 'features.grammar_lab_semantic' => false]);
        $student = User::factory()->create(['role' => null]);
        GrammarLabEntitlement::query()->create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);
        GrammarTopic::query()->create([
            'topic_id' => 'subject:grammar-lab:fixture-mobile-search',
            'slug' => 'fixture-mobile-search',
            'status' => 'published',
            'title_ru' => 'Синтетическая тема гуны',
            'summary_ru' => 'Учебная фикстура',
            'cluster' => 'grade',
            'aliases' => ['iast' => ['guṇa'], 'ru' => ['гуна']],
            'payload' => [],
            'content_hash' => str_repeat('a', 64),
        ]);

        $this->actingAs($student);
        $url = route('student.grammar-lab.index');
        $response = $this->get($url)->assertOk();
        $form = (new Crawler($response->getContent(), $url))->filter('main form[role="search"]');
        $this->assertCount(1, $form);
        $this->assertSame(route('student.grammar-lab.search'), $form->attr('action'));
        $button = $form->selectButton('Найти');
        $this->assertCount(1, $button);
        $this->get($button->form(['q' => 'guṇa'])->getUri())->assertOk()->assertSeeText('Синтетическая тема гуны');

        $this->assertCount(1, $form->filter('input[type="search"].min-w-0'));
        $this->assertCount(1, $form->filter('button[type="submit"].shrink-0'));
    }
}
