<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\ExternalLearningProgress;
use App\Models\User;
use App\Services\Learning\VisualDcsReleaseImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class VisualDcsParadigmRowHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_paradigm_cell_identifiers_are_row_headers(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        config(['features.visualdcs_verb' => true]);
        app(VisualDcsReleaseImporter::class)->import(base_path('tests/fixtures/visualdcs/complete'));
        $user = User::factory()->create();
        $response = $this->actingAs($user)->get('/dvaram/visualdcs/verb/'.rawurlencode('vdcs:v1:verb:ah'))->assertOk();
        $page = new Crawler($response->getContent());
        $table = $page->filter('article table');
        $this->assertCount(1, $table);
        $this->assertSame('Ячейки парадигмы', $table->filter('caption')->text());
        $this->assertCount(2, $table->filter('th[scope="col"]'));
        $this->assertSame([
            'vdcs:v1:verb:ah:perfect-active.du.3',
            'vdcs:v1:verb:ah:perfect-active.pl.3',
            'vdcs:v1:verb:ah:perfect-active.sg.2',
        ], $table->filter('tbody th[scope="row"]')->each(fn (Crawler $header) => $header->text()));
        $this->assertSame(['āhatuḥ āhatuś āhatus', 'āhuḥ āhur āhus', 'āttha'], $table->filter('tbody td')->each(fn (Crawler $cell) => $cell->text()));
        $this->assertCount(0, $page->filter('form[action$="/progress"]'));
        $this->assertSame(0, ExternalLearningProgress::query()->count());
    }
}
