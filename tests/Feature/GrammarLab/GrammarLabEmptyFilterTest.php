<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use Symfony\Component\DomCrawler\Crawler;

final class GrammarLabEmptyFilterTest extends GrammarLabTestCase
{
    private function openLab(): void
    {
        $this->enableLab();
        $student = $this->student();
        GrammarLabEntitlement::create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);
        $this->actingAs($student);
    }

    public function test_saved_filter_with_no_topics_links_back_to_available_topics(): void
    {
        $this->openLab();
        $this->importFixture();
        $filtered = route('student.grammar-lab.index', ['cluster' => 'grade']);
        $this->get($filtered)->assertOk()->assertSeeText('Три ступени чередования');

        GrammarTopic::query()->where('cluster', 'grade')->update(['status' => 'retired']);

        $response = $this->get($filtered)->assertOk()
            ->assertSeeText('В этом разделе сейчас нет доступных тем.')
            ->assertDontSee('grammar-lab:sync');
        $link = (new Crawler($response->getContent()))->selectLink('Показать все темы');
        $this->assertCount(1, $link);
        $this->assertSame(route('student.grammar-lab.index'), $link->attr('href'));
        $this->get($link->attr('href'))->assertOk()->assertSeeText('seṭ, aniṭ и veṭ');
    }

    public function test_empty_unfiltered_catalog_has_a_student_facing_message(): void
    {
        $this->openLab();

        $this->get(route('student.grammar-lab.index'))->assertOk()
            ->assertSeeText('Пока нет доступных тем.')
            ->assertDontSee('grammar-lab:sync')
            ->assertDontSeeText('Показать все темы');
    }
}
