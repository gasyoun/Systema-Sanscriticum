<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class TeachingGlossaryCourseHeaderTest extends TestCase
{
    public function test_dry_run_rejects_profile_without_exact_documented_header(): void
    {
        foreach ([
            "n_headwords\tcourse\ttop_terms\n25\tSynthetic course\tterm",
            "name\tcount\tterms\nSynthetic course\t25\tterm",
            "Synthetic course\t25\tterm",
            '',
        ] as $profile) {
            $this->assertSame(1, $this->dryRun($profile));
            $this->assertStringContainsString('Неожиданная шапка TSV профиля', Artisan::output());
            $this->assertStringNotContainsString('Терминов к записи', Artisan::output());
        }
    }

    public function test_valid_header_header_only_and_omitted_profile_still_work(): void
    {
        $header = "course\tn_headwords\ttop_terms";
        $this->assertSame(0, $this->dryRun($header."\nSynthetic course\t25\tterm"));
        $this->assertStringContainsString('Терминов к записи: 1 (пропущено строк: 0); курсов: 1.', Artisan::output());
        $this->assertSame(0, $this->dryRun($header));
        $this->assertStringContainsString('курсов: 0.', Artisan::output());
        $this->assertSame(0, $this->dryRun(null));
        $this->assertStringContainsString('курсов: 0.', Artisan::output());
    }

    private function dryRun(?string $profile): int
    {
        $terms = tempnam(sys_get_temp_dir(), 'synthetic-terms-');
        $this->assertIsString($terms);
        $courses = null;
        try {
            file_put_contents($terms, implode("\n", [
                "cyrillic_form\tlemma_slp1\tru_gloss\tcorpus_freq\tn_files\tn_courses\tambiguous_lemmas\tgloss_provenance",
                "пример\tDarma\tусловный перевод\t25\t2\t1\t\t",
            ]));
            $options = ['termsPath' => $terms, '--dry-run' => true];
            if ($profile !== null) {
                $courses = tempnam(sys_get_temp_dir(), 'synthetic-profile-');
                $this->assertIsString($courses);
                file_put_contents($courses, $profile);
                $options['--courses-path'] = $courses;
            }

            return Artisan::call('teaching-glossary:import', $options);
        } finally {
            unlink($terms);
            if ($courses !== null) {
                unlink($courses);
            }
        }
    }
}
