<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Lesson;
use App\Services\HindiAttachmentDrills;
use App\Services\HindiAttachmentTextExtractor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

final class HindiAttachmentDocxLineBreakTest extends TestCase
{
    public function test_manual_word_line_breaks_keep_separate_sentences_and_translations(): void
    {
        $lesson = $this->syntheticLessonWithDocx();
        $sentences = app(HindiAttachmentTextExtractor::class)->sentencesFrom($lesson);
        $this->assertSame([
            '«kitāb» — это книга',
            '«pānī» — это вода',
            'तीन',
            'चार',
            'पाँच',
            'प्रकाश',
            '<w:br/> & अक्षर',
        ], array_column($sentences, 'text'));
        $items = app(HindiAttachmentDrills::class)->itemsFor($lesson);
        $translations = collect($items)->where('type', 'translate')->map(fn (array $item): array => [$item['prompt'], $item['answer']])->values()->all();
        $this->assertSame([
            ['Как по-русски: kitāb', 'книга'],
            ['Как по-русски: pānī', 'вода'],
        ], $translations);
    }

    public function test_attachment_drills_regenerate_instead_of_using_pre_line_break_cache(): void
    {
        $lesson = $this->syntheticLessonWithDocx();
        config(['cache.default' => 'array']);
        $path = $lesson->attachments[0];
        $mtime = Storage::disk('public')->lastModified($path);
        $oldKey = 'hindi_attachment_drills:v2:'.$lesson->id.':'.hash('sha256', $path.':'.$mtime.':'.$mtime);
        $stale = [['prompt' => 'stale synthetic joined translation']];
        Cache::forever($oldKey, $stale);

        $items = app(HindiAttachmentDrills::class)->itemsFor($lesson);
        $this->assertSame('Как по-русски: kitāb', $items[0]['prompt']);
        $this->assertSame('книга', $items[0]['answer']);
        $this->assertSame('Как по-русски: pānī', $items[1]['prompt']);
        $this->assertSame('вода', $items[1]['answer']);
        $this->assertSame($stale, Cache::get($oldKey));
    }

    private function syntheticLessonWithDocx(): Lesson
    {
        Storage::fake('public');
        $path = 'lesson_materials/synthetic-manual-breaks.docx';
        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $tmp = $directory.'/synthetic-breaks-'.uniqid().'.docx';
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $xml = <<<'XML'
                <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>«kitāb» — это книга</w:t><w:br/><w:t>«pānī» — это вода</w:t><w:br w:type="textWrapping"/><w:t>तीन</w:t><w:cr/><w:t>चार</w:t><w:tab /><w:t>पाँच</w:t></w:r></w:p><w:p><w:r><w:t>प्र</w:t></w:r><w:r><w:t>काश</w:t></w:r></w:p><w:p><w:r><w:t>&lt;w:br/&gt; &amp; अक्षर</w:t></w:r></w:p></w:body></w:document>
                XML;
            $this->assertTrue($zip->addFromString('word/document.xml', $xml));
            $this->assertTrue($zip->close());
            $this->assertTrue(Storage::disk('public')->put($path, (string) file_get_contents($tmp)));
        } finally {
            @unlink($tmp);
        }

        return (new Lesson)->forceFill(['id' => 987654, 'attachments' => [$path]]);
    }
}
