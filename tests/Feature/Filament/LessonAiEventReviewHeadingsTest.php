<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\LessonAiEvent;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class LessonAiEventReviewHeadingsTest extends TestCase
{
    /**
     * @param  array<string, string>  $contents
     * @param  list<string>  $expectedHeadings
     */
    #[DataProvider('reviewContents')]
    public function test_present_sections_are_navigable_as_subheadings(
        array $contents,
        array $expectedHeadings,
    ): void {
        Http::preventStrayRequests();
        $event = new LessonAiEvent($contents + [
            'user_id' => 41,
            'lesson_id' => 42,
            'task' => 'ask',
            'status' => LessonAiEvent::STATUS_DONE,
            'source' => LessonAiEvent::SOURCE_CACHED,
        ]);
        $event->setRelation('user', null);
        $event->setRelation('lesson', null);
        $html = view('filament.modals.lesson-ai-event', ['event' => $event])->render();
        $crawler = new Crawler($html);

        $this->assertSame(
            $expectedHeadings,
            $crawler->filter('h3')->each(fn (Crawler $heading): string => $heading->text()),
        );

        if (isset($contents['answer_md'])) {
            $this->assertSame('Синтетический ответ', $crawler->filter('.lesson-ai-result strong')->text());
        } else {
            $this->assertCount(0, $crawler->filter('.lesson-ai-result'));
        }

        if ($contents === []) {
            $this->assertStringContainsString('Текста нет:', $crawler->text());
        }
    }

    /** @return array<string, array{array<string, string>, list<string>}> */
    public static function reviewContents(): array
    {
        return [
            'full text' => [
                [
                    'question' => 'Синтетический вопрос',
                    'selection' => 'Синтетический фрагмент',
                    'answer_md' => '**Синтетический ответ**',
                ],
                ['Вопрос ученика', 'Выделенный фрагмент', 'Ответ «Спроси Сократа»'],
            ],
            'answer only' => [
                ['answer_md' => '**Синтетический ответ**'],
                ['Ответ «Спроси Сократа»'],
            ],
            'no text' => [[], []],
        ];
    }
}
