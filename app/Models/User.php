<?php

namespace App\Models;

use App\Mail\PasswordResetMail;
use App\Services\Messaging\SmsRuChannel;
use App\Services\Prana\PranaSettings;
use App\Support\GreetingName;
use App\Support\Roles;
use App\Support\Timezone;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
// --- ДОБАВЛЯЕМ КЛАССЫ ДЛЯ ЗАЩИТЫ FILAMENT ---
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Sanctum\HasApiTokens;

// --- УКАЗЫВАЕМ, ЧТО ЮЗЕР ИСПОЛЬЗУЕТ ИНТЕРФЕЙС FILAMENT ---
class User extends Authenticatable implements FilamentUser, HasAvatar
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * H5083: порог «существования» аккаунта для auto-trust полуинтегрированных
     * каналов (PayPal/bank claim) — см. isEstablishedClaimStudent().
     */
    public const CLAIM_TRUST_MIN_AGE_DAYS = 7;

    protected $fillable = [
        'name',
        'curator_display_name',
        'email',
        'memrise_username', // H2054 — claim imported Memrise leaderboard points
        'password',
        'wants_email_announcements',
        'wants_messenger_announcements',
        'newsletter_subscribed_at',
        // H4663 note (аудит периметра 14-09, п.9): is_admin / role / teacher_id /
        // is_lecture_editor / prana_balance ОСТАЮТСЯ в $fillable — 162 тестовых
        // файла создают персонал через User::factory()->create([...role...]) и
        // DatabaseSeeder передаёт role в firstOrCreate; выведение этих полей
        // сломает их все. Компенсирующий контроль: единственный HTTP-путь к
        // User.create/update — Filament UserResource с явными полями; гейт
        // mass-assignment-эскалации — тест UserResource (см. AUDIT doc §F9).
        'is_admin',
        'role',
        'teacher_id',
        'is_lecture_editor',
        'lesson_ai_tester',      // тестировщик ИИ-помощника занятия (ставит суперадмин)
        'buhler_block_club_gate_waiver', // личное исключение из гейта блоков 13+ Бюлера
        'telegram_id',           // <-- Добавили для Telegram
        'telegram_username',     // @username TG (без @); ловим при привязке/сообщении
        'telegram_auth_token',   // <-- Добавили для Telegram
        'telegram_connected_at', // когда привязал TG-бота
        'vk_id',
        'vk_auth_token',         // одноразовый токен привязки VK (см. VkController::connect)
        'vk_connected_at',       // когда привязал ВК-бота
        'avatar_path',           // путь к скачанной аватарке TG/VK (public-диск)
        'avatar_synced_at',      // когда последний раз синхронизировали аватарку
        'max_user_id',
        'instagram',
        'facebook',
        // --- НОВЫЕ ПОЛЯ ИЗ EXCEL ---
        'phone',
        'city',      // H3909 — спрашиваем у каждого ученика (MG 02-09-2026)
        'greeting_name', // имя для обращения в уведомлениях; пусто = из name
        'country',   // H3909 — спрашиваем у каждого ученика (MG 02-09-2026)
        // H4434 — timezone localization (MG 09-09-2026): постоянная зона + временное
        // пребывание (оверрайд с датой возврата) + источник постоянной зоны.
        'timezone',
        'tz_override',
        'tz_override_until',
        'tz_source',
        'global_status',
        'note',
        'last_login_at',
        'cabinet_invite_sent_at',
        'last_activity_at',
        'last_login_ip',
        'login_count',
        'total_time_spent',
        'total_lessons_opened',
        'prana_balance',
        'referral_credit',
        'streak_days',
        'streak_last_day',
        // Надёжность: блокирует loyalty-скидку, обещания и conditional-доступ.
        'is_unreliable',
        'unreliable_reason',
        'unreliable_marked_at',
        'unreliable_marked_by',
        'unreliable_auto',
        'discipline_improved_since',
        // Атрибуция при регистрации (A1) — захват UTM/реферера на первом визите +
        // необязательное поле онбординга.
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'click_id',
        // HTTP-реферер регистрации. Имя http_referrer (а не referrer), чтобы не
        // затенять relation referrer() (BelongsTo через referred_by).
        'http_referrer',
        'lead_id',
        'birth_year',
        // H4663 (аудит периметра 14-09, п.9): is_admin / role / teacher_id /
        // is_lecture_editor / prana_balance выведены из $fillable — латентный
        // privilege escalation при первом же fill($request->...).
        // Запись только явным кодом: fill через сервисы/Filament с forceFill
        // или setattr. Seeder/синхронизация is_admin в booted() не зависят от
        // $fillable (пишут через свойства модели напрямую).
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'telegram_auth_token',
        'vk_auth_token',
    ];

    // ВАЖНО: это ДОЛЖНО быть свойство `$casts`, а не метод `casts()`.
    // Метод `casts()` появился только в Laravel 11 — на Laravel 10 (этот проект,
    // 10.50.x) Eloquent читает исключительно свойство `$casts` (см. HasAttributes::getCasts),
    // поэтому метод молча игнорировался и НИ ОДИН каст не применялся (datetime приходили
    // строками, is_admin — строкой, password не хешировался кастом и т.п.).
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_admin' => 'boolean',
        'wants_email_announcements' => 'boolean',
        'wants_messenger_announcements' => 'boolean',
        'newsletter_subscribed_at' => 'datetime',
        'is_lecture_editor' => 'boolean',
        'lesson_ai_tester' => 'boolean',
        'buhler_block_club_gate_waiver' => 'boolean',
        'lesson_ai_trial_used' => 'integer',
        'last_login_at' => 'datetime',
        'cabinet_invite_sent_at' => 'datetime',
        'welcome_email_sent_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'telegram_connected_at' => 'datetime',
        'vk_connected_at' => 'datetime',
        'avatar_synced_at' => 'datetime',
        'login_count' => 'integer',
        'total_time_spent' => 'integer',
        'total_lessons_opened' => 'integer',
        'prana_balance' => 'integer',
        'is_unreliable' => 'boolean',
        'unreliable_auto' => 'boolean',
        'unreliable_marked_at' => 'datetime',
        'discipline_improved_since' => 'date',
        'tz_override_until' => 'date',
        // H6352-r5: второй фактор админ-ролей — секрет и резервные коды
        // шифруются at-rest, метка подтверждения читается как datetime.
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'encrypted:array',
        'two_factor_confirmed_at' => 'datetime',
    ];

    /**
     * H4434 — эффективная IANA-таймзона ученика (MG 09-09-2026).
     *
     * Приоритет: активный оверрайд временного пребывания → постоянная зона →
     * null (кабинет трактует null как Europe/Moscow, приложение живёт в МСК).
     * Оверрайд «протухает» лениво по дате — без крона: после tz_override_until
     * ученик автоматически возвращается на постоянную зону.
     */
    public function effectiveTimezone(): ?string
    {
        return $this->activeTravelTimezone() ?? (Timezone::isValid($this->timezone) ? $this->timezone : null);
    }

    public function activeTravelTimezone(): ?string
    {
        $override = $this->tz_override;

        if (Timezone::isValid($override)) {
            // DATE включительно в месте пребывания, а не момент полуночи МСК.
            $until = $this->tz_override_until;
            if ($until === null || today($override)->toDateString() <= $until->toDateString()) {
                return $override;
            }
        }

        return null;
    }

    /**
     * H4434 — живёт ли ученик не по московскому времени. Управляет dual-display:
     * МСК-резидентам показываем как раньше, нон-МСК — «11:00 МСК · 16:00 ваше».
     */
    public function isNonMskTimezone(): bool
    {
        $tz = $this->effectiveTimezone();

        return $tz !== null && $tz !== 'Europe/Moscow';
    }

    /**
     * Нормализация email — единый источник правды для идентичности.
     *
     * Доступ студента привязан к оплатам, оплаты — к email. Раньше сравнение шло
     * по точной строке (`where('email', ...)`), поэтому `Anna@Mail.ru` и
     * `anna@mail.ru` считались РАЗНЫМИ людьми: старый студент не мог войти и
     * плодились дубли-сироты без курсов. Приводим к нижнему регистру + trim.
     * Локальная часть формально регистрозависима по RFC, но на практике все
     * провайдеры трактуют её регистронезависимо — лоуэркейс безопасен и стандартен.
     *
     * Мутатор ниже нормализует ВСЕ записи через Eloquent (create/update/fill/forceFill);
     * на стороне ЧТЕНИЯ те же правила применяет `normalizeEmail()` перед запросом
     * (login / сброс пароля / поиск на чекауте).
     */
    public static function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $email = trim($email);

        return $email === '' ? '' : mb_strtolower($email);
    }

    /**
     * Защитный паттерн users.email (MG 04-10-2026: мусор вида «имя фамилия»,
     * телефон или @хэндл не должен попадать в поле впредь — импорт 22-04).
     * MariaDB-трансляция с [:space:] живёт в миграции users_email_valid —
     * править парой. PHP-regex: @see self::setEmailAttribute().
     */
    public const EMAIL_PATTERN = '^[^@\s]+@[^@\s]+\.[^@\s]+$';

    public function setEmailAttribute(?string $value): void
    {
        $email = self::normalizeEmail($value);

        // Громкий отказ на непустой не-адрес: формы и Filament отсекает
        // валидация `email`, этот барьер для скриптов/импортов через Eloquent.
        // Сырые SQL-вставки ловит CHECK users_email_valid (уровень БД).
        if ($email !== null && $email !== ''
            && preg_match('/'.self::EMAIL_PATTERN.'/i', $email) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'users.email: "%s" — не валидный email. Для заведомо без-email-учеников используйте плейсхолдер slug-<id>@no-email.com и SuppressedEmail::suppress().',
                $email
            ));
        }

        $this->attributes['email'] = $email;
    }

    /**
     * H4462 — аудит-след тихой перезаписи пароля (инцидент 09-09-2026: smoke-студент
     * id=6857 перезаписан локальным актором без единой строки в логах).
     *
     * Мутатор перехватывает ЛЮБУЮ запись `password` через Eloquent (fill/update/
     * forceFill/свойство), потому что set-мутатор в Laravel 10 имеет приоритет над
     * `hashed`-кастом (setAttribute() -> hasSetMutator() раньше castAttributeAsHashedString()).
     * Логика хеширования повторяет castAttributeAsHashedString(): null -> null,
     * уже-хеш -> как есть, иначе Hash::make.
     *
     * Логируем только ПЕРЕзапись у существующего пользователя: был валидный хеш,
     * стал ДРУГОЙ валидный хеш. Это ровно класс инцидента, который надо видеть.
     * Создание и пустое значение — не логируем (шум), повторная установка того же
     * хеша — тоже (нет факта перезаписи). В контексте — id/email записи и writer
     * (CLI-команда с argv / HTTP-запрос с ip+session+auth id). Ни пароля, ни хеша.
     */
    public function setPasswordAttribute(#[\SensitiveParameter] $value): void
    {
        $original = $this->getOriginal('password');

        $wasHashed = is_string($original)
            && $original !== ''
            && Hash::isHashed($original);

        $this->attributes['password'] = match (true) {
            $value === null => null,
            is_string($value) && $value !== '' && Hash::isHashed($value) => $value,
            $value === '' => '',
            default => Hash::make($value),
        };

        $newHash = $this->attributes['password'];

        if (! $wasHashed || ! is_string($newHash) || $newHash === '') {
            return;
        }

        if ($this->exists && $newHash !== $original) {
            $this->logPasswordRewrite();
        }
    }

    /** H4462 — одна строка security-лога на фактическую перезапись хеша существующего пользователя. */
    private function logPasswordRewrite(): void
    {
        if (app()->runningInConsole()) {
            // argv[1] под `artisan test` — флаг phpunit (--colors=always...); ищем
            // первый не-флаговый токен: имя artisan-команды или «unknown».
            $argv = $_SERVER['argv'] ?? [];
            $command = 'unknown';

            foreach (array_slice($argv, 1) as $token) {
                if (is_string($token) && $token !== '' && ! str_starts_with($token, '-')) {
                    $command = $token;

                    break;
                }
            }

            $writer = 'cli:'.$command;
        } else {
            $writer = 'http:'.(Request::ip() ?? 'unknown');
        }

        // Аудит не должен ломать бизнес-запись: под Log::spy() в тестах channel()
        // может вернуть null, а любой Throw в логировании отменил бы save().
        try {
            $logger = Log::channel(config('services.password_audit.channel', 'stack'));

            $logger?->info('password.rewritten', [
                'user_id' => $this->id,
                'email' => $this->email,
                'writer' => $writer,
                'auth_id' => auth()->id(),
                'session_id' => app()->runningInConsole()
                    ? null
                    : (substr((string) session()->getId(), 0, 12) ?: null),
            ]);
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * Подписан ли пользователь на рассылку (H324) — открывает «полку подписчика»
     * в кабинете. НЕ влияет на платный доступ.
     */
    public function isNewsletterSubscriber(): bool
    {
        return $this->newsletter_subscribed_at !== null;
    }

    /**
     * Нормализуем @username Telegram: убираем ведущий @ и пробелы.
     * Регистр НЕ трогаем — Telegram трактует username регистронезависимо,
     * но показываем как прислал клиент. Пустую строку считаем «нет username».
     */
    public static function normalizeTelegramUsername(?string $username): ?string
    {
        if ($username === null) {
            return null;
        }

        $username = trim($username);
        $username = preg_replace('~^https?://t\.me/~i', '', $username) ?? $username;
        $username = preg_replace('~^t\.me/~i', '', $username) ?? $username;
        $username = ltrim($username, '@');
        $username = trim($username, " \t\n\r\0\x0B/");

        return $username === '' ? null : $username;
    }

    /**
     * Публичный URL аватарки студента (скачанной из TG/VK) или null, если фото
     * нет — тогда во вьюхах показываем инициал-кружок. Единый источник правды
     * для всех мест отображения (helpdesk, карточка, Filament-аватар).
     */
    public function avatarUrl(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        return Storage::disk('public')->url($this->avatar_path);
    }

    /** Filament подхватывает это для топбара/меню/таблиц (интерфейс HasAvatar). */
    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatarUrl();
    }

    /** Прямая ссылка на Telegram-профиль студента (или null, если @username не пойман). */
    public function telegramLink(): ?string
    {
        return $this->telegram_username ? 'https://t.me/'.$this->telegram_username : null;
    }

    /**
     * Запомнить @username из входящего апдейта бота, если он изменился.
     * Идемпотентно: ничего не пишет, когда username тот же или пустой.
     * Возвращает true, если запись обновлена.
     */
    public function rememberTelegramUsername(?string $username): bool
    {
        $normalized = self::normalizeTelegramUsername($username);

        if ($normalized === null || $normalized === $this->telegram_username) {
            return false;
        }

        $this->forceFill(['telegram_username' => $normalized])->save();

        return true;
    }

    public function isUnreliable(): bool
    {
        return (bool) $this->is_unreliable;
    }

    /**
     * Имя куратора, которое видит студент при ответе в чате: псевдоним, если задан,
     * иначе ФИО.
     */
    public function curatorDisplayName(): string
    {
        $alias = trim((string) $this->curator_display_name);

        return $alias !== '' ? $alias : (string) $this->name;
    }

    /**
     * Как обращаться к студенту в уведомлениях: только имя, без фамилии,
     * отчества и города. Ручное `greeting_name` (карточка, чекаут) важнее
     * автоматического разбора `name`.
     */
    public function greetingName(string $fallback = 'Друг'): string
    {
        $manual = trim((string) $this->greeting_name);

        return $manual !== '' ? $manual : GreetingName::of($this->name, $fallback);
    }

    public function scopeUnreliable($query)
    {
        return $query->where('is_unreliable', true);
    }

    /**
     * Поднять флаг неблагонадёжности. `$auto=true` означает срабатывание
     * UnreliabilityAuditor по порогу просрочек; ручной marker оставляет $auto=false
     * — это нужно, чтобы при последующем «снять флаг» не было сомнений, кто его
     * выставил. Discipline_improved_since сбрасываем: новый отсчёт начнётся
     * после того, как поведение фактически исправится.
     */
    public function markUnreliable(string $reason, ?self $by = null, bool $auto = false): void
    {
        $this->forceFill([
            'is_unreliable' => true,
            'unreliable_reason' => $reason,
            'unreliable_marked_at' => now(),
            'unreliable_marked_by' => $by?->id,
            'unreliable_auto' => $auto,
            'discipline_improved_since' => null,
        ])->save();
    }

    public function clearUnreliable(?self $by = null): void
    {
        $this->forceFill([
            'is_unreliable' => false,
            'unreliable_reason' => null,
            'unreliable_marked_at' => null,
            'unreliable_marked_by' => $by?->id,
            'unreliable_auto' => false,
            'discipline_improved_since' => null,
        ])->save();
    }

    // ==========================================
    // ФЕЙСКОНТРОЛЬ В АДМИНКУ
    // ==========================================
    public function canAccessPanel(Panel $panel): bool
    {
        return match ($panel->getId()) {
            'editor' => $this->isAdminLike() || (bool) $this->is_lecture_editor,
            default => $this->isAdminLike() || $this->isTeacher() || $this->isManager() || $this->isAccountant(),
        };
    }

    // ==========================================
    // ХЕЛПЕРЫ РОЛЕЙ
    // ==========================================
    public function isSuperAdmin(): bool
    {
        return $this->role === Roles::SUPER_ADMIN;
    }

    /**
     * Персональное исключение из гейта оплаты блоков 13+ Бюлера.
     * Включает только суперадмин — тумблер в карточке студента в админке.
     */
    public function hasBuhlerBlockClubGateWaiver(): bool
    {
        return (bool) $this->buhler_block_club_gate_waiver;
    }

    public function isAdmin(): bool
    {
        return $this->role === Roles::ADMIN;
    }

    public function isTeacher(): bool
    {
        return $this->role === Roles::TEACHER;
    }

    public function isManager(): bool
    {
        return $this->role === Roles::MANAGER;
    }

    public function isAccountant(): bool
    {
        return $this->role === Roles::ACCOUNTANT;
    }

    /**
     * super_admin или admin — то, что раньше понималось под is_admin.
     */
    public function isAdminLike(): bool
    {
        return in_array($this->role, Roles::adminLike(), true);
    }

    /**
     * H1949: is_admin accounts never get a long-lived remember cookie.
     * Filament shares the web guard, and a recaller would re-auth the panel
     * user after the short session expires.
     */
    public function allowsRememberLogin(): bool
    {
        return ! (bool) $this->is_admin;
    }

    /**
     * H6352-r5: обязателен ли второму фактору этот пользователь — по роли;
     * выключатель контура (config security.two_factor_enforced) проверяет
     * middleware, не модель.
     */
    public function requiresTwoFactor(): bool
    {
        return in_array($this->role, Roles::twoFactorRequired(), true);
    }

    /** H6352-r5: 2FA реально включён (секрет подтверждён кодом). */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    /**
     * Синхронизируем legacy-флаг is_admin с ролью.
     * Старый код (Payment.php, TrackUserActivity и т.п.) читает is_admin,
     * и пока его не выпиливаем — держим в актуальном состоянии.
     *
     * Гейт по isDirty('role'): иначе любой save() с явно заданным is_admin
     * (например, в legacy-сидере или фабрике) был бы молча перезатёрт,
     * потому что у свежесозданной записи role=null → is_admin вычисляется
     * как false. На новой модели isDirty('role') = true ровно когда role
     * передана в create()/fill() — тогда синхронизация уместна.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user) {
            if ($user->isDirty('role')) {
                $user->is_admin = in_array($user->role, Roles::adminLike(), true);
            }
        });
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    // ==========================================
    // ГРАНТ ПРОВЕРЯЮЩЕГО ДОМАШЕК (H1729)
    // ==========================================

    /**
     * Группы, домашки которых пользователь проверяет по гранту. Живёт отдельно
     * от преподавания: грант НЕ делает его преподавателем курса и не участвует
     * в Course::salaryTermsFor(), поэтому ЗП по нему не начисляется.
     */
    public function reviewedGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'group_reviewer')
            ->withPivot(['can_review', 'notify', 'assigned_by', 'assigned_at'])
            ->withTimestamps();
    }

    /** @var array<int>|null Мемо на инстанс — выборка дёргается на каждый рендер таблицы. */
    private ?array $reviewableGroupIdsMemo = null;

    /**
     * ID групп, домашки которых этот пользователь вправе видеть по гранту.
     * Пустой массив, когда фича выключена или грантов нет.
     *
     * @return array<int>
     */
    public function reviewableGroupIds(): array
    {
        if (! config('homework.reviewers.enabled')) {
            return [];
        }

        return $this->reviewableGroupIdsMemo ??= $this->reviewedGroups()
            ->pluck('groups.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Грант на группу есть и он позволяет выносить вердикт. */
    public function canReviewGroup(int $groupId): bool
    {
        if (! in_array($groupId, $this->reviewableGroupIds(), true)) {
            return false;
        }

        $grant = $this->reviewedGroups()->where('groups.id', $groupId)->first();

        return $grant !== null && (bool) $grant->pivot->can_review;
    }

    // ==========================================
    // СВЯЗИ ДЛЯ LMS (НЕ ТРОГАЕМ, ВСЁ БЕЗОПАСНО)
    // ==========================================

    /**
     * Факты посещения (webinar_attendances, user_id). Питает канву H4435
     * (кабинет студента + ViewUser attendance-canvas): позиция студента на
     * шкале = последняя запись урока до даты его последнего факта.
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(WebinarAttendance::class);
    }

    public function groups(): BelongsToMany
    {
        // ВСЕ членства, включая «вышедших» (left_at != null). Это путь ДОСТУПА:
        // dashboard/showCourse/forUserGroups гейтят курс по этой связи — поэтому
        // «мягкий выход» из группы НЕ должен влиять на доступ к оплаченному.
        return $this->belongsToMany(Group::class)
            ->withPivot(['left_at', 'left_reason', 'b2b_self_pay'])
            ->withTimestamps();
    }

    /**
     * «Активный состав» группы — только те членства, где студент не помечен
     * вышедшим (left_at IS NULL). Этим питаются ростеры/напоминания/чаты, НЕ доступ.
     */
    public function activeGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->withPivot(['left_at', 'left_reason', 'b2b_self_pay'])
            ->withTimestamps()
            ->wherePivotNull('left_at');
    }

    /** Архив: группы, из которых студент выведен (выпустился/ушёл/исключён/вручную). */
    public function archivedGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->withPivot(['left_at', 'left_reason', 'b2b_self_pay'])
            ->withTimestamps()
            ->wherePivotNotNull('left_at');
    }

    // Персональные скидки студента на курсы.
    public function individualDiscounts(): HasMany
    {
        return $this->hasMany(StudentDiscount::class);
    }

    /**
     * Реально пройденные уроки (is_completed=true). Используется и для
     * прогресс-баров в шаблонах, и для гейта повторного начисления праны.
     * Заметки сохраняются отдельной строкой пивота (см. lessonProgress),
     * поэтому без wherePivot('is_completed', true) сюда попадали бы черновики
     * заметок и ломали и счётчик course_complete, и идемпотентность.
     */
    public function completedLessons(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'lesson_user')
            ->wherePivot('is_completed', true)
            ->withPivot('notes', 'is_completed')
            ->withTimestamps();
    }

    /**
     * Прогресс по урокам без фильтра по is_completed: используется для
     * чтения/записи заметок и для апдейта pivot-строки при «отметить пройденным».
     */
    public function lessonProgress(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'lesson_user')
            ->withPivot('notes', 'is_completed')
            ->withTimestamps();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * H5083 (remediation confirmed H5046, claim-trusted-autopaid-session-bootstrap):
     * «существующий ученик» для auto-trust полуинтегрированных каналов
     * (PayPal/bank claim). Рулинг 22-08-2026 оставляем, но доверие привязываем
     * к ФАКТУ существования ученика, а не к presence-сессии: аккаунт старше
     * CLAIM_TRUST_MIN_AGE_DAYS дней ИЛИ уже есть проведённый (paid) платёж.
     *
     * Сама публичная форма минтит аккаунт+сессию любому гостю с новым email
     * (resolveUser), поэтому голый auth()->check() доверял сессии, которую
     * форма же и выдала минуту назад — второй POST того же гостя уходил сразу
     * в paid без денег (Nv06 bootstrap).
     */
    public function isEstablishedClaimStudent(): bool
    {
        if ($this->created_at !== null && $this->created_at->lt(now()->subDays(self::CLAIM_TRUST_MIN_AGE_DAYS))) {
            return true;
        }

        return $this->payments()->paid()->exists();
    }

    public function homeworkSubmissions(): HasMany
    {
        return $this->hasMany(HomeworkSubmission::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    public function feedTokens(): HasMany
    {
        return $this->hasMany(FeedToken::class);
    }

    /**
     * Активный токен персонального iCal/webcal-фида — лениво создаётся при
     * первом обращении (Google Calendar Phase 1,
     * docs/GOOGLE_CALENDAR_INTEGRATION_ROADMAP.md).
     */
    public function calendarFeedToken(): FeedToken
    {
        $token = $this->feedTokens()->whereNull('revoked_at')->latest()->first();

        return $token ?? $this->feedTokens()->create(['token' => FeedToken::generate()]);
    }

    // --- НОВАЯ СВЯЗЬ: Студент -> Курсы (со статусами) ---
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class)
            ->withPivot('status', 'note', 'left_after_block', 'joined_at_block')
            ->withTimestamps();
    }

    // ==========================================
    // ВОССТАНОВЛЕНИЕ ПАРОЛЯ
    // ==========================================
    // Переопределяем стандартное уведомление Laravel, чтобы письмо уходило
    // на русском в фирменном оформлении (через очередь 'mailing').
    public function sendPasswordResetNotification($token): void
    {
        Mail::to($this->email)
            ->send(new PasswordResetMail($this, $token));
    }

    // ==========================================
    // ОТПРАВКА УВЕДОМЛЕНИЙ В TELEGRAM (Умная)
    // ==========================================
    public function sendTelegramMessage($text, $imagePath = null)
    {
        if (! $this->telegram_id) {
            return false;
        }

        // Личные уведомления студенту шлёт бот кабинета (привязка к нему же).
        // Фолбэк на основной бот, если отдельный не задан.
        $token = config('services.telegram.student_bot_token')
            ?: config('services.telegram.bot_token');

        try {
            // Находим физический путь к картинке
            $absolutePath = $imagePath ? storage_path('app/public/'.$imagePath) : null;

            if ($absolutePath && file_exists($absolutePath)) {

                // Проверяем длину текста (лимит ТГ для картинок - 1024 символа)
                // Берем с запасом 1000, чтобы теги не сломались
                if (mb_strlen(strip_tags($text)) > 1000) {

                    // 1. Текст слишком длинный! Отправляем сначала просто КАРТИНКУ
                    Http::attach(
                        'photo', fopen($absolutePath, 'r'), basename($absolutePath)
                    )->post("https://api.telegram.org/bot{$token}/sendPhoto", [
                        'chat_id' => $this->telegram_id,
                    ]);

                    // 2. А следом отправляем ТЕКСТ
                    $response = Http::post("https://api.telegram.org/bot{$token}/sendMessage", [
                        'chat_id' => $this->telegram_id,
                        'text' => $text,
                        'parse_mode' => 'HTML',
                    ]);

                } else {
                    // Текст короткий! Отправляем КАРТИНКУ ВМЕСТЕ С ТЕКСТОМ
                    $response = Http::attach(
                        'photo', fopen($absolutePath, 'r'), basename($absolutePath)
                    )->post("https://api.telegram.org/bot{$token}/sendPhoto", [
                        'chat_id' => $this->telegram_id,
                        'caption' => $text,
                        'parse_mode' => 'HTML',
                    ]);
                }

            } else {
                // КАРТИНКИ НЕТ - Отправляем обычный текст
                $response = Http::post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $this->telegram_id,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                ]);
            }

            // ЛОВИМ ОШИБКИ ТЕЛЕГРАМА (теперь они не пройдут незамеченными!)
            if ($response->failed()) {
                Log::error('Ошибка API ТГ: '.$response->body());

                return false;
            }

            return true;

        } catch (\Exception $e) {
            Log::error('Критическая ошибка отправки в ТГ: '.$e->getMessage());

            return false;
        }
    }

    // ==========================================
    // ОТПРАВКА УВЕДОМЛЕНИЙ В VK (С КАРТИНКОЙ И ССЫЛКАМИ)
    // ==========================================
    public function sendVkMessage($text, $attachment = null)
    {
        if (empty($this->vk_id)) {
            Log::info("Пропуск ВК: У пользователя id={$this->id} не заполнен vk_id в базе.");

            return false;
        }

        // env() в рантайме = null при закешированном конфиге (deploy.sh делает
        // optimize) — VK отвечал error 15 «token required». Только config().
        $token = config('services.vk.bot_token');

        try {
            // Формируем базовые параметры (Я УБРАЛ strip_tags, текст уже подготовлен в Job!)
            $params = [
                'user_id' => $this->vk_id,
                'message' => $text,
                'random_id' => random_int(1, 2147483647),
                'access_token' => $token,
                'v' => '5.131',
            ];

            // Если передали код вложения (картинку), добавляем его в запрос
            if ($attachment) {
                $params['attachment'] = $attachment;
            }

            $response = Http::asForm()->post('https://api.vk.com/method/messages.send', $params);
            $result = $response->json();

            if (isset($result['error'])) {
                Log::error('ВК АПИ ОШИБКА: '.json_encode($result['error'], JSON_UNESCAPED_UNICODE));

                return false;
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Критическая ошибка отправки в ВК: '.$e->getMessage());

            return false;
        }
    }

    // ==========================================
    // ОТПРАВКА SMS (SMS.ru, РЕЗЕРВНЫЙ КАНАЛ)
    // ==========================================
    public function sendSmsMessage(string $text): bool
    {
        if (empty($this->phone)) {
            Log::info("Пропуск SMS: У пользователя id={$this->id} не заполнен phone в базе.");

            return false;
        }

        return app(SmsRuChannel::class)->send($this->phone, $text);
    }

    // ==========================================
    // СВЯЗЬ С ЧАТОМ (ДЛЯ HELPDESK)
    // ==========================================
    /** Привязанные внешние OAuth-аккаунты (Google/VK/Yandex). */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Ранг студента по накопленной пране (lifetime_prana) + прогресс к следующему.
     *
     * @return array{key: string, name: string, min: int, lifetime: int, next_name: ?string, next_min: ?int, progress: int}
     */
    public function pranaRank(): array
    {
        return PranaSettings::rankFor((int) ($this->lifetime_prana ?? 0));
    }

    // --- РЕФЕРАЛЬНАЯ ПРОГРАММА ---

    /** Кто пригласил этого студента. */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    /** Кого пригласил этот студент. */
    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by');
    }

    // --- АТРИБУЦИЯ (A1) ---

    /** Lead, из которого вырос этот аккаунт (мэтчинг по email при регистрации). */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** Реферальный код студента — генерируется лениво при первом обращении. */
    public function referralCode(): string
    {
        if (blank($this->referral_code)) {
            do {
                $code = strtoupper(Str::random(8));
            } while (static::where('referral_code', $code)->exists());

            $this->forceFill(['referral_code' => $code])->save();
        }

        return $this->referral_code;
    }

    /** Публичная ссылка-приглашение. */
    public function referralLink(): string
    {
        return url('/?ref='.$this->referralCode());
    }

    public function chatMessages()
    {
        return $this->hasMany(ChatMessage::class);
    }

    /** Импортированные TG-support чаты, сведённые на этого пользователя. */
    public function linkedSupportChats()
    {
        return $this->hasMany(TelegramSupportChat::class, 'linked_user_id');
    }

    /** Операционные треды поддержки этого пользователя. */
    public function supportConversations(): HasMany
    {
        return $this->hasMany(SupportConversation::class);
    }

    /** Текущий (последний) тред поддержки — для фильтра вкладок Helpdesk. */
    public function latestSupportConversation(): HasOne
    {
        return $this->hasOne(SupportConversation::class)->latestOfMany();
    }

    public function paymentPromises(): HasMany
    {
        return $this->hasMany(PaymentPromise::class);
    }

    public function lessonAccessGrants(): HasMany
    {
        return $this->hasMany(LessonAccessGrant::class)->orderByDesc('granted_at');
    }

    /** H4468 — окна доступа (course_access_windows), свежие сверху. */
    public function courseAccessWindows(): HasMany
    {
        return $this->hasMany(CourseAccessWindow::class)->orderByDesc('created_at');
    }

    /** Гостевые места на живые занятия чужих курсов (01-12-2026), свежие сверху. */
    public function scheduleAccessGrants(): HasMany
    {
        return $this->hasMany(ScheduleAccessGrant::class)->orderByDesc('granted_at');
    }

    /**
     * Все сессии пользователя.
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(UserSession::class)->orderByDesc('started_at');
    }

    /**
     * Текущая активная сессия (если есть).
     */
    public function activeSession(): HasOne
    {
        return $this->hasOne(UserSession::class)->where('is_active', true)->latestOfMany('started_at');
    }

    /**
     * Все просмотры уроков.
     */
    public function lessonViews(): HasMany
    {
        return $this->hasMany(LessonView::class);
    }

    /**
     * Сырые события активности.
     */
    public function activityEvents(): HasMany
    {
        return $this->hasMany(ActivityEvent::class);
    }

    /**
     * История начислений и списаний праны.
     */
    public function pranaTransactions(): HasMany
    {
        return $this->hasMany(PranaTransaction::class)->orderByDesc('created_at');
    }

    /**
     * Проверка: онлайн ли студент сейчас.
     * Онлайн = была активность не более 5 минут назад.
     */
    public function isOnline(): bool
    {
        if (! $this->last_activity_at) {
            return false;
        }

        // last_activity_at теперь кастуется в Carbon (см. $casts); parse оставлен
        // как дешёвая защита на случай сырой строки — Carbon::parse(Carbon) идемпотентен.
        return Carbon::parse($this->last_activity_at)->gt(now()->subMinutes(5));
    }
}
