<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\GrammarLabEntitlement;
use App\Models\User;
use App\Support\GrammarLabAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Прод-аудит 01-12-2026: пункт «Грамматика» рисовался по одному флагу
 * `features.grammar_lab`, а контроллер спрашивает ещё и entitlement
 * (`GrammarLabAccess::canUse`). Студент без гранта видел пункт и получал по клику
 * голый 403 «Нет доступа к Лаборатории грамматики».
 *
 * Инвариант: сайдбар отвечает на ТОТ ЖЕ вопрос, что и контроллер.
 */
final class CabinetNavGrammarLabTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = '/dvaram/grammar-lab';

    public function test_grammar_link_absent_when_flag_is_off(): void
    {
        config(['features.grammar_lab' => false]);

        $this->actingAs(User::factory()->create())
            ->get('/dvaram')
            ->assertOk()
            ->assertDontSee(self::LINK, false);
    }

    public function test_grammar_link_absent_without_entitlement(): void
    {
        config([
            'features.grammar_lab' => true,
            'grammar_lab.entitlement_course_slugs' => [],
        ]);

        $user = User::factory()->create();
        $this->assertFalse(GrammarLabAccess::canUse($user), 'гранта нет — доступ не должен открываться');

        $this->actingAs($user)
            ->get('/dvaram')
            ->assertOk()
            ->assertDontSee(self::LINK, false);
    }

    public function test_grammar_link_present_with_active_grant(): void
    {
        config([
            'features.grammar_lab' => true,
            'grammar_lab.entitlement_course_slugs' => [],
        ]);

        $user = User::factory()->create();
        GrammarLabEntitlement::query()->create([
            'user_id' => $user->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);
        $this->assertTrue(GrammarLabAccess::canUse($user->fresh()));

        $this->actingAs($user)
            ->get('/dvaram')
            ->assertOk()
            ->assertSee(self::LINK, false);
    }
}
