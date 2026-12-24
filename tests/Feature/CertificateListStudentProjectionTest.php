<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CertificateResource;
use App\Filament\Resources\CertificateResource\Pages\ListCertificates;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CertificateListStudentProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_certificate_list_only_hydrates_student_id_and_name(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $student = User::factory()->create(['name' => 'Учебный получатель сертификата']);
        $course = Course::factory()->create(['title' => 'Учебный курс сертификата']);
        $certificate = Certificate::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'number' => 'FIXTURE-001',
        ]);
        $before = $certificate->fresh()->getAttributes();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin)->get(CertificateResource::getUrl('index'))->assertOk()
            ->assertSeeText($student->name)
            ->assertSeeText($course->title)
            ->assertSeeText($certificate->number);
        $component = Livewire::test(ListCertificates::class)
            ->assertCanSeeTableRecords([$certificate]);
        $row = $component->instance()->getTableRecords()->first();
        $this->assertSame($certificate->id, $row->id);
        $this->assertSame($student->name, $row->user->name);
        $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($row->user->getAttributes()));

        // Individual record actions retain the normal unprojected query.
        $resolved = $component->instance()->getTableRecord((string) $certificate->id);
        $this->assertSame($student->name, $resolved->user->name);
        $this->assertArrayHasKey('email', $resolved->user->getAttributes());
        $this->assertSame($before, $certificate->fresh()->getAttributes());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
