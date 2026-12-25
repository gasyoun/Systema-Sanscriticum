<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoFormConsentDocumentLinksTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_consent_documents_are_native_links_before_the_form_is_submitted(bool $signedIn): void
    {
        $landing = LandingPage::create([
            'title' => 'Тест документов',
            'slug' => 'test-promo-consent-documents',
            'is_active' => true,
            'content' => [['type' => 'form_block', 'data' => []]],
        ]);
        if ($signedIn) {
            $this->actingAs(User::factory()->create());
        }

        $response = $this->get('/'.$landing->slug)->assertOk();
        $page = new Crawler($response->getContent());
        $form = $page->filter('#order-form-anchor form');
        $this->assertCount(1, $form);
        foreach ([
            'pd_consent' => ['/docs/soglasie-pd.pdf', '/docs/privacy.pdf'],
            'is_promo_agreed' => ['/docs/soglasie-promo.pdf'],
        ] as $field => $expected) {
            $label = $form->filterXPath('.//label[.//input[@name="'.$field.'"]]');
            $links = $label->filter('a[href]');
            $this->assertSame($expected, $links->each(fn (Crawler $link) => $link->attr('href')));
            foreach ($links as $link) {
                $this->assertSame('_blank', $link->getAttribute('target'));
                $this->assertFileExists(public_path(ltrim($link->getAttribute('href'), '/')));
            }
        }
    }
}
