<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CertificateVerifyShareTest extends TestCase
{
    use RefreshDatabase;

    private function certificate(array $attrs = []): Certificate
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();

        return Certificate::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'student_name' => 'Иван Петров',
            'course_title' => 'Основы санскрита',
        ], $attrs));
    }

    /** @test */
    public function verified_page_carries_og_meta_and_share_links(): void
    {
        $cert = $this->certificate();

        $this->get('/verify/'.$cert->number)
            ->assertOk()
            ->assertSee('property="og:title"', false)
            ->assertSee('Сертификат подтвержден: Иван Петров', false)
            ->assertSee('og:image', false)
            ->assertSee('https://t.me/share/url', false)
            ->assertSee('https://vk.com/share.php', false)
            ->assertSee('data-copy-url', false);
    }

    /** @test */
    public function spravka_wording_reaches_og_title(): void
    {
        $cert = $this->certificate(['document_type' => 'spravka']);

        $response = $this->get('/verify/'.$cert->number);
        $response->assertOk()
            ->assertSee('Справка подтверждена: Иван Петров', false);
        $this->assertStringContainsString('Моя справка Общества ревнителей санскрита', urldecode($response->getContent()));
    }

    public function test_verification_loads_only_missing_snapshot_relations_with_minimal_columns(): void
    {
        $complete = $this->certificate();
        $response = $this->get('/verify/'.$complete->number)->assertOk()
            ->assertSee('Иван Петров')->assertSee('Основы санскрита');
        $shown = $response->viewData('certificate');
        $this->assertFalse($shown->relationLoaded('user'));
        $this->assertFalse($shown->relationLoaded('course'));

        $fallback = $this->certificate(['student_name' => '', 'course_title' => '']);
        $fallback->user()->update(['name' => 'Учебный Ученик']);
        $fallback->course()->update(['title' => 'Учебный курс']);
        $response = $this->get('/verify/'.$fallback->number)->assertOk()
            ->assertSee('Учебный Ученик')->assertSee('Учебный курс');
        $this->assertSame(['id', 'name'], array_keys($response->viewData('certificate')->user->getAttributes()));
        $this->assertSame(['id', 'title'], array_keys($response->viewData('certificate')->course->getAttributes()));

        $mixed = $this->certificate(['student_name' => '', 'course_title' => 'Историческое название']);
        $mixed->user()->update(['name' => 'Иное учебное имя']);
        $response = $this->get('/verify/'.$mixed->number)->assertOk()
            ->assertSee('Иное учебное имя')->assertSee('Историческое название');
        $this->assertTrue($response->viewData('certificate')->relationLoaded('user'));
        $this->assertFalse($response->viewData('certificate')->relationLoaded('course'));
    }

    /** @test */
    public function not_found_page_has_no_share_block(): void
    {
        $this->get('/verify/2099-ZZZZZ')
            ->assertOk()
            ->assertSee('Сертификат не найден')
            ->assertDontSee('t.me/share/url', false)
            ->assertDontSee('data-copy-url', false);
    }

    public function test_certificate_verification_names_the_catalogue_link_by_destination(): void
    {
        Http::preventStrayRequests();
        $response = $this->get(route('certificate.verify', ['number' => '2099-ZZZZZ']))
            ->assertOk()->assertSeeText('Сертификат не найден');
        $page = new Crawler($response->getContent());
        $returnLink = $page->filter('main')->selectLink('К каталогу курсов');

        $this->assertCount(1, $returnLink);
        $href = $returnLink->attr('href');
        $this->assertSame(route('shop.index'), $href);
        $this->get($href)->assertOk()->assertSeeText('Курсы санскрита и хинди онлайн');
    }
}
