<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\MaterialUrl;
use Tests\TestCase;

class MaterialUrlDrivePathTest extends TestCase
{
    public function test_drive_file_id_excludes_query_and_fragment_without_view_suffix(): void
    {
        $base = 'https://drive.google.com/file/d/Fake-id_123';
        $expected = 'https://drive.google.com/uc?export=download&id=Fake-id_123';
        $this->assertSame($expected, MaterialUrl::downloadUrl($base.'?usp=sharing#page=42'));
        $this->assertSame($expected, MaterialUrl::downloadUrl($base.'/view?usp=sharing'));
        $keyed = $base.'?resourcekey=0-synthetic';
        $this->assertSame($keyed, MaterialUrl::downloadUrl($keyed));
        $this->assertTrue(MaterialUrl::isLegacyDriveDownloadMissingResourceKey($keyed, $expected.'?resourcekey=0-synthetic'));
        $this->assertFalse(MaterialUrl::isLegacyDriveDownloadMissingResourceKey($keyed, $expected.'&resourcekey=0-synthetic'));
    }
}
