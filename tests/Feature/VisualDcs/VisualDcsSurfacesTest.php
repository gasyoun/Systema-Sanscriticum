<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use App\Services\Learning\ExternalLearningCatalog;
use App\Services\Learning\VisualDcsReleaseImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class VisualDcsSurfacesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        app(VisualDcsReleaseImporter::class)->import(base_path('tests/fixtures/visualdcs/complete'));
    }

    private function paidUser(): User
    {
        $course = Course::factory()->create();
        $user = User::factory()->create();
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 10000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        return $user->fresh();
    }

    public function test_one_flag_off_does_not_disable_the_others(): void
    {
        config([
            'features.visualdcs_verb' => true,
            'features.visualdcs_nominal' => false,
            'features.visualdcs_passage' => true,
        ]);
        $user = $this->paidUser();

        $this->actingAs($user)->get('/dvaram/visualdcs/verb')->assertOk();
        $this->actingAs($user)->get('/dvaram/visualdcs/nominal')->assertNotFound();
        $this->actingAs($user)->get('/dvaram/visualdcs/passage')->assertOk();
        $this->get('/visualdcs/nominal/preview')->assertNotFound();
        $this->get('/visualdcs/passage/preview')->assertOk();
    }

    public function test_complete_and_sparse_fixtures_render(): void
    {
        config(['features.visualdcs_verb' => true, 'features.visualdcs_nominal' => true, 'features.visualdcs_passage' => true]);
        $user = $this->paidUser();

        $this->actingAs($user)->get('/dvaram/visualdcs/verb')->assertOk()->assertSee('ah');
        $this->actingAs($user)->get('/dvaram/visualdcs/nominal')->assertOk()->assertSee('deva');
        $this->actingAs($user)->get('/dvaram/visualdcs/passage')->assertOk()->assertSee('Hitopadeśa');

        app(VisualDcsReleaseImporter::class)->import(base_path('tests/fixtures/visualdcs/sparse'));
        $this->actingAs($user)->get('/dvaram/visualdcs/verb')->assertOk()->assertSee('abhibhañj');
        $this->actingAs($user)->get('/dvaram/visualdcs/passage')
            ->assertOk()
            ->assertSee('Manusmṛti')
            ->assertDontSee('Hitopadeśa');
    }

    public function test_index_paginates_and_search_keeps_fixture_head(): void
    {
        config([
            'features.visualdcs_verb' => true,
            'features.visualdcs_nominal' => true,
            'features.visualdcs_passage' => true,
            'visualdcs.page_size' => 1,
        ]);
        $user = $this->paidUser();

        $this->actingAs($user)
            ->get('/dvaram/visualdcs/verb')
            ->assertOk()
            ->assertSee('ah')
            ->assertDontSee('abhibhañj')
            ->assertSee('страница 1');

        $this->actingAs($user)
            ->get('/dvaram/visualdcs/verb?page=2')
            ->assertOk()
            ->assertSee('abhibhañj');

        $this->actingAs($user)
            ->get('/dvaram/visualdcs/nominal?q=deva')
            ->assertOk()
            ->assertSee('deva')
            ->assertDontSee('indriya');
    }

    public function test_imported_catalog_distinguishes_empty_search_and_out_of_range_page(): void
    {
        config(['features.visualdcs_nominal' => true, 'visualdcs.page_size' => 1]);
        $this->actingAs($this->paidUser());

        $this->get('/dvaram/visualdcs/nominal?q=zz_fixture_no_match')
            ->assertOk()
            ->assertSee('По запросу ничего не найдено')
            ->assertDontSee('релиз еще не импортирован')
            ->assertSee('value="zz_fixture_no_match"', false);

        $url = route('student.visualdcs.index', ['surface' => 'nominal', 'page' => 1, 'q' => 'deva']);
        $response = $this->get('/dvaram/visualdcs/nominal?q=deva&page=99')->assertOk()
            ->assertSee('На этой странице нет записей')
            ->assertDontSee('релиз еще не импортирован');
        $link = (new Crawler($response->getContent()))->selectLink('К первой странице');
        $this->assertCount(1, $link);
        $this->assertSame($url, $link->attr('href'));
        $this->get($url)->assertOk()->assertSee('deva')->assertDontSee('indriya');
    }

    public function test_list_summaries_omit_cells(): void
    {
        $items = app(ExternalLearningCatalog::class)
            ->list('verb', false, true);
        $this->assertNotEmpty($items);
        $this->assertArrayNotHasKey('cells', $items[0]);
        $this->assertArrayNotHasKey('raw', $items[0]);
    }

    public function test_hub_lists_only_enabled_surfaces(): void
    {
        config([
            'features.visualdcs_verb' => true,
            'features.visualdcs_nominal' => false,
            'features.visualdcs_passage' => false,
        ]);

        $this->actingAs($this->paidUser())
            ->get('/dvaram/visualdcs')
            ->assertOk()
            ->assertSee('Глагол')
            ->assertDontSee('>Имя<', false);
    }
}
