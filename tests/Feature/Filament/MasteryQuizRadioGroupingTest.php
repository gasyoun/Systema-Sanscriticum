<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\AccountantMasteryQuiz;
use App\Filament\Pages\TeacherMasteryQuiz;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasteryQuizRadioGroupingTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_and_accountant_quizzes_group_radio_options_per_question(): void
    {
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach ([
            Roles::ADMIN => TeacherMasteryQuiz::class,
            Roles::ACCOUNTANT => AccountantMasteryQuiz::class,
        ] as $role => $page) {
            $user = User::factory()->create(['role' => $role]);
            $response = $this->actingAs($user)->get($page::getUrl())->assertOk();
            $document = new DOMDocument;
            @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
            $xpath = new DOMXPath($document);

            $questions = $xpath->query('//form[@*[name()="wire:submit"]="submit"]/fieldset');
            $this->assertGreaterThan(1, $questions->length);
            $names = [];

            foreach ($questions as $question) {
                $options = $xpath->query('.//label/input[@type="radio"]', $question);
                $this->assertGreaterThan(1, $options->length);

                $name = $options->item(0)->getAttribute('name');
                $this->assertNotSame('', $name);
                $this->assertNotContains($name, $names);
                $names[] = $name;

                /** @var DOMElement $option */
                foreach ($options as $option) {
                    $this->assertSame($name, $option->getAttribute('name'));
                    $this->assertStringStartsWith('answers.', $option->getAttribute('wire:model'));
                }
            }
        }
    }
}
