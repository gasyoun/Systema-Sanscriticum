<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\TeacherMasteryQuiz;
use App\Models\User;
use App\Support\CabinetMastery;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

use function Livewire\on;

class TeacherMasteryFeedbackAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($dom);
    }

    public function test_teacher_mastery_links_the_error_to_its_question_without_submitting(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $user = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->actingAs($user);

        $questions = CabinetMastery::questionsForDisplay(CabinetMastery::AUDIENCE_TEACHER, $user->id);
        $qid = $questions[0]['id'];
        $selector = '//fieldset[.//input[@name="answers['.$qid.']"]]';
        $url = TeacherMasteryQuiz::getUrl(panel: 'admin');

        $clean = $this->get($url)->assertOk();
        $cleanFields = $this->xpath($clean->getContent())->query($selector);
        $this->assertCount(1, $cleanFields);
        $this->assertFalse($cleanFields->item(0)->hasAttribute('aria-describedby'));

        // Use the ordinary GET with a synthetic validation message; do not grade or write an attempt.
        $stop = on('mount', static function ($component) use ($qid): void {
            if ($component instanceof TeacherMasteryQuiz) {
                $component->addError('answers.'.$qid, 'Отметьте вариант.');
            }
        });

        try {
            $response = $this->get($url)->assertOk()->assertSee('Отметьте вариант.');
        } finally {
            $stop();
        }

        $xpath = $this->xpath($response->getContent());
        $fields = $xpath->query($selector);
        $this->assertCount(1, $fields);
        $field = $fields->item(0);
        $this->assertCount(1, $xpath->query('./p[normalize-space(.)="Отметьте вариант."]', $field));
        $this->assertCount(1, $xpath->query('//fieldset[@aria-describedby]'));

        $id = $field->getAttribute('aria-describedby');
        $this->assertNotSame('', $id);
        $this->assertCount(1, $xpath->query('./p[@id="'.$id.'" and normalize-space(.)="Отметьте вариант."]', $field));
        $this->assertDatabaseEmpty('cabinet_mastery_attempts');
    }
}
