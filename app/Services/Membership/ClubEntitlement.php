<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Collection;

/**
 * Право клубного члена смотреть записи (H2644) — единственный источник правды
 * для «открыт ли этот курс/урок по клубу».
 *
 * Почему это отдельный слой, а не «просто группа». Спецификация (§6) описывает
 * клуб как «Group ← grantAccess() на обычном тарифе». Для когорты (один курс —
 * одна группа) этого достаточно, для каталога — нет: кабинет открывает урок,
 * только если у студента есть ОПЛАЧЕННЫЙ КЛЮЧ ИМЕННО ЭТОГО КУРСА
 * (Lesson::isUnlockedBy(payments.tariff этого course_id)). Членство в группе
 * такого ключа не даёт, поэтому один лишь клубный Group открыл бы студенту
 * список уроков и ни одного урока. Это разрыв в механике, а не недосмотр
 * спецификации: сквозного права «весь каталог» в системе не существовало.
 *
 * Что делает этот класс: там, где кабинет считает ключи доступа, добавляет
 * виртуальный ключ — но ТОЛЬКО для курсов с `club_included = true` и только
 * пока период членства жив. Виртуальный ключ нигде не сохраняется: он живёт
 * в пределах запроса, поэтому истёкшее членство закрывает доступ немедленно,
 * без миграции данных и без «забытых» строк в payments.
 *
 * H2886: этот ключ больше не константа `full` — его берут из
 * `courses.club_access_key`, поэтому полка умеет отдавать один блок курса
 * (`block_N`), а не только курс целиком. Пусто в колонке = `full`.
 *
 * Чего он НАМЕРЕННО не делает — не трогает HomeworkController. Клуб не даёт
 * проверки домашних заданий (§6: «no homework review · no curator time»), и
 * то, что этот гейт остался нетронутым, и есть исполнение запрета: клубный
 * член физически не может занять время куратора.
 */
final class ClubEntitlement
{
    use ReadsMembershipPeriods;

    private ?Course $clubCourse = null;

    private bool $clubCourseResolved = false;

    /** @var array<int, MembershipTier|null> */
    private array $tierCache = [];

    public function enabled(): bool
    {
        return (bool) config('features.club_membership', false);
    }

    public function clubCourse(): ?Course
    {
        if ($this->clubCourseResolved) {
            return $this->clubCourse;
        }

        $this->clubCourseResolved = true;
        $slug = (string) config('membership.club.course_slug', 'club');
        $this->clubCourse = $slug === '' ? null : Course::query()->where('slug', $slug)->first();

        return $this->clubCourse;
    }

    /** Действующее членство. Кэш на экземпляр: гейты дёргают это в цикле по урокам. */
    public function isMember(?User $user): bool
    {
        return $this->activeTierFor($user) instanceof MembershipTier;
    }

    public function activeTierFor(?User $user): ?MembershipTier
    {
        if (! $this->enabled() || ! $user instanceof User) {
            return null;
        }

        if (array_key_exists($user->id, $this->tierCache)) {
            return $this->tierCache[$user->id];
        }

        return $this->tierCache[$user->id] = $this->storedActiveTierFor($user);
    }

    /**
     * Tier stored on live periods. On the offer-OFF path this does not consult
     * the product flag at all: the pre-offer H2744 behaviour (any live period
     * entitles, missing tier_code column degrades to Club) is preserved
     * physically, which is what /dvaram and the legacy club shelf rely on.
     *
     * Dark H2744 must not SELECT tier_code: that column is new, the flag is
     * OFF on prod, and /dvaram still walks this path for the club shelf.
     * 16-08-2026 23:30 UTC cabinet 500 was get(['tier_code']) while the
     * column was absent. Missing-column failsafe keeps H2644 Club behaviour.
     */
    public function storedActiveTierFor(User $user): ?MembershipTier
    {
        // H8790 second-day fix: default-off compatibility. With the offer OFF
        // the historical physical resolver is used unchanged; the verified
        // offer-ON resolver (with cancellation-aware periods) stays below.
        if (! app(ThreeTierOffer::class)->enabled()) {
            return $this->legacyStoredActiveTierFor($user);
        }

        $tiers = $this->entitlingTiersFor($user);

        if ($tiers === []) {
            return null;
        }

        $tier = collect($tiers)
            ->sortByDesc(fn (MembershipTier $value) => $value->rank())
            ->first();

        if ($tier === MembershipTier::Top && ! (bool) config('features.membership_top', false)) {
            $tier = MembershipTier::Club;
        }

        return $tier;
    }

