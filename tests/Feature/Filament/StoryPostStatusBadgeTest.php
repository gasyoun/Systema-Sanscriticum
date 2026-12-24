<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\StoryPostResource;
use App\Filament\Resources\StoryPostResource\Pages\ListStoryPosts;
use App\Models\StoryPost;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StoryPostStatusBadgeTest extends TestCase
{
    #[DataProvider('statusLabels')]
    public function test_badge_uses_the_same_caption_as_the_filter_without_changing_the_key_or_color(
        string $state,
        string $label,
        ?string $color,
    ): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $table = StoryPostResource::table(Table::make(new ListStoryPosts));
        $filterOptions = $table->getFilter('status')->getOptions();
        $this->assertSame([
            StoryPost::STATUS_DRAFT => 'Черновик',
            StoryPost::STATUS_APPROVED => 'Одобрено',
            StoryPost::STATUS_PUBLISHED => 'Опубликовано',
            StoryPost::STATUS_SKIPPED => 'Пропущено',
        ], $filterOptions);
        $this->assertSame($label, $filterOptions[$state] ?? $state);

        $record = new StoryPost(['status' => $state]);
        $column = $table->getColumn('status')->record($record);
        $this->assertSame($state, $column->getState());
        $this->assertSame($color, $column->getColor($state));

        $badge = (new Crawler($column->render()->render()))->filter('.fi-badge');
        $this->assertCount(1, $badge);
        $this->assertSame($label, $badge->text());
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function statusLabels(): array
    {
        return [
            'draft' => [StoryPost::STATUS_DRAFT, 'Черновик', 'gray'],
            'approved' => [StoryPost::STATUS_APPROVED, 'Одобрено', 'warning'],
            'published' => [StoryPost::STATUS_PUBLISHED, 'Опубликовано', 'success'],
            'skipped' => [StoryPost::STATUS_SKIPPED, 'Пропущено', 'danger'],
            'unknown state' => ['legacy_status', 'legacy_status', null],
        ];
    }
}
