<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;

class GrammarLabAnswerNormalizationTest extends GrammarLabTestCase
{
    public function test_canonically_equivalent_answer_is_correct_in_practice(): void
    {
        $this->enableLab();
        $this->importFixture();
        $user = $this->student();
        GrammarLabEntitlement::query()->create([
            'user_id' => $user->id,
            'grant_kind' => 'pilot',
        ]);

        $this->actingAs($user)
            ->post('/dvaram/grammar-lab/t/ablaut-grades/practice', ['answer' => "\u{00A0}gun\u{0323}a\u{202F}"])
            ->assertOk()
            ->assertSee('Верно')
            ->assertSee('Дальше');
        $this->assertDatabaseHas('grammar_attempts', ['user_id' => $user->id, 'correct' => true]);
    }
}
