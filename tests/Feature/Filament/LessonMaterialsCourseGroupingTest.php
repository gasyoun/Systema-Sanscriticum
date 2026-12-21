<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\LessonMaterials;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class LessonMaterialsCourseGroupingTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_named_courses_have_separate_material_sections(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $a = Course::factory()->create(['title' => 'Учебная фонетика']);
        $b = Course::factory()->create(['title' => 'Учебная фонетика']);
        $other = Course::factory()->create(['title' => 'Артикуляция']);
        foreach ([
            [$a, 'А1', '2026-01-02'], [$b, 'Б1', '2026-01-01'],
            [$a, 'А2', '2026-01-04'], [$b, 'Б2', '2026-01-03'],
            [$other, 'Контроль', '2026-01-06'],
        ] as [$course, $title, $date]) {
            Lesson::factory()->for($course)->create(['title' => $title, 'lesson_date' => $date]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $response = $this->get(LessonMaterials::getUrl())->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);

        $read = static fn (string $selector): array => array_map(
            static fn ($node): string => $xpath->evaluate('normalize-space(.)', $node),
            iterator_to_array($xpath->query($selector)),
        );
        $this->assertSame([
            'Курс: Артикуляция (№'.$other->id.')',
            'Курс: Учебная фонетика (№'.$a->id.')',
            'Курс: Учебная фонетика (№'.$b->id.')',
        ], $read('//main//*[contains(concat(" ", normalize-space(@class), " "), " fi-ta-group-header ")]//h4'));
        $this->assertSame([
            'Контроль', 'А1', 'А2', 'Б1', 'Б2',
        ], $read('//main//tbody//td[contains(concat(" ", normalize-space(@class), " "), " fi-table-cell-title ")]'));
    }
}
