<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\TeacherGuide;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TeacherGuideNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_in_page_links_reach_their_sections_from_the_teacher_guide(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));

        $response = $this->get(TeacherGuide::getUrl())->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $guide = '//article[contains(concat(" ", normalize-space(@class), " "), " teacher-guide ")]';
        $ids = [];
        foreach ($xpath->query($guide.'//*[@id]') as $target) {
            $id = $target->getAttribute('id');
            $ids[$id] = ($ids[$id] ?? 0) + 1;
        }

        $fragments = [];
        foreach ($xpath->query($guide.'//a[starts-with(@href, "#") and @href != "#"]') as $link) {
            $fragments[] = rawurldecode(substr($link->getAttribute('href'), 1));
        }

        $this->assertContains('выдать-сертификат', $fragments);
        $this->assertContains('добавить-карточки-в-колоду', $fragments);
        foreach (array_unique($fragments) as $fragment) {
            $this->assertSame(1, $ids[$fragment] ?? 0, 'Нет единственной цели для #'.$fragment);
        }
        // «FAQ» каталога документации уже ссылается именно на этот фрагмент.
        $this->assertSame(1, $ids['частые-вопросы'] ?? 0);
    }
}
