<?php

declare(strict_types=1);

namespace Tests\Feature\Banners;

use App\Models\Course;
use App\Models\Group;
use App\Models\LessonBannerTemplate;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LessonBannerPreviewAccessibleNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_buttons_identify_their_course_scope_and_template_version(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Storage::shouldReceive('disk')->never();
        config(['features.lesson_banners' => false]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $course = Course::factory()->create(['title' => 'Учебный курс & «Грамматика»']);
        $group = Group::factory()->create(['name' => 'Учебная группа']);
        $fixture = [
            'course_id' => $course->id,
            'background_disk' => 'public',
            'background_path' => 'unused-preview-fixture.png',
            'width' => 800,
            'height' => 450,
            'spec' => [],
            'is_active' => true,
        ];
        $courseTemplate = LessonBannerTemplate::create($fixture + ['group_id' => null, 'version' => 2]);
        $groupTemplate = LessonBannerTemplate::create($fixture + ['group_id' => $group->id, 'version' => 4]);

        $response = $this->get('/admin/lesson-banners')->assertOk();
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $buttons = [];
        foreach ($document->getElementsByTagName('button') as $button) {
            $action = $button->getAttribute('wire:click');
            if (str_starts_with($action, 'preview(')) {
                $this->assertSame('Превью', trim($button->textContent));
                $buttons[$action] = $button->getAttribute('aria-label');
            }
        }

        $this->assertCount(2, $buttons);
        $this->assertSame('Превью: Учебный курс & «Грамматика» · весь курс · v2', $buttons['preview('.$courseTemplate->id.')'] ?? null);
        $this->assertSame('Превью: Учебный курс & «Грамматика» · Учебная группа · v4', $buttons['preview('.$groupTemplate->id.')'] ?? null);
        Queue::assertNothingPushed();
    }
}
