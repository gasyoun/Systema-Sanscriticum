<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\CorpusSandhiController;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CorpusSandhiTableLabelsTest extends TestCase
{
    public function test_each_frequency_and_curriculum_table_has_a_distinct_visible_heading_as_its_name(): void
    {
        config(['features.kosha_reader' => true]);
        $this->assertGuest();

        $layer = json_decode(
            (string) file_get_contents(resource_path(CorpusSandhiController::LAYER)),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $expected = [];
        foreach (CorpusSandhiController::bands($layer['rules']) as $band) {
            $expected['sandhi-frequency-'.$band['cutoff']] = count($band['rules']);
        }
        foreach (CorpusSandhiController::teachingGroups($layer['rules'], $layer['curriculum']) as $group) {
            $expected['sandhi-curriculum-'.($group['lesson'] ?? 'tail')] = count($group['rules']);
        }

        $response = $this->get('/reading/sandhi')->assertOk();
        $page = new Crawler($response->getContent());
        $tables = $page->filter('main table');

        $this->assertCount(count($expected), $tables);
        $seen = [];
        foreach ($tables as $element) {
            $table = new Crawler($element);
            $id = $table->attr('aria-labelledby');
            $this->assertNotNull($id);
            $this->assertArrayHasKey($id, $expected);
            $this->assertNotContains($id, $seen);
            $seen[] = $id;

            $heading = $page->filter('main #'.$id);
            $this->assertCount(1, $heading);
            $this->assertContains($heading->nodeName(), ['h2', 'h3']);
            $this->assertNotSame('', trim($heading->text()));
            $this->assertCount($expected[$id], $table->filter('tbody tr'));
            $this->assertCount(6, $table->filter('thead th'));
        }

        $this->assertSame(array_keys($expected), $seen);
        $this->assertCount(2 * count($layer['rules']), $page->filter('main table tbody tr'));
    }
}
