<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseMaterialResource;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CourseMaterialEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_library_distinguishes_empty_library_from_no_matches(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'library-teacher@example.test']);
        $course = Course::factory()->create(['title' => 'Синтетическая фонетика', 'teacher_id' => $teacher->id]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $url = CourseMaterialResource::getUrl('index');

        $this->get($url)->assertOk()
            ->assertSeeText('Библиотека ссылок пуста')
            ->assertSeeText('Сюда кладут литературу ссылкой')
            ->assertDontSeeText('Ссылки не найдены');

        CourseMaterial::create([
            'course_id' => $course->id,
            'title' => 'Практикум фонетики',
            'source_url' => 'https://example.test/phonetics.pdf',
            'is_visible' => true,
        ]);
        $this->get($url)->assertOk()->assertSeeText('Практикум фонетики');

        foreach ([
            ['tableSearch' => 'эпиграфика'],
            ['tableFilters' => ['kind' => ['value' => 'audio']]],
            ['tableFilters' => ['is_visible' => ['value' => '0']]],
        ] as $query) {
            $this->get($url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986))->assertOk()
                ->assertSeeText('Ссылки не найдены')
                ->assertSeeText('Измените поисковый запрос или сбросьте фильтры.')
                ->assertDontSeeText('Библиотека ссылок пуста')
                ->assertDontSeeText('Практикум фонетики');
        }

        $this->get($url.'?tableSearch='.rawurlencode('фонетики'))->assertOk()
            ->assertSeeText('Практикум фонетики')
            ->assertDontSeeText('Ссылки не найдены');
    }
}
