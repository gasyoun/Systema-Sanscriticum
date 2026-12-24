<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\BuhlerXxxiConditionsStaging;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use App\Support\Impersonation;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;
use Tests\Support\UsesBuhlerPrivateDisk;
use Tests\TestCase;

final class BuhlerXxxiConditionsStagingTest extends TestCase
{
    use RefreshDatabase;
    use UsesBuhlerPrivateDisk;

    private const URI = '/admin/buhler-xxxi-conditions-staging';

    private const STAGED = 'private-cabinet-staging/buhler-xxxi/conditions.pdf';

    private const STAGED_XXXII = 'private-cabinet-staging/buhler-xxxii/conditions.pdf';

    private const SERVED_XXXII = 'paid-supplements/buhler-xxxii/buhler-xxxii-paid-shiksha-supplement.pdf';

    private const READY_XXXII = 'paid-supplements/buhler-xxxii/ready-v1';

    private const SERVED = 'paid-supplements/buhler-xxxi/buhler-xxxi-paid-shiksha-supplement.pdf';

    private const READY = 'paid-supplements/buhler-xxxi/ready-v1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config()->set('buhler_conditions_admin.xxxi_staging', true);
        config()->set('buhler_conditions_admin.xxxii_staging', false);
        config()->set('livewire.temporary_file_upload.disk', 'local');
        Storage::fake('local');
        Storage::fake('public');
        $this->fakeBuhlerPrivateDisk();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_denies_guests_admins_and_impersonation_at_http_entry(): void
    {
        $this->get(self::URI)->assertRedirect();
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]))
            ->get(self::URI)->assertForbidden();
        config()->set('features.staff_impersonation', true);
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->withSession([Impersonation::SESSION_IMPERSONATOR => 1])
            ->get(self::URI)->assertForbidden();
    }

    public function test_staging_disabled_with_even_super_admin_denied(): void
    {
        config()->set('buhler_conditions_admin.xxxi_staging', false);
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(self::URI)->assertForbidden();
    }

    public function test_submit_rechecks_role_after_page_mount(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $component = Livewire::test(BuhlerXxxiConditionsStaging::class);
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        $component->call('stage')->assertForbidden();
        Storage::disk('buhler-private')->assertMissing([self::STAGED, self::SERVED, self::READY]);
    }

    public function test_mount_refuses_a_public_temporary_disk(): void
    {
        config()->set('livewire.temporary_file_upload.disk', 'public');

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(self::URI)->assertStatus(503);
    }

    public function test_mount_refuses_a_writable_shared_local_root_or_linked_temporary_directory(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $root = Storage::disk('local')->path('');
        chmod($root, 0770);
        $this->get(self::URI)->assertStatus(503);
        chmod($root, 0700);

        $tmp = Storage::disk('local')->path('livewire-tmp');
        $this->assertTrue(symlink(Storage::disk('public')->path(''), $tmp));
        $this->get(self::URI)->assertStatus(503);
        unlink($tmp);
    }

    public function test_staging_refuses_published_temporary_upload_target(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        config()->set('filesystems.links', [public_path('oops') => Storage::disk('local')->path('livewire-tmp')]);
        $this->get(self::URI)->assertStatus(503);
    }

    public function test_canonical_lesson_must_exist_and_no_files_written_on_bad_input(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(self::URI)->assertOk();
        $temporary = UploadedFile::fake()->createWithContent('conditions.pdf', FixtureBuhlerXxxiConditionsStaging::fixture());
        Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)
            ->set('pdf', $temporary)
            ->call('stage')->assertStatus(409);
        $this->assertSame([], FileUploadConfiguration::storage()->files(FileUploadConfiguration::directory()));
        $this->canonicalLesson();
        $wrongPdf = UploadedFile::fake()->createWithContent('wrong.pdf', str_pad("%PDF-1.4\n", 56919, 'A'));
        Livewire::test(BuhlerXxxiConditionsStaging::class)
            ->set('pdf', $wrongPdf)
            ->call('stage')
            ->assertHasErrors('pdf');
        Storage::disk('buhler-private')->assertMissing([self::STAGED, self::SERVED, self::READY]);
        Storage::disk('public')->assertMissing(self::STAGED);
    }

    public function test_expected_artifact_stages_idempotently_and_never_activates(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $this->canonicalLesson();
        $bytes = FixtureBuhlerXxxiConditionsStaging::fixture();
        $stage = fn () => Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)
            ->set('pdf', UploadedFile::fake()->createWithContent('conditions.pdf', $bytes))
            ->call('stage');

        $stage()->assertHasNoErrors();
        $stage()->assertHasNoErrors();
        $this->assertSame($bytes, Storage::disk('buhler-private')->get(self::STAGED));
        Storage::disk('buhler-private')->assertMissing([self::SERVED, self::READY]);
        Storage::disk('public')->assertMissing([self::STAGED, self::SERVED]);

        Storage::disk('buhler-private')->put(self::STAGED, 'other');
        $stage()->assertStatus(409);
        $this->assertSame('other', Storage::disk('buhler-private')->get(self::STAGED));

        Storage::disk('buhler-private')->delete(self::STAGED);
        Storage::disk('buhler-private')->put(self::READY, 'existing');
        $stage()->assertHasNoErrors();
        $this->assertSame('existing', Storage::disk('buhler-private')->get(self::READY));
        Storage::disk('buhler-private')->assertMissing(self::SERVED);
        $this->assertSame($bytes, Storage::disk('buhler-private')->get(self::STAGED));
    }

    public function test_existing_matching_bytes_require_private_owned_nonlinked_metadata(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $this->canonicalLesson();
        $bytes = FixtureBuhlerXxxiConditionsStaging::fixture();
        $stage = fn () => Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)
            ->set('pdf', UploadedFile::fake()->createWithContent('conditions.pdf', $bytes))
            ->call('stage');

        $stage()->assertHasNoErrors();
        $file = Storage::disk('buhler-private')->path(self::STAGED);

        chmod($file, 0644);
        $stage()->assertStatus(409);
        clearstatcache(true, $file);
        $this->assertSame(0644, fileperms($file) & 0777);
        chmod($file, 0600);

        $this->assertTrue(link($file, $file.'.hardlink'));
        $stage()->assertStatus(409);
        unlink($file.'.hardlink');

        chmod(dirname($file), 0755);
        $stage()->assertStatus(409);
        chmod(dirname($file), 0700);
        $stage()->assertHasNoErrors();

        rename($file, $file.'.original');
        $this->assertTrue(symlink($file.'.original', $file));
        $stage()->assertStatus(409);
        $this->assertTrue(is_link($file));
        $this->assertSame($bytes, file_get_contents($file.'.original'));
        Storage::disk('buhler-private')->assertMissing([self::SERVED, self::READY]);
    }

    public function test_second_standalone_supplement_stages_without_a_lesson_and_never_activates(): void
    {
        config()->set('buhler_conditions_admin.xxxii_staging', true);
        config()->set('buhler_conditions_admin.xxxi_staging', false);
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $this->canonicalCourse();
        $bytes = FixtureBuhlerXxxiConditionsStaging::fixture('xxxii');

        $wrong = UploadedFile::fake()->createWithContent('wrong-lesson.pdf', FixtureBuhlerXxxiConditionsStaging::fixture());
        Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)
            ->assertSet('supplement', 'xxxii')
            ->set('pdf', $wrong)
            ->call('stage')->assertHasErrors('pdf');
        Storage::disk('buhler-private')->assertMissing([self::STAGED, self::STAGED_XXXII]);

        $stage = fn ($choice) => Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)
            ->set('supplement', $choice)
            ->set('pdf', UploadedFile::fake()->createWithContent('conditions.pdf', $bytes))
            ->call('stage');
        foreach (['xxxi', 'xxxiv'] as $unavailable) {
            Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)->set('supplement', $unavailable)
                ->call('_startUpload', 'pdf', [], false)->assertForbidden();
            Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)->set('supplement', $unavailable)
                ->call('stage')->assertForbidden();
        }

        Storage::disk('buhler-private')->put(self::READY_XXXII, 'pre-existing');
        $stage('xxxii')->assertHasNoErrors();
        $stage('xxxii')->assertHasNoErrors();

        $this->assertSame(0, Lesson::query()->count());
        $this->assertSame($bytes, Storage::disk('buhler-private')->get(self::STAGED_XXXII));
        $this->assertSame('pre-existing', Storage::disk('buhler-private')->get(self::READY_XXXII));
        Storage::disk('buhler-private')->assertMissing([self::SERVED_XXXII, self::STAGED, self::SERVED, self::READY]);
        Storage::disk('public')->assertMissing([self::STAGED_XXXII, self::SERVED_XXXII]);
        $this->assertSame([], FileUploadConfiguration::storage()->files(FileUploadConfiguration::directory()));
    }

    public function test_second_supplement_needs_exact_course_and_associated_group(): void
    {
        config()->set('buhler_conditions_admin.xxxii_staging', true);
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $course = Course::factory()->create(['id' => 343, 'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true]);
        Group::factory()->create(['id' => 81]);
        $stage = fn () => Livewire::test(FixtureBuhlerXxxiConditionsStaging::class)
            ->set('supplement', 'xxxii')
            ->set('pdf', UploadedFile::fake()->createWithContent('conditions.pdf', FixtureBuhlerXxxiConditionsStaging::fixture('xxxii')))
            ->call('stage');

        $stage()->assertStatus(409);
        $course->groups()->attach(81);
        $course->update(['slug' => 'wrong-course']);
        $stage()->assertStatus(409);
        $course->update(['slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => false]);
        $stage()->assertStatus(409);
        Storage::disk('buhler-private')->assertMissing([self::STAGED_XXXII, self::SERVED_XXXII, self::READY_XXXII]);
    }

    private function canonicalLesson(): void
    {
        $course = $this->canonicalCourse();
        Lesson::factory()->for($course)->create([
            'id' => 2200,
            'title' => 'Урок XXXI — Имена числительные',
        ]);
    }

    private function canonicalCourse(): Course
    {
        $course = Course::factory()->create(['id' => 343, 'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true]);
        $group = Group::factory()->create(['id' => 81]);
        $course->groups()->attach($group);

        return $course;
    }
}

// Changes only the server-side hash pin for a synthetic fixture. No actual
// lesson material or runtime test override is required in CI.
final class FixtureBuhlerXxxiConditionsStaging extends BuhlerXxxiConditionsStaging
{
    public static function fixture(string $supplement = 'xxxi'): string
    {
        return str_pad('%PDF-1.4
% Synthetic PHP test fixture
', $supplement === 'xxxi' ? 56919 : 57749, ' ');
    }

    protected function expectedSha256(string $supplement): string
    {
        return hash('sha256', self::fixture($supplement));
    }
}
