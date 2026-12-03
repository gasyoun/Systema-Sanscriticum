<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityEvent extends Model
{
    use HasFactory;

    // Отключаем updated_at — сырые события неизменяемы (append-only)
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'session_id',
        'event_type',
        'event_data',
        'url',
        'ip_address',
        'created_at',
    ];

    protected $casts = [
        'event_data' => 'array', // JSON поле → массив в PHP
        'created_at' => 'datetime',
    ];

    /**
     * Константы типов событий.
     * Используем константы вместо "магических строк" — чтобы IDE автокомплит ловил
     * и при рефакторинге можно было легко найти все использования.
     */
    public const TYPE_LOGIN = 'login';

    public const TYPE_LOGOUT = 'logout';

    public const TYPE_LESSON_OPEN = 'lesson_open';

    public const TYPE_LESSON_COMPLETE = 'lesson_complete';

    public const TYPE_NOTE_SAVED = 'note_saved';

    public const TYPE_MATERIAL_DOWNLOAD = 'material_download';

    public const TYPE_COURSE_VIEW = 'course_view';

    // --- Sales funnel (H2378). Names match Metrika reachGoal where applicable.
    // Guests cannot be stored (user_id NOT NULL) — browser Metrika covers them.

    public const COURSE_PAGE_VIEW = 'course_page_view';

    public const BEGIN_CHECKOUT = 'begin_checkout';

    public const PAYMENT_SUCCESS = 'payment_success';

    public const FIRST_CABINET_ACTION = 'first_cabinet_action';

    public const TYPE_SESSION_TIMEOUT = 'session_timeout';

    /**
     * H5022 — автоматическое повторное приглашение через 48 ч после оплаты без
     * входа в кабинет (students:reinvite-48h). Одна запись на пользователя —
     * она же маркер идемпотентности и основа недельного отчёта конверсии.
     */
    public const REINVITE_48H_SENT = 'reinvite_48h_sent';

    /** Куратор вызвал бот-команду (/долги, /группа) — см. DebtorsBotCommand (H250). */
    public const TYPE_CURATOR_BOT_COMMAND = 'curator_bot_command';

    // --- События кабинета по спеке ремейка §4 (H962, Phase 0 baseline).
    // Имена — ровно как в docs/STUDENT_CABINET_HYBRID_PRODUCTION_SPEC_2026.md §4:
    // они без изменений переезжают в гибрид, поэтому НЕ переименовывать.
    // lesson.view.heartbeat и cabinet.live.zoom.click здесь НЕ дублируются —
    // они уже пишутся в свои таблицы (lesson_views, schedule_join_clicks);
    // baseline-отчёт (cabinet:baseline) агрегирует все источники под именами §4.

    public const CABINET_HOME_VIEW = 'cabinet.home.view';

    public const CABINET_CONTINUE_CLICK = 'cabinet.continue.click';

    public const CABINET_HOMEWORK_REWORK_CLICK = 'cabinet.homework.rework.click';

    public const LESSON_MARK_MASTERED = 'lesson.mark.mastered';

    public const COURSE_TAB_VIEW = 'course.tab.view';

    /** Phase 2 «Записи» shelves (H1572 / R29.3). */
    public const LIBRARY_SHELF_VIEW = 'library.shelf.view';

    /** Phase 2 progress rail jump (H1572 / R29.4). */
    public const LIBRARY_RAIL_JUMP = 'library.rail.jump';

    /** Phase 3 ladder station map (H1573 / R29.6). */
    public const PATH_STATION_VIEW = 'path.station.view';

    /** Phase 3 lit station impression (H1573 / R29.7). */
    public const PATH_STATION_LIT_IMPRESSION = 'path.station.lit.impression';

    public const OFFER_IMPRESSION = 'offer.impression';

    public const OFFER_CLICK = 'offer.click';

    /**
     * H7968 — атрибуция покупки к офферу кабинета: сервер пишет РОВНО одну
     * запись на подтверждённый платёж (дедупликация по payment_id,
     * OfferPurchaseAttribution). Клиент прислать не может — в
     * CLIENT_CABINET_EVENTS сознательно не входит.
     */
    public const OFFER_PURCHASE = 'offer.purchase';

    public const ACCESS_RENEWAL_START = 'access.renewal.start';

    public const ACCESS_RENEWAL_COMPLETE = 'access.renewal.complete';

    /** H2107 — a student opened a token's disclosure panel in a «Старт чтения» reading pack. */
    public const TYPE_READING_TOKEN_LOOKUP = 'reading.token.lookup';

    /**
     * H8792 — an entitled learner OPENED a reading pack that runs the one-week
     * recall pilot. The reader's own lookup telemetry only exists on the old
     * «Старт чтения» path; the baseline report needs a reader denominator on the
     * course path too, and "read the passage" is the page open, not a word tap.
     */
    public const TYPE_RECALL_READER = 'recall.reader';

    /** H2482 — VisualDCS native trainer progress (projection is external_learning_progress). */
    public const VISUALDCS_PROGRESS_STARTED = 'visualdcs.progress.started';

    public const VISUALDCS_PROGRESS_COMPLETED = 'visualdcs.progress.completed';

    /**
     * События §4, которые разрешено присылать с клиента (first-party JS,
     * POST student.telemetry). Серверные (home.view, mark.mastered,
     * renewal.complete) сюда сознательно НЕ входят — их клиент прислать не может.
     */
    public const CLIENT_CABINET_EVENTS = [
        self::CABINET_CONTINUE_CLICK,
        self::CABINET_HOMEWORK_REWORK_CLICK,
        self::COURSE_TAB_VIEW,
        self::LIBRARY_SHELF_VIEW,
        self::LIBRARY_RAIL_JUMP,
        self::PATH_STATION_VIEW,
        self::OFFER_IMPRESSION,
        self::OFFER_CLICK,
        self::ACCESS_RENEWAL_START,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(UserSession::class, 'session_id');
    }
}
