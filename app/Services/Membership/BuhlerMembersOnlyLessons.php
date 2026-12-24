<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use App\Support\Roles;
use Illuminate\Support\Collection;

/**
 * Две страницы-конспекта Бюлера (Урок XXX / XXXI) — платный дополнительный
 * материал, а не часть купленного блока. Их видят только плательщики «Шикши»
 * (2000 ₽/мес) или «Ария» (5000 ₽/мес). Персонал видит для проверки.
 *
 * Проверяем НАЛИЧИЕ живого периода нужного тира, а не «максимальный ранг»:
 * ActiveTier может понизить Top, если features.membership_top выключен, а платный
 * период Ария должен сохраняться независимо от витринного флага.
 */
final class BuhlerMembersOnlyLessons
{
    private ?int $buhlerCourseId = null;

    private bool $buhlerCourseResolved = false;

    public function __construct(private readonly ClubEntitlement $entitlement) {}

    /**
     * Идентификация по заголовку сидера + slug курса, а не по прод-id 2199/2200:
     * в чистой базе сидер создаёт другие id, и гейт молча перестал бы работать
     * в тестах и на любом клоне courses.
     */
    public function contains(Lesson $lesson): bool
    {
        if (! in_array((string) $lesson->title, $this->titles(), true)) {
            return false;
        }

        $courseId = $this->buhlerCourseId();

        return $courseId !== null && (int) $lesson->course_id === $courseId;
    }

    public function allowed(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (in_array($user->role, Roles::staff(), true)) {
            return true;
        }

        return $this->entitlement->hasEntitlingTier($user, MembershipTier::Club)
            || $this->entitlement->hasEntitlingTier($user, MembershipTier::Top);
    }

    /**
     * @param  Collection<int, Lesson>  $lessons
     * @return Collection<int, Lesson>
     */
    public function filter(Collection $lessons, ?User $user): Collection
    {
        if ($this->allowed($user)) {
            return $lessons;
        }

        return $lessons->reject(fn (Lesson $lesson): bool => $this->contains($lesson))->values();
    }

    public function message(): string
    {
        return 'Этот материал доступен по подписке «Шикша» или «Арий».';
    }

    /** @return list<string> */
    private function titles(): array
    {
        return array_column(BuhlerLessonPages::pages(), 'title');
    }

    private function buhlerCourseId(): ?int
    {
        if (! $this->buhlerCourseResolved) {
            $this->buhlerCourseResolved = true;
            $id = Course::query()
                ->where('slug', BuhlerLessonPages::COURSE_SLUG)
                ->value('id');
            $this->buhlerCourseId = $id === null ? null : (int) $id;
        }

        return $this->buhlerCourseId;
    }
}
