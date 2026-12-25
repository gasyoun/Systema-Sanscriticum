<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CertificateResource;
use App\Filament\Resources\CertificateResource\Pages\EditCertificate;
use App\Models\Certificate;
use App\Models\CertificateMilestone;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Services\CertificateService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

final class CertificateMilestoneCourseFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_the_course_clears_the_previous_milestone_even_when_the_new_course_has_none(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $pdf = Mockery::mock(CertificateService::class);
        $pdf->shouldNotReceive('generatePdf');
        $this->app->instance(CertificateService::class, $pdf);

        $teacher = Teacher::factory()->create();
        // #6231: a teacher may only issue a certificate to a student of the
        // selected course; this test exercises the milestone-clearing rule.
        $author = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $student = User::factory()->create(['name' => 'Синтетический студент']);
        $first = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Учебный курс А']);
        $second = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Учебный курс Б']);
        $third = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Учебный курс В']);

        $firstMilestone = $first->certificateMilestones()->create([
            'title' => 'Веха А',
            'certificate_title' => 'Документ вехи А',
            'trigger_type' => CertificateMilestone::TRIGGER_MANUAL,
        ]);
        $secondMilestone = $second->certificateMilestones()->create([
            'title' => 'Веха Б',
            'certificate_title' => 'Документ вехи Б',
            'trigger_type' => CertificateMilestone::TRIGGER_MANUAL,
        ]);
        $certificate = Certificate::create([
            'user_id' => $student->id,
            'student_name' => $student->name,
            'course_id' => $first->id,
            'course_title' => $firstMilestone->resolvedCertificateTitle(),
            'certificate_milestone_id' => $firstMilestone->id,
            'template' => 'gasuns',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author)->get(CertificateResource::getUrl('edit', ['record' => $certificate]))->assertOk();
        $edit = fn () => Livewire::test(EditCertificate::class, ['record' => $certificate->getRouteKey()]);
        $form = $edit()->assertFormSet(['certificate_milestone_id' => $firstMilestone->id]);
        $form->set('data.course_id', $second->id)->call('save')->assertHasNoFormErrors();

        $certificate->refresh();
        $this->assertSame($second->id, $certificate->course_id);
        $this->assertNull($certificate->certificate_milestone_id);
        $this->assertSame($second->title, $certificate->course_title);
        $this->assertSame($student->name, $certificate->student_name);

        // A new valid selection for course B still works.
        $edit()->assertFormSet(['certificate_milestone_id' => null])
            ->set('data.certificate_milestone_id', $secondMilestone->id)
            ->call('save')
            ->assertHasNoFormErrors();
        $certificate->refresh();
        $this->assertSame($secondMilestone->id, $certificate->certificate_milestone_id);
        $this->assertSame($secondMilestone->resolvedCertificateTitle(), $certificate->course_title);

        // If the selector disappears because the next course has no milestones, the old relation must still be cleared.
        $edit()->set('data.course_id', $third->id)->call('save')->assertHasNoFormErrors();
        $certificate->refresh();
        $this->assertSame($third->id, $certificate->course_id);
        $this->assertNull($certificate->certificate_milestone_id);
        $this->assertSame($third->title, $certificate->course_title);
        $this->get(CertificateResource::getUrl('edit', ['record' => $certificate]))->assertOk();
        $edit()->assertFormSet(['certificate_milestone_id' => null]);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
