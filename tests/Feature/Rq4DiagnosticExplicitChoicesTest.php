<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Rq4DiagnosticExplicitChoicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_diagnostic_opens_unanswered_but_accepts_deliberate_first_choices(): void
    {
        config(['features.rq4_study' => true]);
        $this->actingAs(User::factory()->create())
            ->post(route('rq4.enroll'), ['prior_exposure' => 'none', 'consent' => '1'])
            ->assertRedirect();

        $phase = ['phase' => 'pre_test'];
        $response = $this->get(route('rq4.diagnostic', $phase))->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);

        $answers = ['answered_ryad' => 'A₁', 'answered_tip' => 'I', 'answered_set' => 'seṭ'];
        foreach ($answers as $name => $firstChoice) {
            $select = $xpath->query("//form[.//input[@name='item_slp1']]//select[@name='{$name}']")->item(0);
            $this->assertInstanceOf(DOMElement::class, $select);
            $this->assertTrue($select->hasAttribute('required'));
            $default = $xpath->query('./option[@selected]', $select)->item(0) ?? $xpath->query('./option[1]', $select)->item(0);
            $this->assertInstanceOf(DOMElement::class, $default);
            $this->assertSame('', $default->getAttribute('value'), "{$name} must not submit a real answer by default");
            $first = $xpath->query('./option[@value!="" and not(@disabled)]', $select)->item(0);
            $this->assertInstanceOf(DOMElement::class, $first);
            $this->assertSame($firstChoice, $first->getAttribute('value'));
        }

        $item = ['item_slp1' => $response->viewData('item')['slp1']];
        $this->post(route('rq4.diagnostic.submit', $phase), $item + $answers)
            ->assertRedirect(route('rq4.diagnostic', $phase));
        $this->assertDatabaseHas('rq4_responses', $phase + $item + $answers);
    }
}
