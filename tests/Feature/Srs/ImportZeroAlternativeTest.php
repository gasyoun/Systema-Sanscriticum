<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsCard;
use App\Services\Srs\AnswerMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ImportZeroAlternativeTest extends TestCase
{
    use RefreshDatabase;

    public static function sources(): array
    {
        return [['anki'], ['memrise']];
    }

    #[DataProvider('sources')]
    public function test_zero_is_not_a_blank_alternative(string $source): void
    {
        Storage::fake('public');
        $disk = Storage::fake('zero_fixture');
        $manifest = json_decode(file_get_contents(base_path("tests/fixtures/{$source}_sample/manifest.json")), true, flags: JSON_THROW_ON_ERROR);
        $manifest['columns']['alt_answers'] = 'alt_answers';
        $manifest['levels'] = [$manifest['levels'][0]];
        $disk->put('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $disk->put('level_01.csv', "devanagari,iast,translation,alt_answers\nशून्य,śūnya,ноль,zero| 0 | |нуль\n");
        $this->artisan("srs:import-{$source}", ['path' => $disk->path('')])->assertSuccessful();
        $card = SrsCard::query()->sole();
        $this->assertSame(['zero', '0', 'нуль'], $card->fields['alt_answers']);
        $this->assertSame(AnswerMatcher::EXACT, (new AnswerMatcher)->match($card, '0'));
    }
}
