<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\BuhlerXxxiConditionsStaging;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Membership\BuhlerConditionsPreparation;
use App\Support\BuhlerLessonPages;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\UsesBuhlerPrivateDisk;
use Tests\TestCase;

final class BuhlerConditionsPreparationTest extends TestCase
{
    use RefreshDatabase;
    use UsesBuhlerPrivateDisk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config()->set('livewire.temporary_file_upload.disk', 'local');
        Storage::fake('local');
        Storage::fake('public');
        $this->fakeBuhlerPrivateDisk();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->app->instance(BuhlerConditionsPreparation::class, new SyntheticBuhlerConditionsPreparation);
    }

    public function test_default_off_explicit_confirmation_and_superadmin_are_required(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get('/admin/buhler-xxxi-conditions-staging')->assertForbidden();
        config()->set('buhler_conditions_admin.xxxi_prepare', true);
        Livewire::test(BuhlerXxxiConditionsStaging::class)->call('prepare')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]))
            ->get('/admin/buhler-xxxi-conditions-staging')->assertForbidden();
        Storage::disk('buhler-private')->assertMissing([$this->target('xxxi'), $this->marker('xxxi')]);
    }

    public function test_both_files_copy_independently_with_no_read_y_or_public_bytes(): void
    {
        $this->operator();
        $this->context();

        foreach (['xxxi', 'xxxii'] as $chapter) {
            config()->set("buhler_conditions_admin.{$chapter}_prepare", true);
            $this->stageFixture($chapter);
            $this->prepare($chapter)->assertHasNoErrors()->assertSet('confirmPreparation', false);
            $this->prepare($chapter)->assertHasNoErrors();
            $this->assertSame(SyntheticBuhlerConditionsPreparation::fixture($chapter), Storage::disk('buhler-private')->get($this->target($chapter)));
            $this->assertSame(SyntheticBuhlerConditionsPreparation::fixture($chapter), Storage::disk('buhler-private')->get($this->source($chapter)));
            $path = Storage::disk('buhler-private')->path($this->target($chapter));
            clearstatcache(true, $path);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(1, stat($path)['nlink']);
            Storage::disk('buhler-private')->assertMissing($this->marker($chapter));
            Storage::disk('public')->assertMissing([$this->target($chapter), $this->source($chapter), $this->marker($chapter)]);
        }
    }

    public function test_prepare_only_uses_private_volume_when_upload_storage_is_shared(): void
    {
        $this->operator();
        $this->context();
        config()->set('buhler_conditions_admin.xxxi_prepare', true);
        $local = Storage::disk('local');
        chmod($local->path(''), 0770);
        try {
            $this->stageFixture('xxxi');
            $this->get('/admin/buhler-xxxi-conditions-staging')->assertOk()->assertDontSee('wire:model="pdf"', false);
            Livewire::test(BuhlerXxxiConditionsStaging::class)->call('_startUpload', 'pdf', [], false)->assertForbidden();
            Livewire::test(BuhlerXxxiConditionsStaging::class)->call('stage')->assertForbidden();
            $this->prepare('xxxi')->assertHasNoErrors();
            Storage::disk('buhler-private')->assertExists($this->target('xxxi'));
            Storage::disk('buhler-private')->assertMissing($this->marker('xxxi'));
            $local->assertMissing([$this->source('xxxi'), $this->target('xxxi'), $this->marker('xxxi')]);
            config()->set('buhler_conditions_admin.xxxi_staging', true);
            $this->get('/admin/buhler-xxxi-conditions-staging')->assertStatus(503);
        } finally {
            chmod($local->path(''), 0700);
        }
    }

    public function test_preparation_rejects_wrong_scope_missing_canonical_xxxi_and_unknown_chapter(): void
    {
        $this->operator();
        config()->set('buhler_conditions_admin.xxxi_prepare', true);
        config()->set('buhler_conditions_admin.xxxii_prepare', true);
        $this->stageFixture('xxxi');
        $this->stageFixture('xxxii');
        $this->prepare('xxxii')->assertStatus(409);
        $this->context(false);
        $this->prepare('xxxi')->assertStatus(409);
        $this->prepare('xxxiv')->assertForbidden();
        $this->prepare('xxxii')->assertHasNoErrors();
        Storage::disk('buhler-private')->assertMissing([$this->target('xxxi'), $this->marker('xxxi'), $this->marker('xxxii')]);
    }

    public function test_an_existing_marker_or_competing_lock_never_allows_a_write(): void
    {
        $this->operator();
        $this->context();
        config()->set('buhler_conditions_admin.xxxi_prepare', true);
        $this->stageFixture('xxxi');
        $disk = Storage::disk('buhler-private');
        $disk->put($this->marker('xxxi'), 'unexpected marker bytes');
        $this->prepare('xxxi')->assertStatus(409);
        $this->assertSame('unexpected marker bytes', $disk->get($this->marker('xxxi')));
        $disk->assertMissing($this->target('xxxi'));
        $disk->delete($this->marker('xxxi'));

        $lock = $disk->path(dirname($this->target('xxxi')).'/.promotion-v1.lock');
        $file = fopen($lock, 'x+b');
        $this->assertIsResource($file);
        chmod($lock, 0600);
        $this->assertTrue(flock($file, LOCK_EX | LOCK_NB));
        try {
            $this->prepare('xxxi')->assertStatus(409);
            $disk->assertMissing([$this->target('xxxi'), $this->marker('xxxi')]);
        } finally {
            fclose($file);
        }
        $this->prepare('xxxi')->assertHasNoErrors();
        $disk->assertMissing($this->marker('xxxi'));
    }

    public function test_foreign_served_bytes_unsafe_modes_and_linked_source_are_left_untouched(): void
    {
        $this->operator();
        $this->context();
        config()->set('buhler_conditions_admin.xxxi_prepare', true);
        $this->stageFixture('xxxi');
        $disk = Storage::disk('buhler-private');
        $source = $disk->path($this->source('xxxi'));
        $this->assertTrue(link($source, $source.'.hardlink'));
        $this->prepare('xxxi')->assertStatus(409);
        unlink($source.'.hardlink');

        $disk->put($this->target('xxxi'), 'untouched');
        $target = $disk->path($this->target('xxxi'));
        chmod($target, 0600);
        $this->prepare('xxxi')->assertStatus(409);
        $this->assertSame('untouched', $disk->get($this->target('xxxi')));
        $disk->put($this->target('xxxi'), SyntheticBuhlerConditionsPreparation::fixture('xxxi'));
        chmod($target, 0644);
        $this->prepare('xxxi')->assertStatus(409);
        clearstatcache(true, $target);
        $this->assertSame(0644, fileperms($target) & 0777);

        $disk->delete($this->target('xxxi'));
        $this->assertTrue(symlink($source, $target));
        $this->prepare('xxxi')->assertStatus(409);
        $this->assertTrue(is_link($target));
        $disk->assertMissing($this->marker('xxxi'));
    }

    private function operator(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
    }

    private function context(bool $createLesson = true): void
    {
        $course = Course::factory()->create(['id' => 343, 'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true]);
        $group = Group::factory()->create(['id' => 81]);
        $course->groups()->attach($group);
        if ($createLesson) {
            Lesson::factory()->for($course)->create(['id' => 2200, 'title' => 'Урок XXXI — Имена числительные']);
        }
    }

    private function prepare(string $chapter)
    {
        return Livewire::test(BuhlerXxxiConditionsStaging::class)
            ->set('supplement', $chapter)
            ->set('confirmPreparation', true)
            ->call('prepare');
    }

    private function stageFixture(string $chapter): void
    {
        $path = $this->source($chapter);
        Storage::disk('buhler-private')->put($path, SyntheticBuhlerConditionsPreparation::fixture($chapter));
        chmod(Storage::disk('buhler-private')->path($path), 0600);
    }

    private function source(string $chapter): string
    {
        return "private-cabinet-staging/buhler-{$chapter}/conditions.pdf";
    }

    private function target(string $chapter): string
    {
        return "paid-supplements/buhler-{$chapter}/buhler-{$chapter}-paid-shiksha-supplement.pdf";
    }

    private function marker(string $chapter): string
    {
        return "paid-supplements/buhler-{$chapter}/ready-v1";
    }
}

final class SyntheticBuhlerConditionsPreparation extends BuhlerConditionsPreparation
{
    public static function fixture(string $chapter): string
    {
        return str_pad("%PDF-1.4\n% Synthetic {$chapter}\n", $chapter === 'xxxi' ? 56919 : 57749, ' ');
    }

    protected function expectedSha256(string $supplement): string
    {
        return hash('sha256', self::fixture($supplement));
    }
}
