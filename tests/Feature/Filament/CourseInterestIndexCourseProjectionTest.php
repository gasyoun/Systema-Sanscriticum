<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseInterestRequestResource;
use App\Filament\Resources\CourseInterestRequestResource\Pages\ListCourseInterestRequests;
use App\Models\Course;
use App\Models\CourseInterestRequest;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CourseInterestIndexCourseProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_loads_only_course_id_and_title_without_losing_labels_or_search(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $course = Course::factory()->create(['title' => 'Учебный курс про падежи']);
        $linked = CourseInterestRequest::create([
            'course_id' => $course->id,
            'name' => 'Тест с курсом',
            'intent' => CourseInterestRequest::INTENT_JOIN,
            'status' => CourseInterestRequest::STATUS_NEW,
        ]);
        $legacy = CourseInterestRequest::create([
            'course_title' => 'Учебный архив синтаксиса',
            'name' => 'Тест без привязки',
            'intent' => CourseInterestRequest::INTENT_RECORDING,
            'status' => CourseInterestRequest::STATUS_DONE,
        ]);
        $empty = CourseInterestRequest::create([
            'name' => 'Тест без названия',
            'intent' => CourseInterestRequest::INTENT_JOIN,
            'status' => CourseInterestRequest::STATUS_NEW,
        ]);

        $this->get('/admin/course-interest-requests')->assertOk()
            ->assertSee($course->title)->assertSee($legacy->course_title)->assertSee($empty->name);
        $this->get('/admin/course-interest-requests/'.$linked->id.'/edit')->assertOk();

        Livewire::test(ListCourseInterestRequests::class)
            ->searchTable('падежи')
            ->assertCanSeeTableRecords([$linked])
            ->assertCanNotSeeTableRecords([$legacy, $empty]);
        Livewire::test(ListCourseInterestRequests::class)
            ->searchTable('синтаксиса')
            ->assertCanSeeTableRecords([$legacy])
            ->assertCanNotSeeTableRecords([$linked, $empty]);

        $rows = CourseInterestRequestResource::getEloquentQuery()->get()->keyBy('id');
        $this->assertSame($course->title, $rows[$linked->id]->courseLabel());
        $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($rows[$linked->id]->course->getAttributes()));
        $this->assertSame($legacy->course_title, $rows[$legacy->id]->courseLabel());
        $this->assertSame('—', $rows[$empty->id]->courseLabel());
        Queue::assertNothingPushed();
    }
}
