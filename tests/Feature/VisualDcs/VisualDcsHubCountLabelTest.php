<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\User;
use App\Services\Learning\VisualDcsReleaseImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class VisualDcsHubCountLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_card_uses_the_correct_russian_unit_form(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        config(['features.visualdcs_verb' => true, 'features.visualdcs_nominal' => false, 'features.visualdcs_passage' => false]);
        app(VisualDcsReleaseImporter::class)->import(base_path('tests/fixtures/visualdcs/complete'));
        $user = User::factory()->create();
        foreach ([5 => '1 единица', 0 => '0 единиц'] as $limit => $expected) {
            config(['visualdcs.preview_limit' => $limit]);
            $response = $this->actingAs($user)->get('/dvaram/visualdcs')->assertOk();
            $page = new Crawler($response->getContent());
            $label = $page->filter('a[href="'.route('student.visualdcs.index', 'verb').'"] span.text-gray-500');
            $this->assertCount(1, $label);
            $this->assertSame($expected, $label->text());
        }
    }
}
