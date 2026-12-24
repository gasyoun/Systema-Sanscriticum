<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\BuhlerCohortReleaseState;
use App\Models\Course;
use App\Services\Access\BuhlerCohortReleaseStateReader;
use App\Services\Access\BuhlerCohortReleaseStateWriter;
use App\Support\BuhlerLessonPages;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Schema;

final class BuhlerCohortRelease extends Page
{
    protected static string $view = 'filament.pages.buhler-cohort-release';

    protected static ?string $title = 'Граница выдачи материалов Бюлера';

    protected static ?string $slug = 'buhler-cohort-release';

    public array $data = [
        'group_id' => null, 'last_completed_chapter' => null,
        'expected_generation' => 0, 'confirmed_at' => null, 'evidence' => '',
        'enabled' => false, 'correction' => false,
    ];

    public static function canAccess(): bool
    {
        return BuhlerCohortReleaseStateWriter::canWrite()
            && Schema::hasTable('buhler_cohort_release_states');
    }

    protected function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);
        $course = $this->canonicalCourse();
        $reader = app(BuhlerCohortReleaseStateReader::class);
        $groups = $course?->groups()->select(['groups.id', 'groups.name', 'groups.status'])->get() ?? collect();
        $groups = $groups->groupBy('id')->filter(fn ($rows): bool => $rows->count() === 1)->map(fn ($rows) => $rows->first());
        $states = $course === null ? collect() : $groups->map(fn ($group) => $reader->latest($course->id, $group->id));

        return compact('course', 'groups', 'states');
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);
        $input = $this->validate([
            'data.group_id' => 'required|integer|min:1',
            'data.last_completed_chapter' => 'required|integer|min:0|max:'.BuhlerCohortReleaseState::MAX_CHAPTER,
            'data.expected_generation' => 'required|integer|min:0',
            'data.confirmed_at' => 'required|date_format:Y-m-d H:i:s',
            'data.evidence' => 'required|string|max:120',
            'data.enabled' => 'required|boolean',
            'data.correction' => 'required|boolean',
        ])['data'];

        $course = $this->canonicalCourse();
        abort_unless($course !== null, 404);

        $state = app(BuhlerCohortReleaseStateWriter::class)->record(
            $course->id,
            (int) $input['group_id'],
            (int) $input['expected_generation'],
            (int) $input['last_completed_chapter'],
            CarbonImmutable::createFromFormat('Y-m-d H:i:s', $input['confirmed_at'], 'UTC'),
            trim($input['evidence']),
            (bool) $input['enabled'],
            (bool) $input['correction'],
        );

        $this->data['expected_generation'] = $state->generation;
        $this->data['correction'] = false;
        Notification::make()->title('Отметка записана')->success()->send();
    }

    private function canonicalCourse(): ?Course
    {
        $courses = Course::query()->where('slug', BuhlerLessonPages::COURSE_SLUG)
            ->where('is_active', true)->limit(2)->get();

        return $courses->count() === 1 ? $courses->first() : null;
    }
}
