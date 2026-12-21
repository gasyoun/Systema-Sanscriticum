<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PranaHelpHistoryLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_help_keeps_history_link_identifiable_without_colour_alone(): void
    {
        $response = $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get(route('help.prana-balance'))
            ->assertOk();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        $links = $xpath->query('//a[normalize-space(.) = "истории на вкладке «Прана»"]');
        $this->assertSame(1, $links->length);
        $history = $links->item(0);
        $this->assertInstanceOf(DOMElement::class, $history);
        $this->assertSame(route('student.dashboard').'#prana', $history->getAttribute('href'));
        $this->assertContains('underline', explode(' ', $history->getAttribute('class')));
    }
}