    public function allows(?User $user, string $capability): bool
    {
        // ADR-0018 п.6: персонал не режется capability-гейтом. Иначе manager
        // теряет /library и /skill-drills в своём же кабинете, а cabinet:probe
        // логинится именно менеджером и начинает шуметь в Telegram. Записи
        // исключены намеренно: 'recordings' — право на СОДЕРЖИМОЕ клуба, а не
        // инструмент персонала, и обход там открыл бы уроки клубной полки.
        if ($user instanceof User
            && $capability !== 'recordings'
            && in_array($user->role, Roles::staff(), true)) {
            return true;
        }

        // ADR-0018 п.5: полка owned переживает гейт библиотеки. Записи купленных
        // курсов — оплаченный товар, а не клубная привилегия; 403 на них в первый
        // день запуска был бы отъёмом купленного.
        //
        // H8790: default-off keeps the main-branch historical paid/group
        // predicate; with the offer ON the strict non-SKU, unexpired predicate
        // is used (matching canOpenLibrary).
        if ($capability === 'library' && $user instanceof User
            && (app(ThreeTierOffer::class)->enabled()
                ? $this->ownsRecordings($user)
                : $this->ownsRecordingsLegacy($user))) {
            return true;
        }

        // С 01-12 basic-возможности (библиотека, упражнения, улучшенный кабинет)
        // включаются новой лестницей, даже если старый флаг advanced выключен.
        $ladderOn = app(LadderV2::class)->active();
        if (! (bool) config('features.membership_advanced_features', false)
            && ! $ladderOn
            && $capability !== 'recordings') {
            return false;
        }

        // H8790: подписка на архив записей/полку — отдельная ось от ранга,
        // но только в контуре трёхпланового предложения. Арий (top) и архивные
        // Standard/Professional дают её всегда; Шикша (club) — пока предложение
        // выключено. Рангом это не решается: Club и Standard делят ранг 20, и
        // при одновременных периодах «max rank» мог вернуть Club, отобрав
        // оплаченный архивный продукт. Поэтому смотрим на все живые периоды
        // по отдельности. При выключенном предложении 'recordings' намеренно
        // идёт прежним путём — к настраиваемому минимуму
        // membership.capabilities.recordings (default-off совместимость).
        if ($capability === 'recordings' && app(ThreeTierOffer::class)->enabled()) {
            // H8790: guests have no archive entitlement; never pass null into
            // the User-typed resolver — short-circuit with the instanceof gate.
            return $user instanceof User && $this->archiveEntitlementFor($user);
        }

        $minimum = MembershipTier::tryFrom((string) config("membership.capabilities.{$capability}", ''));
        $active = $this->activeTierFor($user);

        return $minimum instanceof MembershipTier
            && $active instanceof MembershipTier
            && $active->allows($minimum);
    }

    /**
     * H8790: единый предикат «Записей»/библиотеки для трёхпланового контура.
     * Архивное право (Арий, архивные Standard/Professional, легаси Club при
     * выключенном предложении) ИЛИ реальный купленный обычный курс с живым
     * доступом. Членство в кассе/клубе само по себе не считается покупкой курса.
     */
    public function canOpenLibrary(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        // ADR-0018 п.6: те же роли персонала открывают /library, как и при
        // legacy-гейте. 'recordings' этот метод не трогает, поэтому записи
        // клубной полки персоналу по-прежнему не открываются.
        if (in_array($user->role, Roles::staff(), true)) {
            return true;
        }

        // H8790 compatibility: Basic is not sold in the three-plan offer, but
        // an active legacy Basic period (late settlement or a manual grant)
        // must keep the cabinet library navigation it had before rollout.
        // This is navigation only: recordings stay governed by
        // archiveEntitlementFor() and remain false for Basic. Flag OFF keeps
        // its historical path unchanged.
        if (app(ThreeTierOffer::class)->enabled()
            && $this->hasEntitlingTier($user, MembershipTier::Basic)) {
            return true;
        }

        return $this->archiveEntitlementFor($user) || $this->ownsRecordings($user);
    }

