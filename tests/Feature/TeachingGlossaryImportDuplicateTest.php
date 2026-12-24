<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\TeachingGlossaryCourse;
use App\Models\TeachingGlossaryTerm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TeachingGlossaryImportDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = "cyrillic_form\tlemma_slp1\tru_gloss\tcorpus_freq\tn_files\tn_courses\tambiguous_lemmas\tgloss_provenance";

    public function test_both_modes_reject_the_same_trimmed_pair_and_preserve_the_snapshot(): void
    {
        Http::preventStrayRequests();
        TeachingGlossaryTerm::query()->create([
            'cyrillic_form' => 'прежний', 'lemma_slp1' => 'old', 'corpus_freq' => 80, 'n_files' => 3, 'n_courses' => 1,
        ]);
        TeachingGlossaryCourse::query()->create(['course' => 'Синтетический прежний курс', 'n_headwords' => 35]);

        $path = $this->termsFile([
            "пример\tDarma\tусловная глосса\t25\t2\t1\t\t",
            'пропущенная запись',
            " пример \t Darma \tдругая глосса\t26\t2\t2\t\t",
        ]);
        try {
            foreach ([true, false] as $dryRun) {
                $this->artisan('teaching-glossary:import', ['termsPath' => $path, '--dry-run' => $dryRun])
                    ->expectsOutput('Повтор пары cyrillic_form + lemma_slp1 в TSV глоссария: записи 2 и 4.')
                    ->assertExitCode(1);

                $this->assertDatabaseCount('teaching_glossary_terms', 1);
                $this->assertDatabaseHas('teaching_glossary_terms', ['cyrillic_form' => 'прежний', 'lemma_slp1' => 'old']);
                $this->assertDatabaseCount('teaching_glossary_courses', 1);
                $this->assertDatabaseHas('teaching_glossary_courses', ['course' => 'Синтетический прежний курс']);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_sharing_only_one_key_component_is_allowed(): void
    {
        Http::preventStrayRequests();
        $path = $this->termsFile([
            "пример\tDarma\tпервая лемма\t25\t2\t1\t\t",
            "пример\tkarma\tдругая лемма\t26\t2\t2\t\t",
            "другая форма\tDarma\tта же лемма\t27\t2\t2\t\t",
        ]);
        try {
            $this->artisan('teaching-glossary:import', ['termsPath' => $path, '--dry-run' => true])
                ->expectsOutput('Терминов к записи: 3 (пропущено строк: 0); курсов: 0.')
                ->assertSuccessful();

            $this->assertDatabaseCount('teaching_glossary_terms', 0);
            $this->artisan('teaching-glossary:import', ['termsPath' => $path])->assertSuccessful();
            $this->assertDatabaseCount('teaching_glossary_terms', 3);
            $this->assertDatabaseHas('teaching_glossary_terms', ['cyrillic_form' => 'пример', 'lemma_slp1' => 'Darma']);
            $this->assertDatabaseHas('teaching_glossary_terms', ['cyrillic_form' => 'пример', 'lemma_slp1' => 'karma']);
            $this->assertDatabaseHas('teaching_glossary_terms', ['cyrillic_form' => 'другая форма', 'lemma_slp1' => 'Darma']);
        } finally {
            unlink($path);
        }
    }

    /** @param list<string> $rows */
    private function termsFile(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-terms-');
        $this->assertIsString($path);
        file_put_contents($path, implode("\n", [self::HEADER, ...$rows]));

        return $path;
    }
}
