<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Support\GrammarLabSrsDeck;
use Illuminate\Support\Facades\Http;

class GrammarLabPracticeNavigationTest extends GrammarLabTestCase
{
    public function test_card_added_from_practice_has_confirmation_on_return(): void
    {
        $this->enableLab();
        $this->importFixture();
        Http::preventStrayRequests();
        $user = $this->student();
        GrammarLabEntitlement::query()->create(['user_id' => $user->id, 'grant_kind' => 'pilot']);
        $slug = 'ablaut-grades';
        $practice = route('student.grammar-lab.practice', $slug);
        $add = route('student.grammar-lab.srs', $slug);
        $notice = 'Карточка в вашей колоде «Лаборатория грамматики».';

        $this->actingAs($user)->get($practice)->assertOk()->assertDontSeeText($notice);
        $this->post($practice, ['answer' => 'guṇa'])
            ->assertOk()
            ->assertSeeText('Верно')
            ->assertSee('action="'.$add.'"', false);

        $this->from($practice)->post($add)->assertRedirect($practice);
        $this->get($practice)->assertOk()->assertSeeText($notice);
        $this->get($practice)->assertOk()->assertDontSeeText($notice);
        $this->assertSame(1, GrammarLabSrsDeck::deckFor($user)->cards()->count());
    }
}