    /** Есть ли конкретный живой тир (не максимальный ранг). */
    public function hasEntitlingTier(?User $user, MembershipTier $tier): bool
    {
        return $user instanceof User
            && in_array($tier, $this->entitlingTiersFor($user), true);
    }

    /**
     * Есть ли у человека купленный обычный курс с живым доступом (группа +
     * оплата). Строгий H8790-предикат контура предложения: оплата самой
     * членской SKU не считается покупкой курса, истёкшее окно доступа — тоже.
     */
    private function ownsRecordings(User $user): bool
    {
        if (! $user->groups()->exists()) {
            return false;
        }

        $groupIds = $user->groups()->pluck('groups.id');

        $club = $this->clubCourse();

        return Payment::query()
            ->where('user_id', $user->id)
            ->whereIn('status', Payment::PAID_STATUSES)
            ->where('is_conditional', false)
            ->whereNotNull('course_id')
            // H8790: оплата самой членской SKU не является купленным курсом.
            ->when($club instanceof Course, fn ($q) => $q->where('course_id', '!=', $club->id))
            ->withoutExpiredAccessWindow()
            ->whereHas('course.groups', fn ($q) => $q->whereIn('groups.id', $groupIds))
            ->exists();
    }

    /**
     * Pre-offer paid/group predicate from the main branch, kept verbatim for
     * the default-off compatibility path of allows('library'): no club-SKU
     * exclusion and no unexpired-access filter.
     */
    private function ownsRecordingsLegacy(User $user): bool
    {
        if (! $user->groups()->exists()) {
            return false;
        }

        $groupIds = $user->groups()->pluck('groups.id');

        return Payment::query()
            ->where('user_id', $user->id)
            ->whereIn('status', Payment::PAID_STATUSES)
            ->where('is_conditional', false)
            ->whereNotNull('course_id')
            ->whereHas('course.groups', fn ($q) => $q->whereIn('groups.id', $groupIds))
            ->exists();
    }

    /**
     * Курс входит в клубную полку. Сам курс-членство в полку не входит: он
     * товар, а не содержимое (иначе клуб «открывал» бы сам себя).
     */
    public function courseIsIncluded(?Course $course): bool
    {
        if (! $course instanceof Course || ! (bool) ($course->club_included ?? false)) {
            return false;
        }

        $club = $this->clubCourse();

        return ! ($club instanceof Course && (int) $club->id === (int) $course->id);
    }

    public function coversCourse(?User $user, ?Course $course): bool
    {
        if (! $course instanceof Course) {
            return false;
        }

        $allowlist = app(TopArchiveAllowlist::class);

        if (! $allowlist->allows($user, $course)) {
            return false;
        }

        // Арий: явный список — источник правды. Курс из списка может не стоять
        // на полке (club_included=false), иначе конфиг молча не даёт ничего.
        return $this->allows($user, 'recordings') && (
            $allowlist->listed($user, $course) || $this->courseIsIncluded($course)
        );
    }

    public function streamsOnlyEnabled(): bool
    {
        return (bool) config('features.membership_club_streams_only', false);
    }

    /**
     * H3648: Club/Top cover a specific *recording*, not a purchased course-lesson.
     * Flag OFF keeps the H2744 course-shelf predicate (coversCourse).
     */
    public function coversLesson(?User $user, ?Course $course, ?Lesson $lesson): bool
    {
        if (! $this->streamsOnlyEnabled()) {
            return $this->coversCourse($user, $course);
        }

        return $lesson instanceof Lesson
            && $lesson->isClubStreamRecording()
            && $this->allows($user, 'recordings');
    }

