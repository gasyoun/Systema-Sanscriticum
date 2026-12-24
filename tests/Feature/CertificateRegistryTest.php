<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateMilestone;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CertificateRegistryTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = Course::factory()->create(['title' => 'Санскрит с нуля']);
    }

    private function cert(string $name, array $attrs = []): Certificate
    {
        $user = User::factory()->create(['name' => $name]);

        return Certificate::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $this->course->id,
            'student_name' => $name,
            'issued_at' => now(),
        ], $attrs));
    }

    /** @test */
    public function it_lists_certificates_publicly_with_verify_links(): void
    {
        $cert = $this->cert('Иванова Мария');

        $this->get('/sertifikat')
            ->assertOk()
            ->assertSee('Иванова Мария')
            ->assertSee('Санскрит с нуля')
            ->assertSee($cert->number)
            ->assertSee(route('certificate.verify', $cert->number), false);
    }

    /** @test */
    public function name_sort_orders_alphabetically_and_date_sort_reverse_chronologically(): void
    {
        $this->cert('Яковлева Анна', ['issued_at' => now()->subDays(2)]);
        $this->cert('Абрамов Пётр', ['issued_at' => now()->subDay()]);

        $byName = $this->get('/sertifikat?sort=name')->assertOk()->getContent();
        $this->assertLessThan(
            mb_strpos($byName, 'Яковлева Анна'),
            mb_strpos($byName, 'Абрамов Пётр'),
        );

        $byDate = $this->get('/sertifikat?sort=date')->assertOk()->getContent();
        $this->assertLessThan(
            mb_strpos($byDate, 'Яковлева Анна'),
            mb_strpos($byDate, 'Абрамов Пётр'), // выдан позже → выше
        );
    }

    /** @test */
    public function group_sort_shows_group_names_and_dash_for_manual_rows(): void
    {
        $group = Group::create(['name' => 'Поток 42', 'status' => 'archived']);
        $this->cert('С группой', ['group_id' => $group->id]);
        $this->cert('Без группы');

        $this->get('/sertifikat?sort=group')
            ->assertOk()
            ->assertSee('Поток 42')
            ->assertSee('—');
    }

    /** @test */
    public function course_and_year_filters_narrow_the_list(): void
    {
        $this->cert('Наш студент', ['issued_at' => now()]);

        $otherCourse = Course::factory()->create(['title' => 'Другой курс']);
        $stranger = User::factory()->create(['name' => 'Чужой студент']);
        Certificate::create([
            'user_id' => $stranger->id,
            'course_id' => $otherCourse->id,
            'student_name' => 'Чужой студент',
            'issued_at' => now()->subYears(2),
        ]);

        $this->get('/sertifikat?course='.$this->course->slug)
            ->assertOk()
            ->assertSee('Наш студент')
            ->assertDontSee('Чужой студент');

        $this->get('/sertifikat?year='.now()->year)
            ->assertOk()
            ->assertSee('Наш студент')
            ->assertDontSee('Чужой студент');
    }

    /** @test */
    public function exam_scores_are_not_exposed_in_the_registry(): void
    {
        $this->cert('Экзаменуемая', [
            'template' => 'sanka',
            'score_clarity' => 17.5,
            'score_letters' => 4.5,
            'score_flow' => 3.5,
        ]);

        $this->get('/sertifikat')
            ->assertOk()
            ->assertSee('Экзаменуемая')
            ->assertDontSee('17.5')
            ->assertDontSee('Результаты экзамена');
    }

    /** @test */
    public function spravka_rows_are_labeled(): void
    {
        $this->cert('Со справкой', ['document_type' => CertificateMilestone::DOC_SPRAVKA]);

        $this->get('/sertifikat')->assertOk()->assertSee('Справка');
    }

    /** @test */
    public function the_list_is_paginated(): void
    {
        foreach (range(1, 51) as $i) {
            $this->cert('Студент '.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }

        $first = $this->get('/sertifikat')->assertOk();
        $first->assertSee('page=2');

        $this->get('/sertifikat?page=2')->assertOk();
    }

    public function test_stale_page_links_back_to_first_page_without_dropping_filters(): void
    {
        $year = (string) now()->year;
        $certificate = $this->cert('Иванов Иван');
        $filters = ['sort' => 'name', 'course' => $this->course->slug, 'year' => $year];

        $response = $this->actingAs($certificate->user)
            ->get(route('certificate.registry', $filters + ['page' => 2]))
            ->assertOk();
        $page = $response->viewData('certificates');
        $this->assertTrue($page->isEmpty());
        $this->assertSame(1, $page->total());
        $response->assertSeeText('На этой странице нет документов.')
            ->assertDontSeeText('По выбранным условиям документов не найдено.');

        $back = (new Crawler($response->getContent()))->selectLink('К первой странице результатов');
        $this->assertCount(1, $back);
        $href = $back->attr('href');
        $this->assertSame('/sertifikat', parse_url($href, PHP_URL_PATH));
        parse_str((string) parse_url($href, PHP_URL_QUERY), $params);
        $this->assertEquals($filters + ['page' => '1'], $params);

        $this->get($href)->assertOk()->assertSeeText($certificate->number)
            ->assertSee(route('certificate.verify', $certificate->number), false);
    }

    public function test_truly_empty_filter_does_not_offer_a_link_to_more_results(): void
    {
        $certificate = $this->cert('Иванов Иван');

        $this->actingAs($certificate->user)->get(route('certificate.registry', [
            'course' => $this->course->slug,
            'year' => now()->year - 1,
            'page' => 2,
        ]))->assertOk()
            ->assertSeeText('По выбранным условиям документов не найдено.')
            ->assertDontSeeText('К первой странице результатов');
    }

    /** @test */
    public function the_old_address_redirects_permanently_and_keeps_the_query(): void
    {
        $this->get('/sertifikaty')->assertRedirect('/sertifikat')->assertStatus(301);

        // getQueryString() нормализует порядок параметров — сверяем нормализованный вид.
        $this->get('/sertifikaty?sort=name&page=2')
            ->assertRedirect('/sertifikat?page=2&sort=name');
    }

    public function test_registry_filters_have_names_and_sort_announces_current_choice(): void
    {
        $year = (string) now()->year;
        $this->cert('Синтетический участник');
        $sortLabels = ['date' => 'По дате', 'name' => 'По алфавиту', 'group' => 'По группам'];

        foreach ($sortLabels as $sort => $unused) {
            $params = ['course' => $this->course->slug, 'year' => $year];
            if ($sort !== 'date') {
                $params['sort'] = $sort;
            }
            $response = $this->get(route('certificate.registry', $params))->assertOk();
            $crawler = new Crawler($response->getContent());

            $course = $crawler->filter('select[name="course"]');
            $yearFilter = $crawler->filter('select[name="year"]');
            $this->assertSame('Курс', $course->attr('aria-label'));
            $this->assertSame('Год выдачи', $yearFilter->attr('aria-label'));
            $this->assertSame($this->course->slug, $course->filter('option[selected]')->attr('value'));
            $this->assertSame($year, $yearFilter->filter('option[selected]')->attr('value'));
            $this->assertSame($sort, $crawler->filter('input[name="sort"]')->attr('value'));

            foreach ($sortLabels as $key => $label) {
                $link = $crawler->selectLink($label);
                $this->assertCount(1, $link);
                $this->assertSame($key === $sort ? 'page' : null, $link->attr('aria-current'));
                parse_str((string) parse_url($link->attr('href'), PHP_URL_QUERY), $query);
                $this->assertEquals(['sort' => $key, 'course' => $this->course->slug, 'year' => $year], $query);
            }
        }
    }
}
