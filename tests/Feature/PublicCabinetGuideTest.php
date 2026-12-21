<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\StudentCabinetGuideController;
use App\Models\User;
use App\Support\MarkdownGuide;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Публичный гид кабинета /help/kabinet (H3499): страница для ещё НЕ вошедших.
 */
class PublicCabinetGuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_sees_public_guide_with_login_cta(): void
    {
        $this->get('/help/kabinet')
            ->assertOk()
            ->assertSee('Гид личного кабинета', false)
            ->assertSee(route('login'), false)
            ->assertSee(MarkdownGuide::SCREENSHOT_BASE.'student-guide/', false)
            ->assertDontSee('src="screenshots/', false);
    }

    public function test_guide_fragment_links_point_to_unique_section_headings(): void
    {
        $response = $this->get(route('help.cabinet-guide'))->assertOk();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $article = $xpath->query('//article[contains(concat(" ", normalize-space(@class), " "), " student-guide ")]')->item(0);
        $this->assertNotNull($article);

        $headingIds = [];
        foreach ($xpath->query('.//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][@id]', $article) as $heading) {
            $headingIds[] = $heading->getAttribute('id');
        }

        $links = $xpath->query('.//a[starts-with(@href, "#")]', $article);
        $this->assertGreaterThan(0, $links->length);
        foreach ($links as $link) {
            $fragment = rawurldecode(substr($link->getAttribute('href'), 1));
            $this->assertContains($fragment, $headingIds, 'No heading for '.$link->textContent);
        }

        $this->assertContains('сдать-домашнее-задание', $headingIds);
        $this->assertContains('часть-iii½-подпись-в-zoom-что-засчитается-а-что-нет', $headingIds);
        $this->assertContains('шаги', $headingIds);
        $this->assertContains('шаги-1', $headingIds);
        $this->assertSame($headingIds, array_unique($headingIds));
    }

    public function test_public_page_renders_for_authed_user_too(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('help.cabinet-guide'))
            ->assertOk();
    }

    public function test_guide_source_points_to_the_public_copy_not_the_authed_one(): void
    {
        $path = base_path(StudentCabinetGuideController::SOURCE);

        $this->assertFileExists($path);

        $text = (string) file_get_contents($path);

        $this->assertStringNotContainsString(
            'samskrte.ru/dvaram/help',
            $text,
            'Гид ссылается на страницу за логином — публичной аудитории туда не попасть.'
        );
        $this->assertStringContainsString('https://samskrte.ru/help/kabinet', $text);
    }
}
