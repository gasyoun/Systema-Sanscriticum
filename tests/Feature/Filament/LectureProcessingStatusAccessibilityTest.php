<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class LectureProcessingStatusAccessibilityTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $visibleText
     * @param  list<string>  $absentText
     */
    #[DataProvider('bannerStates')]
    public function test_polling_banner_is_a_persistent_status_region(
        array $state,
        array $visibleText,
        array $absentText,
    ): void {
        $html = view('filament.editor.widgets.lecture-processing', array_replace([
            'isProcessing' => false,
            'label' => null,
            'startedAt' => null,
            'lastAi' => null,
            'lockedByOther' => false,
            'lockName' => null,
        ], $state))->render();

        $status = (new Crawler($html))->filter('[role="status"]');
        $this->assertCount(1, $status);
        $this->assertSame('refreshStatus', $status->attr('wire:poll.4s'));
        $this->assertSame('false', $status->attr('aria-atomic'));
        $this->assertNull($status->attr('tabindex'));

        $text = $status->text();
        foreach ($visibleText as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        foreach ($absentText as $unexpected) {
            $this->assertStringNotContainsString($unexpected, $text);
        }

        if ($visibleText === []) {
            $this->assertSame('', $text);
        }
    }

    /** @return array<string, array{array<string, mixed>, list<string>, list<string>}> */
    public static function bannerStates(): array
    {
        return [
            'idle' => [[], [], ['Выполняется:', 'Сейчас редактирует:', 'Последний прогон ИИ:']],
            'processing' => [
                [
                    'isProcessing' => true,
                    'label' => 'Синтетическая обработка',
                    'startedAt' => '2026-01-02T03:04:05+00:00',
                    'lastAi' => ['summary' => 'Предыдущий результат'],
                ],
                ['Выполняется: Синтетическая обработка', '03:04:05'],
                ['Последний прогон ИИ:', 'Сейчас редактирует:'],
            ],
            'other editor' => [
                ['lockedByOther' => true, 'lockName' => 'Редактор теста'],
                ['Сейчас редактирует: Редактор теста'],
                ['Выполняется:', 'Последний прогон ИИ:'],
            ],
            'previous result' => [
                ['lastAi' => ['summary' => 'Синтетический результат']],
                ['Последний прогон ИИ: Синтетический результат'],
                ['Выполняется:', 'Сейчас редактирует:'],
            ],
        ];
    }
}