    /**
     * Клуб открывает содержимое урока, а не только видимость курса.
     *
     * При выключенном streams-only это ключ полки (`club_access_key`): блок 1
     * открывает только уроки этого блока. `coversLesson()` при том же флаге
     * совпадает с `coversCourse()` и остаётся гейтом видимости.
     * При включённом streams-only содержимое открывает только запись потока
     * клуба; уроки полки по-прежнему открывает ключ в общем наборе тарифов.
     */
    public function unlocksLesson(?User $user, ?Course $course, ?Lesson $lesson): bool
    {
        if (! $lesson instanceof Lesson || ! $course instanceof Course) {
            return false;
        }

        if ($this->streamsOnlyEnabled()) {
            return $this->coversLesson($user, $course, $lesson);
        }

        return $lesson->isUnlockedBy($this->extraTariffKeys($user, $course));
    }

    /**
     * Ключ доступа, который клуб даёт для этого курса. `full` — весь курс;
     * `block_N` / `block_N_hH` — только соответствующий блок
     * (Lesson::unlockingKeys). Пусто в колонке = `full`, прежнее поведение.
     *
     * H2886: раньше здесь стояла константа `full`, и полка умела ровно одно —
     * «курс целиком». Это делало невыразимым реальный запрос: положить в клуб
     * НАЧАЛЬНЫЙ БЛОК Бюлера, а не 31 урок по ₽8 000 за блок. Форма ключа не
     * изобретается — это те же `block_N`, которыми уже пользуются 1 085 боевых
     * тарифов.
     */
    public function accessKeyFor(Course $course): string
    {
        $key = trim((string) ($course->club_access_key ?? ''));

        return $key === '' ? 'full' : $key;
    }

    /**
     * Виртуальные ключи доступа поверх оплаченных.
     *
     * Асимметрия ниже НАМЕРЕННА: coversCourse() остаётся булевым и продолжает
     * пускать члена на страницу курса и урока (гейт ВИДИМОСТИ), а что именно
     * проиграется — решает ключ. Поэтому при `block_1` член видит курс и список
     * уроков, открыт первый блок, остальное заперто обычным платным гейтом.
     * Разводить эти две роли — не недосмотр: право «видеть курс» и право
     * «открыть урок» в этой системе всегда были разными вопросами.
     *
     * @return list<string>
     */
    public function extraTariffKeys(?User $user, ?Course $course): array
    {
        return $this->coversCourse($user, $course) ? [$this->accessKeyFor($course)] : [];
    }

    /**
     * Человекочитаемый объём клубного доступа — для карточки полки, чтобы
     * «Логика (2024)» в списке не читалась как весь курс, когда клуб отдаёт
     * один блок. NULL = весь курс, подпись не нужна.
     */
    public function scopeLabelFor(Course $course): ?string
    {
        $key = $this->accessKeyFor($course);

        if ($key === 'full') {
            return null;
        }

        if (preg_match('/^block_(\d+)(?:_h(\d+))?$/', $key, $m) === 1) {
            return isset($m[2]) && $m[2] !== ''
                ? 'блок '.$m[1].', часть '.$m[2]
                : 'блок '.$m[1];
        }

        return $key;
    }

    /**
     * Курсы клубной полки для витрины кабинета.
     *
     * @return Collection<int, Course>
     */
    public function shelfFor(?User $user): Collection
    {
        if (! $this->allows($user, 'recordings')) {
            /** @var Collection<int, Course> $empty */
            $empty = Course::query()->whereRaw('1 = 0')->get();

            return $empty;
        }

        $query = Course::query()
            ->where('club_included', true)
            ->where('is_active', true);

        $club = $this->clubCourse();

        // Курс-членство — товар, а не содержимое: он не появляется в полке никогда.
        $shelf = $query->get()
            ->reject(fn (Course $course): bool => $club instanceof Course && (int) $club->id === (int) $course->id)
            ->values();

        // Арий видит и курс из явного списка, даже если тот не стоит на полке:
        // coversCourse() такой курс открывает, значит и в списке он нужен.
        return app(TopArchiveAllowlist::class)->filterShelf($user, $shelf, $club);
    }
}
