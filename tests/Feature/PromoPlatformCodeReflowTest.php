<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PromoPlatformCodeReflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_platform_code_block_has_local_overflow_without_changing_code(): void
    {
        $code = "terms = [\"dharma\", \"artha\", \"kāma\", \"mokṣa\", \"sandhi\", \"samāsa\"]\nprint(terms[-1])";
        $landing = LandingPage::create([
            'title' => 'Учебный пример',
            'slug' => 'promo-platform-code-reflow',
            'is_active' => true,
            'content' => [[
                'type' => 'about_platform_light',
                'data' => [
                    'title' => 'О подготовке к чтению',
                    'content' => '<p>Пример для чтения</p><pre><code>'.e($code).'</code></pre>',
                ],
            ]],
        ]);

        $response = $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSeeInOrder(['О подготовке к чтению', 'Пример для чтения']);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $nodes = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' custom-rich-text ')]/pre/code");
        $this->assertSame(1, $nodes->length);
        $this->assertSame($code, $nodes->item(0)->textContent);
        $this->assertMatchesRegularExpression('/\.custom-rich-text pre\s*\{\s*overflow-x:\s*auto;/', $response->getContent());
    }
}
