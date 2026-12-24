<?php

namespace Tests\Unit;

use App\Support\SanitizedHtml;
use PHPUnit\Framework\TestCase;

class SanitizedHtmlNestedWrapperTest extends TestCase
{
    public function test_unknown_wrappers_recursively_filter_descendants_in_order(): void
    {
        $input = '<div>before<section><span title="fixture" data-fixture="ordinary" class="fixture">synthetic</span><aside><span data-fixture="ordinary">nested</span><!-- marker --></aside><style>/* inert fixture */</style><p><strong>valid</strong></p></section>after</div>';
        $this->assertSame(
            '<div>before<span class="fixture">synthetic</span><span>nested</span><p><strong>valid</strong></p>after</div>',
            SanitizedHtml::render($input),
        );
    }

    public function test_nested_and_direct_allowed_markup_have_the_same_filtering(): void
    {
        $direct = '<a href="fixture:invalid" title="fixture">first</a><a href="/fixture" target="_blank" data-fixture="ordinary">second</a><form><span>discard</span></form><p>end</p>';
        $nested = '<section><aside>'.$direct.'</aside></section>';
        $expected = '<a title="fixture">first</a><a href="/fixture" target="_blank" rel="noopener noreferrer">second</a><p>end</p>';
        $this->assertSame($expected, SanitizedHtml::render($direct));
        $this->assertSame($expected, SanitizedHtml::render($nested));
    }
}
