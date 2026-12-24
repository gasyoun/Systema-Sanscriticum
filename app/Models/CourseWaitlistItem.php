<?php

namespace App\Models;

use App\Support\InternalAccounts;
use App\Support\Plural;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Строка «Списка ожидания» (MG ruling 31-08-2026): курс-кандидат, за который
 * голосуют зарегистрированные ученики и который стартует при наборе нужного
 * числа оплат (min_payers, default 8). Денормализованные витринные поля
 * (course_title, teacher_name, slot) живут здесь, пока курс ещё не создан;
 * после привязки course_id витрина продаёт через обычный магазин.
 *
 * Статусы: collecting → payment_open → (payment_deadline_passed) →
 * postponed | scheduled | closed. Лестница переносов (4 попытки из года в год,
 * максимум 4 года): попытка «до конца октября» провалилась → грамматика в
 * январе / прочие в марте; январь/март не начались → июль; июль не начался →
 * сентябрь–октябрь следующего года. earliest_start_at уважается всегда.
 */
class CourseWaitlistItem extends Model
{
    use HasFactory;

    public const STATUSES = [
        'collecting' => 'Сбор голосов',
        'payment_open' => 'Открыта оплата',
        'payment_deadline_passed' => 'Дедлайн оплаты прошёл',
        'postponed' => 'Перенесено',
        'scheduled' => 'Запланировано',
        'closed' => 'Закрыто',
    ];

    public const STATUS_COLLECTING = 'collecting';

    public const STATUS_PAYMENT_OPEN = 'payment_open';

    public const STATUS_PAYMENT_DEADLINE_PASSED = 'payment_deadline_passed';

    public const STATUS_POSTPONED = 'postponed';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_CLOSED = 'closed';

    public const KINDS = [
        'grammar' => 'Грамматика',
        'other' => 'Прочее',
    ];

    public const NOVELTIES = [
        'new' => 'Впервые',
        'repeat' => 'Возвращается',
    ];

    /** Сезон набора (волна 2, MG 01-09-2026): значения поля season (без года). */
    public const SEASON_SLUGS = [
        'autumn' => 'ОСЕНЬ',
        'january' => 'НАЧАЛО',
        'spring' => 'ВЕСНА',
        'summer' => 'ЛЕТО',
    ];

    /** Прогноз голос→оплата (HYPOTHESIS, калибруется после первого цикла). */
    public const VOTE_TO_PAYMENT_K = 0.5;

    /**
     * Сезонные секции витрины (MG 01-09-2026): месяц earliest_start → сезон.
     * сен-окт → осень; ноя-дек → начало следующего года; янв → начало;
     * фев-мар → весна; апр-авг → лето. Твин Uprava render_waitlist_message.py.
     */
    public const SEASON_BY_MONTH = [
        1 => 'january', 2 => 'spring', 3 => 'spring',
        4 => 'summer', 5 => 'summer', 6 => 'summer',
        7 => 'summer', 8 => 'summer',
        9 => 'autumn', 10 => 'autumn',
        11 => 'january', 12 => 'january',
    ];

    /** Хронологический ранг сезона внутри года (январь = начало года N). */
    public const SEASON_RANK = [
        'autumn' => 3,
        'january' => 0,
        'spring' => 1,
        'summer' => 2,
    ];

    /**
     * (year, slug) для секции: поле season приоритетно, иначе инференс из
     * earliest_start. [null, null] — дата уточняется (секция в конце).
     *
     * @return array{0: int|null, 1: string|null}
     */
    public function seasonSection(): array
    {
        $season = $this->season;
        if (is_string($season) && $season !== '' && str_contains($season, '-')) {
            [$year, $slug] = explode('-', $season, 2);
            if (ctype_digit($year) && isset(self::SEASON_RANK[$slug])) {
                return [(int) $year, $slug];
            }
        }

        $earliest = $this->earliest_start_at;
        if ($earliest === null) {
            return [null, null];
        }

        $month = (int) $earliest->format('n');
        $year = (int) $earliest->format('Y');
        $slug = self::SEASON_BY_MONTH[$month];

        // ноя-дек → «НАЧАЛО» следующего календарного года.
        if ($slug === 'january' && $month >= 11) {
            $year++;
        }

        return [$year, $slug];
    }

