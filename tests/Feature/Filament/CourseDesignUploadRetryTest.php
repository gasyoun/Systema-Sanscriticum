<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\CourseDesignAssets;
use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class CourseDesignUploadRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_slot_upload_preserves_the_form_when_the_service_requires_an_image(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $this->actingAs($manager);
        $course = Course::factory()->create(['title' => 'Учебный баннер курса', 'is_active' => true]);

        $url = 'https://example.invalid/fixture-original';
        $form = Livewire::test(CourseDesignAssets::class)
            ->mountTableAction('upload', $course)
            ->setTableActionData(['format' => '9:16', 'psd_url' => $url])
            // Helper text permits a source-only edit for an existing slot,
            // but the service correctly rejects creation without a new image.
            ->callMountedTableAction()
            ->assertNotified(FilamentNotification::make()->title('Не сохранили')->body('Для нового слота нужна картинка.')->danger());
        $this->assertDatabaseCount('course_design_assets', 0);
        $this->assertSame([], Storage::disk('public')->allFiles('course-design'));
        $form->assertTableActionHalted('upload')
            ->assertTableActionDataSet(['format' => '9:16', 'psd_url' => $url]);

        // The user adds only the missing image; the original selection and
        // source link must still be in the same modal (no remount/retyping).
        $form->setTableActionData(['image' => [UploadedFile::fake()->image('fixture.png', 90, 160)]])
            ->callMountedTableAction()->assertHasNoTableActionErrors()
            ->assertTableActionNotMounted('upload')->assertNotified('Слот 9:16 сохранён');
        $saved = CourseDesignAsset::query()->sole();
        $this->assertSame($course->id, $saved->course_id);
        $this->assertSame('9:16', $saved->format);
        $this->assertSame($url, $saved->psd_url);
        $this->assertSame(90, $saved->width);
        $this->assertSame(160, $saved->height);
        Storage::disk('public')->assertExists($saved->path);
        $bytes = Storage::disk('public')->get($saved->path);

        // Normal source-only edits to a previously uploaded slot remain valid.
        $replacement = 'https://example.invalid/fixture-corrected';
        Livewire::test(CourseDesignAssets::class)->mountTableAction('upload', $course)
            ->setTableActionData(['format' => '9:16'])
            ->assertTableActionDataSet(['psd_url' => $url])
            ->setTableActionData(['psd_url' => $replacement])->callMountedTableAction()
            ->assertHasNoTableActionErrors()->assertTableActionNotMounted('upload');
        $this->assertDatabaseCount('course_design_assets', 1);
        $reopened = $saved->fresh();
        $this->assertSame($replacement, $reopened->psd_url);
        $this->assertSame($saved->path, $reopened->path);
        $this->assertSame($bytes, Storage::disk('public')->get($reopened->path));
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
