<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\MaterialUrl;
use PHPUnit\Framework\TestCase;

final class MaterialUrlEncodedFilenameTest extends TestCase
{
    public function test_encoded_dot_and_extension_are_decoded_for_kind_and_title(): void
    {
        $cases = [
            rawurlencode('पाणिनि').'%2Epdf' => ['pdf', 'पाणिनि'],
            'fixture%2E%50%44%46' => ['pdf', 'fixture'],
            rawurlencode('ātmā').'.%70%64%66' => ['pdf', 'ātmā'],
            'deva%2Fdatta%2Emp3' => ['audio', 'deva/datta'],
        ];
        foreach ($cases as $path => [$kind, $title]) {
            $url = 'https://example.invalid/library/'.$path.'?filename=ignore.zip#fragment';
            $this->assertSame($kind, MaterialUrl::guessKind($url), $path);
            $this->assertSame($title, MaterialUrl::guessTitle($url), $path);
        }
    }

    public function test_existing_plain_paths_and_encoded_slash_preserve_original_filename_semantics(): void
    {
        $cases = [
            'chapter_2-final.pdf' => ['pdf', 'chapter 2 final'],
            'a+b.pdf' => ['pdf', 'a+b'],
            'deva%2Fdatta.pdf' => ['pdf', 'deva/datta'],
            'catalog/'.rawurlencode('pāṇini') => ['page', 'pāṇini'],
            'directory/' => ['page', 'directory'],
            'archive.tar.gz' => ['archive', 'archive tar'],
        ];
        foreach ($cases as $path => [$kind, $title]) {
            $url = 'https://example.invalid/'.$path.'?hint=.mp4';
            $this->assertSame($kind, MaterialUrl::guessKind($url), $path);
            $this->assertSame($title, MaterialUrl::guessTitle($url), $path);
        }
        $this->assertSame('page', MaterialUrl::guessKind(null));
        $this->assertNull(MaterialUrl::guessTitle(null));
    }
}
