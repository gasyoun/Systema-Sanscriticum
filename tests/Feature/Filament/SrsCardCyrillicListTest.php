<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class SrsCardCyrillicListTest extends TestCase
{
    use RefreshDatabase;

    private function makeDeck(string $key, array $fields): SrsDeck
    {
        $type = SrsNoteType::create([
            'key' => $key,
            'name' => 'Тип фикстуры '.$key,
            'language' => 'sa',
            'fields' => $fields,
        ]);

        return SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => 'Колода фикстуры '.$key,
            'slug' => $key,
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    public function test_teacher_can_see_and_find_a_cyrillic_only_card(): void
    {
        config(['srs.enabled' => true]);
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'srs-cards-teacher@example.test']);
        $cyrillic = $this->makeDeck('fixture-cyr', ['cyrillic', 'translation']);
        $full = $this->makeDeck('fixture-sa', ['devanagari', 'iast', 'cyrillic', 'translation']);
        SrsCard::create([
            'deck_id' => $cyrillic->id,
            'fields' => ['cyrillic' => 'дхарма', 'translation' => 'обязанность'],
            'direction' => 'front_back',
        ]);
        SrsCard::create([
            'deck_id' => $full->id,
            'fields' => ['devanagari' => 'अग्नि', 'iast' => 'agni', 'cyrillic' => 'агни', 'translation' => 'огонь'],
            'direction' => 'front_back',
        ]);
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));

        $this->get('/admin/srs-cards')->assertOk()->assertSeeText('Кириллица')->assertSeeText('дхарма');
        foreach ([
            ['дхарма', 'обязанность', 'огонь'],
            ['agni', 'огонь', 'обязанность'],
            ['огонь', 'agni', 'обязанность'],
        ] as [$query, $shown, $hidden]) {
            $this->get('/admin/srs-cards?'.http_build_query(['tableSearch' => $query]))
                ->assertOk()->assertSeeText($shown)->assertDontSeeText($hidden);
        }
        $this->get('/admin/srs-cards?'.http_build_query(['tableSearch' => 'мантра']))
            ->assertOk()->assertDontSeeText('обязанность')->assertDontSeeText('огонь');
    }
}
