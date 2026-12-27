<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Filament\Resources\CourseResource\RelationManagers\TestimonialsRelationManager;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\Testimonial;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseTestimonialAttachGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_attach_search_skips_a_pending_review(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();
        $this->pendingReview();
        $approved = $this->approvedReview('ОДОБРЕННЫЙ-ОТЗЫВ-МАРКЕР');

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $table = Livewire::actingAs($teacherUser)
            ->test(TestimonialsRelationManager::class, [
                'ownerRecord' => $course,
                'pageClass' => EditCourse::class,
            ])
            ->assertOk()
            ->mountTableAction('attach');

        $select = $this->recordSelect($table);
        $pendingHits = $select->getSearchResults('ТЕКСТ-ОЧЕРЕДИ-МАРКЕР');
        $approvedHits = $select->getSearchResults('ОДОБРЕННЫЙ-ОТЗЫВ-МАРКЕР');

        $this->assertSame([], $pendingHits);
        $this->assertSame('Одобренный автор', $approvedHits[$approved->id] ?? null);
        $this->assertArrayNotHasKey(
            Testimonial::query()->where('author_name', 'ОЧЕРЕДЬ-АВТОР')->value('id'),
            $select->getOptions(),
        );
    }

    public function test_teacher_cannot_attach_a_pending_review(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();
        $pending = $this->pendingReview();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        try {
            Livewire::actingAs($teacherUser)
                ->test(TestimonialsRelationManager::class, [
                    'ownerRecord' => $course,
                    'pageClass' => EditCourse::class,
                ])
                ->callTableAction('attach', data: [
                    'recordId' => $pending->id,
                    'sort_order' => 0,
                ]);
        } catch (\Throwable) {
            // A missing record may fail the action. The pivot must stay empty either way.
        }

        $this->assertFalse($course->testimonials()->whereKey($pending->id)->exists());
        $this->assertSame(Testimonial::STATUS_PENDING, $pending->fresh()->moderation_status);
    }

    public function test_teacher_table_hides_an_attached_pending_review(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();
        $pending = $this->pendingReview();
        $course->testimonials()->attach($pending->id, ['sort_order' => 0]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(TestimonialsRelationManager::class, [
                'ownerRecord' => $course,
                'pageClass' => EditCourse::class,
            ])
            ->assertOk()
            ->assertDontSee('ТЕКСТ-ОЧЕРЕДИ-МАРКЕР')
            ->assertDontSee('ОЧЕРЕДЬ-АВТОР');
    }

    public function test_teacher_can_attach_an_approved_visible_review(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();
        $approved = $this->approvedReview('ОДОБРЕННЫЙ-ОТЗЫВ-МАРКЕР');

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(TestimonialsRelationManager::class, [
                'ownerRecord' => $course,
                'pageClass' => EditCourse::class,
            ])
            ->callTableAction('attach', data: [
                'recordId' => $approved->id,
                'sort_order' => 0,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($course->testimonials()->whereKey($approved->id)->exists());

        $this->get('/k/'.$course->slug)
            ->assertOk()
            ->assertSee('ОДОБРЕННЫЙ-ОТЗЫВ-МАРКЕР');
    }

    public function test_admin_cannot_attach_a_pending_review_from_the_course_tab(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $course = Course::factory()->create([
            'slug' => 'kurs-otzyvov-admin',
            'is_visible' => true,
            'is_active' => true,
        ]);
        $pending = $this->pendingReview();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        try {
            Livewire::actingAs($admin)
                ->test(TestimonialsRelationManager::class, [
                    'ownerRecord' => $course,
                    'pageClass' => EditCourse::class,
                ])
                ->callTableAction('attach', data: [
                    'recordId' => $pending->id,
                    'sort_order' => 0,
                ]);
        } catch (\Throwable) {
            // Same as the teacher path: the course tab attaches only approved reviews.
        }

        $this->assertFalse($course->testimonials()->whereKey($pending->id)->exists());
    }

    /** @return array{0: User, 1: Course} */
    private function teacherCourse(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Курс отзывов',
            'slug' => 'kurs-otzyvov-gate',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);

        return [$teacherUser, $course];
    }

    private function pendingReview(): Testimonial
    {
        $pending = new Testimonial;
        $pending->forceFill([
            'author_name' => 'ОЧЕРЕДЬ-АВТОР',
            'body' => 'ТЕКСТ-ОЧЕРЕДИ-МАРКЕР не для панели преподавателя.',
            'rating' => 5,
            'is_visible' => false,
            'moderation_status' => Testimonial::STATUS_PENDING,
        ])->save();

        return $pending;
    }

    private function approvedReview(string $body): Testimonial
    {
        $approved = new Testimonial;
        $approved->forceFill([
            'author_name' => 'Одобренный автор',
            'body' => $body,
            'rating' => 5,
            'is_visible' => true,
            'moderation_status' => Testimonial::STATUS_APPROVED,
        ])->save();

        return $approved;
    }

    private function recordSelect(mixed $table): object
    {
        $form = $table->instance()->getMountedTableActionForm();
        $select = $form->getComponent('mountedTableActionsData.0.recordId');
        $this->assertNotNull($select);

        return $select;
    }
}
