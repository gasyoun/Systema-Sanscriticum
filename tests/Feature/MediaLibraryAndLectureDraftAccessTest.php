<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Editor\Resources\LectureDraftResource\Pages\CreateLectureDraft;
use App\Filament\Editor\Resources\LectureDraftResource\Pages\EditLectureDraft;
use App\Filament\Editor\Resources\LectureDraftResource\Pages\ListLectureDrafts;
use App\Filament\Editor\Widgets\LectureProcessingWidget;
use App\Filament\Pages\TeacherGuide;
use App\Livewire\AuthorizedCuratorCuration;
use App\Livewire\AuthorizedCuratorPanel;
use App\Models\LectureDraft;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Awcodes\Curator\Models\Media;
use Awcodes\Curator\Resources\MediaResource\ListMedia;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\ComponentRegistry;
use Tests\TestCase;

class MediaLibraryAndLectureDraftAccessTest extends TestCase
{
    use RefreshDatabase;

    private const MEDIA = 'secret-media-probe';

    private const DRAFT = 'Secret Lecture Draft Probe';

    private User $admin;

    private LectureDraft $draft;

    protected function setUp(): void
    {
        parent::setUp();

        Media::query()->create([
            'disk' => 'public',
            'directory' => 'media',
            'visibility' => 'private',
            'name' => self::MEDIA,
            'path' => 'media/secret-media-probe.pdf',
            'ext' => 'pdf',
            'type' => 'application/pdf',
            'title' => 'Secret Media Probe',
        ]);

        $this->admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->draft = LectureDraft::query()->create([
            'title' => self::DRAFT,
            'status' => LectureDraft::STATUS_DRAFT,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_student_and_guest_cannot_open_the_media_library(): void
    {
        $this->assertSame(
            AuthorizedCuratorPanel::class,
            app(ComponentRegistry::class)->getClass('curator-panel')
        );
        $this->assertSame(
            AuthorizedCuratorCuration::class,
            app(ComponentRegistry::class)->getClass('curator-curation')
        );

        $this->actingAs(User::factory()->create(['role' => null, 'is_admin' => false]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListMedia::class)->assertForbidden();

        Livewire::test(AuthorizedCuratorPanel::class)->assertForbidden();
        Livewire::test(AuthorizedCuratorCuration::class, $this->curationMount())->assertForbidden();

        auth()->logout();
        Livewire::test(ListMedia::class)->assertForbidden();
        Livewire::test(AuthorizedCuratorPanel::class)->assertForbidden();
        Livewire::test(AuthorizedCuratorCuration::class, $this->curationMount())->assertForbidden();
    }

    public function test_teacher_still_cannot_open_the_media_library(): void
    {
        $teacher = Teacher::query()->create([
            'name' => 'Препод медиатеки',
            'email' => 'media-gate-teacher@example.test',
        ]);
        $this->actingAs(User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListMedia::class)->assertForbidden();
        Livewire::test(AuthorizedCuratorPanel::class)->assertForbidden();
        Livewire::test(AuthorizedCuratorCuration::class, $this->curationMount())->assertForbidden();

        $this->get(TeacherGuide::getUrl())->assertOk()->assertDontSee(self::MEDIA);
    }

    public function test_guest_login_page_still_opens_when_the_picker_is_embedded(): void
    {
        auth()->logout();

        $this->get('/admin/login')
            ->assertOk()
            ->assertDontSee(self::MEDIA);
    }

    public function test_panel_staff_still_see_the_media_library(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach ([
            $this->admin,
            User::factory()->create(['role' => Roles::MANAGER]),
            User::factory()->create(['role' => Roles::ACCOUNTANT]),
            User::factory()->create(['is_admin' => true]),
        ] as $user) {
            $this->actingAs($user);
            Livewire::test(ListMedia::class)->assertSee(self::MEDIA);
        }

        $this->actingAs($this->admin);
        $panel = Livewire::test(AuthorizedCuratorPanel::class)->set('search', 'secret-media');
        $this->assertStringContainsString(self::MEDIA, (string) json_encode($panel->get('files')));
        Livewire::test(AuthorizedCuratorCuration::class, $this->curationMount())->assertSee(self::MEDIA);
    }

    /**
     * @return array{media: Media, modalId: string, presets: array<int, mixed>, formats: array<int, mixed>, statePath: string}
     */
    private function curationMount(): array
    {
        return [
            'media' => Media::query()->where('name', self::MEDIA)->firstOrFail(),
            'modalId' => 'probe',
            'presets' => [],
            'formats' => [],
            'statePath' => 'data.image',
        ];
    }

    public function test_student_and_guest_cannot_open_lecture_drafts(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('editor'));

        $student = User::factory()->create([
            'role' => null,
            'is_admin' => false,
            'is_lecture_editor' => false,
        ]);
        $this->actingAs($student);
        Livewire::test(ListLectureDrafts::class)->assertForbidden();
        Livewire::test(CreateLectureDraft::class)->assertForbidden();
        $this->assertForeignDraftHidden($this->draft->id);
        $this->assertDatabaseMissing('lecture_drafts', ['title' => 'Student Created Draft Probe']);

        auth()->logout();
        Livewire::test(ListLectureDrafts::class)->assertForbidden();
        $this->assertSame(1, LectureDraft::query()->count());
    }

    public function test_lecture_editor_sees_only_own_drafts_and_admin_sees_all(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('editor'));

        $editor = User::factory()->create([
            'role' => null,
            'is_admin' => false,
            'is_lecture_editor' => true,
        ]);
        $own = LectureDraft::query()->create([
            'title' => 'Own Editor Draft',
            'status' => LectureDraft::STATUS_DRAFT,
            'created_by' => $editor->id,
        ]);

        $this->actingAs($editor);
        Livewire::test(ListLectureDrafts::class)
            ->assertSee('Own Editor Draft')
            ->assertDontSee(self::DRAFT);
        Livewire::test(EditLectureDraft::class, ['record' => $own->id])->assertSuccessful();
        $this->assertForeignDraftHidden($this->draft->id);

        $this->actingAs($this->admin);
        Livewire::test(ListLectureDrafts::class)->assertSee(self::DRAFT);
    }

    public function test_student_cannot_lock_a_lecture_draft_through_the_processing_widget(): void
    {
        $student = User::factory()->create([
            'name' => 'Student Widget',
            'role' => null,
            'is_admin' => false,
            'is_lecture_editor' => false,
        ]);
        $this->actingAs($student);
        Filament::setCurrentPanel(Filament::getPanel('editor'));

        Livewire::test(LectureProcessingWidget::class, ['record' => $this->draft])->assertForbidden();

        $this->draft->refresh();
        $this->assertNull($this->draft->meta['lock']['user_id'] ?? null);
    }

    public function test_admin_processing_widget_still_locks_the_draft(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('editor'));

        Livewire::test(LectureProcessingWidget::class, ['record' => $this->draft])->assertSuccessful();

        $this->draft->refresh();
        $this->assertSame($this->admin->id, $this->draft->meta['lock']['user_id'] ?? null);
    }

    private function assertForeignDraftHidden(int $draftId): void
    {
        try {
            Livewire::test(EditLectureDraft::class, ['record' => $draftId])->assertForbidden();
        } catch (ModelNotFoundException) {
            $this->assertDatabaseHas('lecture_drafts', ['id' => $draftId]);
        }
    }
}
