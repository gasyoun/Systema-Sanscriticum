<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\User;
use Illuminate\Support\Carbon;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class GuestRecordingPlayerNamesTest extends TestCase
{
    public function test_player_controls_name_their_recording_without_changing_players(): void
    {
        $student = new User;
        $student->forceFill(['timezone' => 'Europe/Moscow']);
        $this->actingAs($student);

        $recordings = collect([
            (object) [
                'course' => 'Курс A',
                'title' => 'Урок 1',
                'start' => Carbon::parse('2026-12-01 09:00:00 UTC'),
                'players' => ['YouTube' => 'https://example.test/a-yt', 'RuTube' => 'https://example.test/a-rt'],
            ],
            (object) [
                'course' => 'Курс B',
                'title' => 'Урок 1',
                'start' => Carbon::parse('2026-12-02 09:00:00 UTC'),
                'players' => ['YouTube' => 'https://example.test/b-yt', 'RuTube' => 'https://example.test/b-rt'],
            ],
            (object) [
                'course' => 'Курс C',
                'title' => 'Урок 3',
                'start' => Carbon::parse('2026-12-03 09:00:00 UTC'),
                'players' => ['YouTube' => 'https://example.test/c-yt'],
            ],
        ]);

        $html = view('student.partials.guest-recordings', [
            'guestRecordings' => $recordings,
        ])->render();
        $crawler = new Crawler($html);

        $a = 'Курс A · Урок 1 · '.$recordings[0]->start->copy()->timezone('Europe/Moscow')->translatedFormat('j F Y');
        $b = 'Курс B · Урок 1 · '.$recordings[1]->start->copy()->timezone('Europe/Moscow')->translatedFormat('j F Y');

        $this->assertSame(
            ['Выбор плеера: '.$a, 'Выбор плеера: '.$b],
            $crawler->filter('[role="group"]')->each(fn (Crawler $node) => $node->attr('aria-label')),
        );
        $this->assertSame(
            ['YouTube — '.$a, 'RuTube — '.$a, 'YouTube — '.$b, 'RuTube — '.$b],
            $crawler->filter('button')->each(fn (Crawler $node) => $node->attr('aria-label')),
        );
        $this->assertSame(
            ['YouTube', 'RuTube', 'YouTube', 'RuTube'],
            $crawler->filter('button')->each(fn (Crawler $node) => $node->text()),
        );
        preg_match_all('/@click="([^"]+)"/', $html, $clicks);
        preg_match_all('/:aria-pressed="([^"]+)"/', $html, $pressed);

        $this->assertSame(
            ['player = 0', 'player = 1', 'player = 0', 'player = 1'],
            $clicks[1],
        );
        $this->assertSame(
            ['player === 0', 'player === 1', 'player === 0', 'player === 1'],
            $pressed[1],
        );
        $this->assertSame(
            ['https://example.test/a-yt', 'https://example.test/a-rt', 'https://example.test/b-yt', 'https://example.test/b-rt', 'https://example.test/c-yt'],
            $crawler->filter('iframe')->each(fn (Crawler $node) => $node->attr('src')),
        );
        $this->assertCount(3, $crawler->filter('details'));
    }

    public function test_empty_recordings_do_not_render_a_section(): void
    {
        $crawler = new Crawler(view('student.partials.guest-recordings', [
            'guestRecordings' => collect(),
        ])->render());

        $this->assertCount(0, $crawler->filter('section'));
    }
}
