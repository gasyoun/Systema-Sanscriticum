<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SurveyAudienceFormulaGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_audience_csv_neutralizes_formula_shaped_student_names(): void
    {
        $course = Course::factory()->create(['title' => 'Курс блоков']);
        $stalled = User::factory()->create([
            'name' => '=1+1',
            'email' => 'stalled-formula@example.test',
        ]);
        $progressed = User::factory()->create(['name' => 'Дошедшая']);

        Payment::create([
            'user_id' => $stalled->id,
            'course_id' => $course->id,
            'amount' => 6000,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
        Payment::create([
            'user_id' => $progressed->id,
            'course_id' => $course->id,
            'amount' => 6000,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
        Payment::create([
            'user_id' => $progressed->id,
            'course_id' => $course->id,
            'amount' => 6000,
            'tariff' => 'block_2',
            'status' => 'paid',
        ]);

        $this->artisan('survey:audience churn-block')->expectsOutputToContain('Строк: 1');

        $files = glob(storage_path('app/survey-audience/churn-block-*.csv')) ?: [];
        $this->assertNotEmpty($files);
        $csv = (string) file_get_contents(end($files));

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertDoesNotMatchRegularExpression('/(^|;)=1\+1/m', $csv);

        foreach ($files as $file) {
            @unlink($file);
        }
    }

    public function test_post3m_csv_keeps_ordinary_names_unchanged(): void
    {
        $course = Course::factory()->create();
        $veteran = User::factory()->create([
            'name' => 'Ветеран',
            'email' => 'vet-formula@example.test',
        ]);

        foreach ([1, 2] as $block) {
            Payment::create([
                'user_id' => $veteran->id,
                'course_id' => $course->id,
                'amount' => 6000,
                'tariff' => 'block_'.$block,
                'status' => 'paid',
                'created_at' => now()->subDays(120),
                'updated_at' => now()->subDays(120),
            ]);
        }

        $this->artisan('survey:audience post3m')->expectsOutputToContain('Строк: 1');

        $files = glob(storage_path('app/survey-audience/post3m-*.csv')) ?: [];
        $this->assertNotEmpty($files);
        $csv = (string) file_get_contents(end($files));
        $this->assertStringContainsString('Ветеран', $csv);
        $this->assertStringNotContainsString("'Ветеран", $csv);

        foreach ($files as $file) {
            @unlink($file);
        }
    }
}
