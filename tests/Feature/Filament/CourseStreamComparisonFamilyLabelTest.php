<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CourseStreamComparisonFamilyLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_visible_family_label_names_the_select_and_links_its_help(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));

        $response = $this->get('/admin/course-stream-comparison')
            ->assertOk()
            ->assertSee('Ни одной семьи потоков не заведено');
        $dom = new DOMDocument;
        $this->assertTrue($dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xp = new DOMXPath($dom);
        $this->assertSame(1, (int) $xp->evaluate('count(//select[@id="course-stream-family"])'));
        $select = $xp->query('//select[@id="course-stream-family"]')->item(0);
        $this->assertSame('family', $select->getAttribute('wire:model.live'));
        $this->assertSame('Семья потоков', $xp->evaluate('normalize-space(//label[@for="course-stream-family"])'));
        $this->assertSame('course-stream-family-help', $select->getAttribute('aria-describedby'));
        $this->assertSame(1, (int) $xp->evaluate('count(//p[@id="course-stream-family-help"])'));
        $this->assertStringContainsString('пустой список', $xp->evaluate('normalize-space(//p[@id="course-stream-family-help"])'));
        Queue::assertNothingPushed();
    }
}
