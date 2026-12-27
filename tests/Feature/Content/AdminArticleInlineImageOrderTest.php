<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Models\Article;
use App\Models\User;
use App\Support\Roles;
use Awcodes\Curator\Models\Media;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class AdminArticleInlineImageOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_reordered_inline_images_keep_their_order_after_saving_and_reopening_the_draft(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $article = Article::create([
            'slug' => 'fixture-inline-image-order',
            'title' => 'Черновик учебной статьи',
            'body' => '<p>Самостоятельный учебный текст.</p>',
            'is_published' => false,
        ]);

        // Three existing media assets; no upload or article publication.
        $images = collect(['first', 'second', 'third'])->map(function (string $name): Media {
            $path = "media/fixture-{$name}.png";
            $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9WlEucAAAAAASUVORK5CYII=', true);
            Storage::disk('public')->put($path, $bytes);

            return Media::create([
                'disk' => 'public',
                'directory' => 'media',
                'visibility' => 'public',
                'name' => "fixture-{$name}",
                'path' => $path,
                'width' => 1,
                'height' => 1,
                'size' => strlen($bytes),
                'type' => 'image/png',
                'ext' => 'png',
                'alt' => "Учебное изображение {$name}",
            ]);
        });
        foreach ($images as $i => $image) {
            $article->inlineImages()->attach($image->id, ['sort_order' => $i + 1]);
        }
        $ids = $images->pluck('id')->all();

        $edit = Livewire::test(EditArticle::class, ['record' => $article->slug]);
        $state = $edit->get('data.inline_images');
        $this->assertSame($ids, array_column($state, 'id'));
        $keys = array_keys($state);
        $expected = [$ids[2], $ids[0], $ids[1]];

        // The Curator picker's wire:end invokes this exact component action.
        $edit->call('mountFormComponentAction', 'data.inline_images', 'reorder', [
            'items' => [$keys[2], $keys[0], $keys[1]],
        ]);
        $this->assertSame($expected, array_column($edit->get('data.inline_images'), 'id'));
        $edit->call('save')->assertHasNoFormErrors();

        $saved = $article->fresh();
        $reopened = Livewire::test(EditArticle::class, ['record' => $saved->slug]);
        $persisted = $saved->inlineImages()->get();
        $this->assertSame(
            [$expected, $expected, [1, 2, 3]],
            [$persisted->modelKeys(), array_column($reopened->get('data.inline_images'), 'id'), $persisted->pluck('pivot.sort_order')->all()],
        );
        $reopened->assertSeeInOrder(array_map(fn (int $id): string => 'id="snippet-'.$id.'-simple"', $expected), false);
        $this->assertSame('<p>Самостоятельный учебный текст.</p>', $saved->body);
        $this->assertFalse($saved->is_published);
    }
}