    /** Ключ сортировки секций: осень N-1 → начало N → весна N → лето N → осень N. */
    public function seasonSortKey(): array
    {
        [$year, $slug] = $this->seasonSection();

        if ($year === null) {
            return [PHP_INT_MAX, 9];
        }

        // autumn N хронологически позже summer N: rank + 1; january N — до весны.
        $rank = $slug === 'january' ? 0 : self::SEASON_RANK[$slug] + 1;

        return [$year, $rank];
    }

    /** Заголовок секции: «ОСЕНЬ 2027», «дата уточняется». */
    public function seasonLabel(): string
    {
        [$year, $slug] = $this->seasonSection();

        if ($year === null) {
            return 'дата уточняется';
        }

        return self::SEASON_SLUGS[$slug].' '.$year;
    }

    protected $fillable = [
        'slug',
        'course_title',
        'course_id',
        'teacher_name',
        'slot',
        'earliest_start_at',
        'season',
        'min_payers',
        'block_price_rub',
        'kind',
        'status',
        'start_attempts',
        'planned_start_at',
        'historical_paid_n',
        'historical_notes',
        'is_listed',
        'sort_order',
    ];

    protected $casts = [
        'earliest_start_at' => 'date',
        'planned_start_at' => 'date',
        'min_payers' => 'integer',
        'block_price_rub' => 'integer',
        'historical_paid_n' => 'integer',
        'start_attempts' => 'integer',
        'is_listed' => 'boolean',
    ];

    protected $attributes = [
        'status' => 'collecting',
        'min_payers' => 8,
        'kind' => 'other',
        'start_attempts' => 0,
        'is_listed' => true,
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Copy for the confirmed complete-course quote, not the price of a
     * purchasable tariff. If the offer changes, don't reuse its old scope.
     */
    public function confirmedFullCoursePriceLabel(): ?string
    {
        if ($this->status !== self::STATUS_COLLECTING
            || $this->slug !== 'tsifrovaya-gramotnost'
            || $this->block_price_rub !== 25_000) {
            return null;
        }

        $course = $this->course;
        if (! $course?->is_visible
            || $course->slug !== 'cifrovaia-gramotnost'
            || (int) $course->lessons_count !== 12) {
            return null;
        }

        return number_format($this->block_price_rub, 0, '.', ' ').' ₽ за весь курс (12 занятий)';
    }

    /**
     * Позиции, которые сейчас стоят на витрине /online/zhdun: в списке и ещё
     * не закрыты / не запланированы. Тот же отбор, что у витрины и у
     * ждун-строки на странице курса.
     */
    public function scopeOnShowcase(Builder $query): Builder
    {
        $ids = implode(',', InternalAccounts::ids());
        $idCol = $query->getModel()->qualifyColumn('id');

        return $query->where('is_listed', true)
            ->whereNotIn('status', [self::STATUS_CLOSED, self::STATUS_SCHEDULED])
            // MG 28-10-2026: «как только порог достигается, снимать, но в порог
            // не считать Ивана и Марциса». Порог считают только студенческие
            // голоса; достигнут — строка уходит с витрины в момент голосования,
            // без ожидания cron-прогона waitlist:process.
            ->where(function (Builder $q) use ($ids, $idCol): void {
                $q->whereNull('min_payers')
                    ->orWhere('min_payers', '<', 1)
                    ->orWhereRaw(
                        '(SELECT COUNT(*) FROM waitlist_votes wv'
                        ." WHERE wv.course_waitlist_item_id = {$idCol}"
                        ." AND wv.user_id NOT IN ({$ids})) < min_payers"
                    );
            });
    }

    public function votes(): HasMany
    {
        return $this->hasMany(WaitlistVote::class, 'course_waitlist_item_id');
    }

    public function voters(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'waitlist_votes', 'course_waitlist_item_id', 'user_id')
            ->withTimestamps()
            ->whereNotIn('users.id', InternalAccounts::ids());
    }

