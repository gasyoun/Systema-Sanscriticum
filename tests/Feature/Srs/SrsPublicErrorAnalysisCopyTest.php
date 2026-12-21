<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SrsPublicErrorAnalysisCopyTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/koloda/qa-synthetic-word-guest';

    private const EXISTING_STUDENT_COPY = 'Каждый ответ в повторении пишется в журнал. В кабинете собирается разбор последних ошибок и колода, которая закрывает слабые места — бесплатно вместе с любой колодой.';

    private const GUEST_COPY = 'В пробном режиме ответы не сохраняются. В кабинете можно разобрать последние ошибки и собрать колоду по слабым местам.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();

        $note = SrsNoteType::query()->create([
            'key' => 'qa-synthetic-word-guest',
            'name' => 'Synthetic guest vocabulary',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
        $deck = SrsDeck::query()->create([
            'note_type_id' => $note->id,
            'name' => 'Синтетическая колода слов',
            'slug' => 'qa-synthetic-word-guest',
            'language' => 'sa',
            'visibility' => 'public',
        ]);
        SrsCard::query()->create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['iast' => 'test-word', 'translation' => 'учебное слово'],
        ]);
    }

    public function test_guest_sees_no_history_promise_and_same_registration_link(): void
    {
        $response = $this->get(self::PATH)
            ->assertOk()
            ->assertSee('Прогресс не сохраняется.');

        [$body, $href, $label] = $this->readCta($response);

        $this->assertSame(self::GUEST_COPY, $body);
        $this->assertSame(route('register'), $href);
        $this->assertSame('Создать кабинет и разобрать ошибки', $label);
        $this->assertDatabaseCount('srs_review_states', 0);
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_student_sees_identical_copy_and_cabinet_link(): void
    {
        $user = User::factory()->createQuietly(['email' => 'synthetic-srs-student@example.test']);
        $response = $this->actingAs($user)->get(self::PATH)
            ->assertOk()
            ->assertDontSee('Пробный режим.');

        [$body, $href, $label] = $this->readCta($response);

        $this->assertSame(self::EXISTING_STUDENT_COPY, $body);
        $this->assertSame(url('/dvaram/koloda/stats'), $href);
        $this->assertSame('Открыть разбор ошибок', $label);
        $this->assertDatabaseCount('srs_review_states', 0);
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    private function readCta(TestResponse $response): array
    {
        $html = $response->getContent();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $section = $xpath->query('//*[@data-analytics="error-analysis-cta"]')->item(0);
        $paragraph = $xpath->query('./p', $section)->item(0);
        $link = $xpath->query('./a', $section)->item(0);

        return [
            trim((string) preg_replace('/\s+/u', ' ', $paragraph->textContent)),
            $link->getAttribute('href'),
            trim((string) preg_replace('/\s+/u', ' ', $link->textContent)),
        ];
    }
}
