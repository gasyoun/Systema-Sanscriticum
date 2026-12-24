<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use Symfony\Component\DomCrawler\Crawler;

final class GrammarLabClusterNavigationTest extends GrammarLabTestCase
{
    public function test_cluster_navigation_identifies_current_filter_without_changing_links(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);
        $this->actingAs($student);

        foreach (['' => 'все', 'grade' => 'grade', 'root-class' => 'root-class', 'synthetic-absent' => null] as $cluster => $label) {
            $params = $cluster === '' ? [] : ['cluster' => $cluster];
            $response = $this->get(route('student.grammar-lab.index', $params))->assertOk();
            $nav = (new Crawler($response->getContent()))
                ->filter('nav[aria-label="Разделы лаборатории грамматики"]');
            $this->assertCount(1, $nav);
            $this->assertSame(route('student.grammar-lab.index'), $nav->selectLink('все')->attr('href'));
            $this->assertSame(route('student.grammar-lab.index', ['cluster' => 'grade']), $nav->selectLink('grade')->attr('href'));
            $this->assertSame(route('student.grammar-lab.index', ['cluster' => 'root-class']), $nav->selectLink('root-class')->attr('href'));
            $this->assertSame(route('student.grammar-lab.history'), $nav->selectLink('закладки и история')->attr('href'));

            $current = $nav->filter('a[aria-current="page"]');
            if ($label === null) {
                $this->assertCount(0, $current);
            } else {
                $this->assertCount(1, $current);
                $this->assertSame($label, $current->text());
                $this->assertSame(route('student.grammar-lab.index', $params), $current->attr('href'));
            }
        }
    }
}