    /**
     * Голос юзера за строку: 1 с юзера (updateOrCreate — повтор обновляет
     * пожелание времени, H4206) + сброс кэша публичного фида. Общий путь для
     * кнопки на /online/zhdun и для голоса гостя, отложенного до входа.
     */
    public function castVoteBy(User $user, ?string $slotPreference): WaitlistVote
    {
        $vote = WaitlistVote::updateOrCreate([
            'course_waitlist_item_id' => $this->getKey(),
            'user_id' => $user->getKey(),
        ], [
            'slot_preference' => $slotPreference,
        ]);

        Cache::forget('public_waitlist:v1');

        return $vote;
    }

    // ================= Витринные производные =================

    /**
     * Голоса студентов: внутренние (staff/owner) аккаунты не считаются нигде —
     * рулинг MG 26-10-2026. Базовая связь votes() остаётся полной: админке
     * нужны все строки, включая собственные голоса сотрудников.
     */
    public function studentVotes(): HasMany
    {
        return $this->votes()->whereNotIn('user_id', InternalAccounts::ids());
    }

    public function votesCount(): int
    {
        return $this->studentVotes()->count();
    }

    /**
     * H5134 — сердечко «Избранное» на карточке ждуна: карточки без карточки
     * курса хранятся по slug (course_id-null сердечки). Отдельно от голосов.
     */
    public function heartsCount(): int
    {
        return CourseFavorite::query()->where('waitlist_slug', $this->slug)->count();
    }

    /** Порог достигнут: привязанный курс открывает оплату автоматически (OpenWaitlistPayment), непривязанный — через прогноз в waitlist:process. */
    public function hasThreshold(): bool
    {
        return $this->votesCount() >= $this->min_payers;
    }

    /**
     * Подпись прогресса голосов — ОДИН источник и для Blade, и для JSON-ответа
     * голосования: блок ждуна перерисовывается на месте, без перезагрузки
     * страницы (PublicWaitlistController отдаёт готовый фрагмент с этой же
     * подписью), поэтому правило и словарь живут здесь, а не в Blade и не в JS.
     *
     * Поверхности говорят по-разному:
     *   card     — карточка каталога: «Кворум набран» / «Осталось: N» (≤ 4) / «N из M голосов»
     *   course   — блок «Сбор голосов» на странице курса: «Кворум набран» / «N из M голосов»
     *   showcase — витрина /online/zhdun: «Кворум набран» / «Осталось доголосовать: N» (≤ 4) / ''
     *
     * $votes — уже посчитанный витринный счётчик (votes_count из withCount по
     * студенческим голосам); без него считаем сами.
     */
    public function progressLabel(string $surface = 'card', ?int $votes = null): string
    {
        $votes = $votes ?? (isset($this->votes_count) ? (int) $this->votes_count : $this->votesCount());
        $min = (int) $this->min_payers;

        if ($votes >= $min) {
            return 'Кворум набран';
        }

        $remaining = max(0, $min - $votes);

        if ($surface === 'showcase') {
            return $remaining <= 4 ? 'Осталось доголосовать: '.$remaining : '';
        }

        if ($surface === 'card' && $remaining <= 4) {
            return 'Осталось: '.$remaining;
        }

        return $votes.' из '.$min.' '.Plural::ru($votes, 'голоса', 'голосов', 'голосов');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ($this->status ?? '—');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? ($this->kind ?? '—');
    }

    /**
     * Прогноз оплат (диапазон) для карточки/админки: голоса × k_голос→оплата,
     * потолок — исторический набор повторного потока (спад 25–60 % прошлого).
     */
    public function forecastPayments(): array
    {
        $votes = $this->votesCount();
        $base = (int) floor($votes * self::VOTE_TO_PAYMENT_K);

        $low = $base;
        $high = $base;

        if ($this->historical_paid_n !== null) {
            // Повторный поток живёт на 25–60 % прошлого набора (данные 2025→2026).
            $ceiling = (int) floor($this->historical_paid_n * 0.6);
            $high = min($high, max($ceiling, $base));
            $low = min($low, $ceiling === 0 ? 0 : max((int) round($low * 0.5), 0));
        }

        return ['low' => max(0, $low), 'high' => max($low, $high)];
    }
}
