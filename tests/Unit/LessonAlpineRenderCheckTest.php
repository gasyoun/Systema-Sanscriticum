<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\LessonAlpineRenderCheck;
use Tests\TestCase;

class LessonAlpineRenderCheckTest extends TestCase
{
    /** Здоровая страница: полный initial state в x-data, текст чист. */
    public function test_passes_on_complete_alpine_state(): void
    {
        $html = <<<'HTML'
        <!doctype html><html><body>
        <div class="lesson-layout" data-lesson-ai-scope x-data="{
            player: 'youtube',
            currentTime: 0,
            videoDuration: 3600,
            resumeOffered: 42,
            autoScroll: true,
            searchQuery: '',
            activeTab: 'transcript',
            seekTo(sec) { this.currentTime = sec; },
            resumePlayback() { if (this.resumeOffered) { this.seekTo(this.resumeOffered); } },
            escapeHtml(text) {
                return String(text)
                    .replace(/&/g, '\x26amp;')
                    .replace(/\x22/g, '\x26quot;');
            }
        }">
        <button type="button" @click="seekTo(120)">2:00</button>
        <p>Урок первый.</p>
        </div>
        </body></html>
        HTML;

        $this->assertNull(LessonAlpineRenderCheck::check($html));
    }

    /**
     * Сломанная фикстура: ровно класс инцидента 23–24-12 (pre-fix шаблон
     * a8b329e04) — raw `"` внутри double-quoted x-data, причём escapeHtml
     * стоит в x-data ДО seekTo/resumePlayback, как и в pre-fix шаблоне:
     * HTML-парсер (как и браузер) закрывает атрибут на кавычке regex'а,
     * хвост состояния становится видимым текстом, Alpine не маунтится.
     */
    public function test_fails_on_raw_quote_breaking_x_data(): void
    {
        $html = <<<'HTML'
        <!doctype html><html><body>
        <div class="lesson-layout" data-lesson-ai-scope x-data="{
            player: 'youtube',
            currentTime: 0,
            escapeHtml(text) {
                return String(text)
                    .replace(/&/g, '&amp;')
                    .replace(/"/g, '&quot;');
            },
            seekTo(sec) { this.currentTime = sec; },
            resumePlayback() { if (this.resumeOffered) { this.seekTo(this.resumeOffered); } }
        }">
        <p>Урок первый.</p>
        </div>
        </body></html>
        HTML;

        $problem = LessonAlpineRenderCheck::check($html);
        $this->assertNotNull($problem);
        $this->assertStringContainsString('seekTo(sec)', $problem);
        $this->assertStringContainsString('атрибут оборван', $problem);
    }

    /** x-data отсутствует вовсе (атрибут потерян на уровне шаблона). */
    public function test_fails_on_missing_x_data(): void
    {
        $html = '<html><body><div data-lesson-ai-scope><p>Урок.</p></div></body></html>';

        $problem = LessonAlpineRenderCheck::check($html);
        $this->assertNotNull($problem);
        $this->assertStringContainsString('x-data', $problem);
    }

    /** Контейнер урока отсутствует — отдаётся не та страница. */
    public function test_fails_on_missing_lesson_scope(): void
    {
        $html = '<html><body><p>Что-то другое.</p></body></html>';

        $problem = LessonAlpineRenderCheck::check($html);
        $this->assertNotNull($problem);
        $this->assertStringContainsString('data-lesson-ai-scope', $problem);
    }

    /** Утечка JS в видимый текст при полном x-data — отдельный класс порчи. */
    public function test_fails_on_seekto_leaking_into_visible_text(): void
    {
        $html = <<<'HTML'
        <!doctype html><html><body>
        <div class="lesson-layout" data-lesson-ai-scope x-data="{
            player: 'youtube',
            seekTo(sec) { this.currentTime = sec; },
            resumePlayback() { if (this.resumeOffered) { this.seekTo(this.resumeOffered); } }
        }">
        <p>Ошибка: функция seekTo(sec) не определена</p>
        </div>
        </body></html>
        HTML;

        $problem = LessonAlpineRenderCheck::check($html);
        $this->assertNotNull($problem);
        $this->assertStringContainsString('видимый текст', $problem);
    }

    /** Инлайновый <script> — не видимый текст: утечкой не считается. */
    public function test_ignores_script_tags(): void
    {
        $html = <<<'HTML'
        <!doctype html><html><body>
        <div class="lesson-layout" data-lesson-ai-scope x-data="{
            player: 'youtube',
            seekTo(sec) { this.currentTime = sec; },
            resumePlayback() { if (this.resumeOffered) { this.seekTo(this.resumeOffered); } }
        }">
        <script>console.log('seekTo(sec) в скрипте — это нормально');</script>
        </div>
        </body></html>
        HTML;

        $this->assertNull(LessonAlpineRenderCheck::check($html));
    }
}
