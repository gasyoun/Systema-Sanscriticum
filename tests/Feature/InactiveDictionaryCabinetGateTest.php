<?php

namespace Tests\Feature;

use App\Livewire\StudentDictionary;
use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Models\User;
use App\Services\Support\StudentAgent\Tools\DictionaryLookupTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InactiveDictionaryCabinetGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_cabinet_dictionary_hides_words_from_an_inactive_dictionary(): void
    {
        [$visible, $hidden] = $this->seedDictionaries();
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get('/dvaram')
            ->assertOk()
            ->assertSee('Visible Cabinet Dictionary Probe')
            ->assertDontSee('Hidden Cabinet Dictionary Probe');

        Livewire::actingAs($student)
            ->test(StudentDictionary::class)
            ->assertSee('Visible Cabinet Dictionary Probe')
            ->assertDontSee('Hidden Cabinet Dictionary Probe')
            ->set('dictionary_id', (string) $hidden->id)
            ->assertDontSee('Hidden Cabinet Dictionary Probe')
            ->set('dictionary_id', (string) $visible->id)
            ->assertSee('Visible Cabinet Dictionary Probe');
    }

    public function test_student_agent_lookup_skips_an_inactive_dictionary(): void
    {
        $this->seedDictionaries();
        $student = User::factory()->create();

        $hidden = app(DictionaryLookupTool::class)->run($student, ['query' => 'hiddenprobe']);
        $visible = app(DictionaryLookupTool::class)->run($student, ['query' => 'visibleprobe']);

        $this->assertTrue($hidden['ok']);
        $this->assertSame([], $hidden['data']['hits']);
        $this->assertTrue($visible['ok']);
        $this->assertSame(['visibleprobe'], array_column($visible['data']['hits'], 'iast'));
    }

    /**
     * @return array{0: Dictionary, 1: Dictionary}
     */
    private function seedDictionaries(): array
    {
        $visible = Dictionary::create(['name' => 'Open Dict', 'is_active' => true]);
        $hidden = Dictionary::create(['name' => 'Hidden Dict', 'is_active' => false]);

        DictionaryWord::create([
            'dictionary_id' => $visible->id,
            'iast' => 'visibleprobe',
            'translation' => 'Visible Cabinet Dictionary Probe',
        ]);
        DictionaryWord::create([
            'dictionary_id' => $hidden->id,
            'iast' => 'hiddenprobe',
            'translation' => 'Hidden Cabinet Dictionary Probe',
        ]);

        return [$visible, $hidden];
    }
}
