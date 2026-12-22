<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ImportArticlesFromHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DomCrawler\Crawler;

final class ImportArticleHtmlTitleTest extends TestCase
{
    #[DataProvider('titles')]
    public function test_subtitle_element_is_removed_without_deleting_title_words(string $markup, string $expectedTitle, ?string $expectedSubtitle): void
    {
        $hero = (new Crawler($markup))->filter('.article-hero__title');
        $original = $hero->html();
        $em = $hero->filter('em');
        $subtitle = $em->count() > 0 ? trim($em->text()) : null;
        $this->assertSame($expectedSubtitle, $subtitle);

        // Pure DOM extraction; the import command never runs or touches the DB.
        $command = (new ReflectionClass(ImportArticlesFromHtml::class))->newInstanceWithoutConstructor();
        $title = (new ReflectionMethod($command, 'extractTitleWithoutEm'))->invoke($command, $hero, $subtitle);

        $this->assertSame($expectedTitle, $title);
        $this->assertSame($original, $hero->html());
        $this->assertSame($expectedSubtitle, $em->count() > 0 ? trim($em->text()) : null);
    }

    public static function titles(): array
    {
        return [
            'subtitle word also belongs to title' => [
                '<h1 class="article-hero__title">Йога для начинающих<br> <em>Йога</em></h1>',
                'Йога для начинающих', 'Йога',
            ],
            'repeated phrase with emphasis' => [
                '<h1 class="article-hero__title"><strong>Санскрит</strong> и санскрит: <em>Санскрит</em></h1>',
                'Санскрит и санскрит:', 'Санскрит',
            ],
            'ordinary subtitle' => [
                '<h1 class="article-hero__title">Санскрит для взрослого мозга:<br> <em>зачем, как и с чего начать</em></h1>',
                'Санскрит для взрослого мозга:', 'зачем, как и с чего начать',
            ],
            'no subtitle' => [
                '<h1 class="article-hero__title">Санскрит без подзаголовка</h1>',
                'Санскрит без подзаголовка', null,
            ],
        ];
    }
}
