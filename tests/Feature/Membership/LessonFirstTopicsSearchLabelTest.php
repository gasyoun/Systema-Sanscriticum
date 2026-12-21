<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;
use DOMDocument;
use DOMXPath;

final class LessonFirstTopicsSearchLabelTest extends MembershipTestCase
{
    public function test_filtered_topics_keep_a_visible_search_label(): void
    {
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);

        $member = User::factory()->create();
        $this->payClub($member, 1, MembershipTier::Club);

        $response = $this->actingAs($member)->get('/dvaram/lesson-first/topics?q=visarga')
            ->assertOk()
            ->assertSee('visarga-sandhi', false)
            ->assertDontSee('present-class-i', false);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.(string) $response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $form = '//form[@method="GET" and @action="'.route('student.lesson-first-topics').'"]';
        $input = $xpath->query($form.'//input[@name="q" and @value="visarga"]')->item(0);
        $this->assertNotNull($input);

        $id = $input->attributes->getNamedItem('id')?->nodeValue;
        $this->assertNotEmpty($id);
        $label = $xpath->query($form.'//label[@for="'.$id.'"]')->item(0);
        $this->assertSame('Поиск по теме', trim($label?->textContent ?? ''));
        $response->assertSee('Ссылки открываются внутри личного кабинета.')
            ->assertDontSee('Внутренние ссылки только (D6).');
    }
}
