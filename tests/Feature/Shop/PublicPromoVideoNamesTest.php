<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\LandingPage;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicPromoVideoNamesTest extends TestCase
{
    use RefreshDatabase;

    private const WATCH_URL = 'https://vk.com/video-987654321_987654321';

    private const EMBED_URL = 'https://vk.com/video_ext.php?oid=-987654321&id=987654321&hd=2&autoplay=1';

    private const BANNER = '//body/*[contains(concat(" ", normalize-space(@class), " "), " builder-sections ")]/section';

    public function test_guest_video_banner_has_a_named_close_button(): void
    {
        $xpath = $this->getBanner('Вводный урок');
        $link = $this->element($xpath, '/descendant::a');
        $close = $this->element($xpath, '/descendant::button');

        $this->assertSame(self::WATCH_URL, $link->getAttribute('href'));
        $this->assertSame('Смотреть запись', trim($link->textContent));
        $this->assertSame('Закрыть видео', $close->getAttribute('aria-label'));
    }

    public function test_guest_video_banner_renders_a_named_native_dialog_with_a_close_button(): void
    {
        $xpath = $this->getBanner('Вводный урок');
        $dialog = $this->element($xpath, '/descendant::dialog');
        $close = $this->element($xpath, '/descendant::dialog/descendant::button');

        $this->assertSame('Видео: Вводный урок', $dialog->getAttribute('aria-label'));
        $this->assertFalse($dialog->hasAttribute('open'));
        $this->assertSame('button', $close->getAttribute('type'));
        $this->assertSame('Закрыть видео', $close->getAttribute('aria-label'));
    }

    #[DataProvider('titles')]
    public function test_guest_video_frame_has_a_title_without_changing_its_src(string $bannerTitle, string $frameTitle): void
    {
        $frame = $this->element($this->getBanner($bannerTitle), '/descendant::iframe');

        $this->assertSame(self::EMBED_URL, $frame->getAttribute('src'));
        $this->assertSame($frameTitle, $frame->getAttribute('title'));
    }

    public function test_local_banner_links_navigate_without_opening_the_video_modal(): void
    {
        Http::preventStrayRequests();
        foreach ([
            ['/k/fixture-course', false],
            ['/online/format/live', false],
            [url('/k/fixture-course'), false],
            ['#streams', false],
            [self::WATCH_URL, true],
        ] as $i => [$url, $video]) {
            $landing = LandingPage::create([
                'title' => 'Проверка перехода',
                'slug' => 'promo-native-link-'.$i,
                'is_active' => true,
                'is_listed' => false,
                'content' => [[
                    'type' => 'cta_banner_block',
                    'data' => ['title' => 'Тестовый баннер', 'button_text' => 'Перейти к уроку', 'button_url' => $url],
                ]],
            ]);
            $response = $this->get('/'.$landing->slug)->assertOk()->assertViewIs('promo.show');
            $html = $response->getContent();
            preg_match('/<a href="'.preg_quote(e($url), '/').'"[^>]*>/', $html, $opener);
            $this->assertNotEmpty($opener);
            $this->assertSame($video, str_contains($opener[0], '@click.prevent="videoOpen = true"'));
        }
    }

    public static function titles(): array
    {
        return [
            'название записи' => ['Урок: «Санскрит» & чтение', 'Видео: Урок: «Санскрит» & чтение'],
            'пустой заголовок' => ['', 'Видео'],
        ];
    }

    private function getBanner(string $title): DOMXPath
    {
        Http::preventStrayRequests();
        $landing = LandingPage::create([
            'title' => 'Проверка видеобаннера',
            'slug' => 'promo-video-names-fixture',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'cta_banner_block',
                'data' => [
                    'title' => $title,
                    'button_text' => 'Смотреть запись',
                    'button_url' => self::WATCH_URL,
                ],
            ]],
        ]);
        $response = $this->get('/'.$landing->slug)->assertOk()->assertViewIs('promo.show');

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function element(DOMXPath $xpath, string $suffix): DOMElement
    {
        $nodes = $xpath->query(self::BANNER.$suffix);
        $this->assertCount(1, $nodes);
        $node = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
