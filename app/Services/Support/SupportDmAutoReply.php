<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\FollowUpTask;
use App\Models\Group;
use App\Models\MessageTemplate;
use App\Models\SupportAiReplyEvent;
use App\Models\SupportAnswerSuggestion;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportContact;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\Access\TelegramAdminNotifier;
use App\Services\Support\Faq\FaqScoreFloor;
use App\Services\Support\Faq\HybridRetriever;
use App\Services\Support\Faq\SharedKnowledgeBase;
use App\Services\Support\Sufler\Ceilings;
use App\Services\Support\Sufler\SendPolicyGate;
use App\Support\EnrollPilot;
use App\Support\SupportSmallTalk;
use App\Support\TelegramSendGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * B: простые вопросы в личке саппорт-аккаунта отвечает бот, сложные — подсказка
 * кураторам в Telegram. Откат на A: SUPPORT_DM_AUTO_REPLY=false (флаг default OFF).
 *
 * Простое = категории A/B/C с живыми фактами LMS (Zoom / запись / расписание).
 *
 * H3380 (рулинг MG 23-08-2026, проба 2 недели на аккаунте rusamskrtam):
 *  - шаблонные ответы D/E/F: если у категории есть привязанный MessageTemplate
 *    (S9/H1838) и аккаунт включил auto_reply_enabled, бот отправляет шаблон сам
 *    (SUPPORT_AUTO_REPLY_TEMPLATES). Прежний запрет «Деньги (D) не автоотвечаем»
 *    снят ЯВНО владельцем для этого испытания; тексты — выверенные канреплаи
 *    ревизии H2339, не свободная генерация.
 *  - ack (SUPPORT_AUTO_ACK): когда автоответить нечем, короткое «приняли,
 *    ответим в течение рабочего дня», не чаще одного раза в cooldown-окно чата.
 *  - всё остальное — прежняя подсказка кураторам (hint), студенту молчание.
 *
 * Доставка исходящего — pending + ближайший telegram-support:sync
 * ({@see PendingSupportReplyDrainer}, дрен по аккаунту захода). Отсюда
 * MadelineProto не открываем.
 */
final class SupportDmAutoReply
{
    public const VIA = 'support_dm_auto_reply';

    public const EVENT_SENT = 'dm_auto_sent';

    public const EVENT_HINTED = 'dm_hinted';

    public const EVENT_STALE_SKIP = 'dm_stale_skip';

    /** H3765 A3: «бот отправил бы это сам» — только запись, ни одного исходящего. */
    public const EVENT_SHADOW_WOULD_SEND = 'dm_shadow_would_send';

    /**
     * H3999: то же самое, но для ФАКТОВ LMS, а не для попадания в FAQ.
     *
     * Отдельный тип события, а не флажок в meta: ключ firstOrCreate — это пара
     * (сообщение, тип события), и общий тип означал бы «одно теневое событие на
     * сообщение». Тогда неделя тени по статусу ДЗ молча съедала бы неделю тени
     * по FAQ, и обе выборки перестали бы быть выборками.
     */
    public const EVENT_FACT_SHADOW_WOULD_SEND = 'dm_shadow_would_send_facts';

    /** H3999: расхождение заявленной суммы с расчётной — задача финансисту. */
    public const EVENT_BALANCE_DISPUTE = 'dm_balance_dispute';

    /**
     * H4404: LLM-ветка отказалась отвечать (R3-тема, спам или неуверенный
     * retrieval). Студенту не уходит ничего; audit-событие держит причину.
     */
    public const EVENT_LLM_REFUSED = 'dm_llm_refused';

    /**
     * H4404, тень: LLM-ответ СФОРМУЛИРОВАН и был бы отправлен при включённом
     * живом флаге — но флаг ещё OFF. Ни одного исходящего (инвариант §5).
     */
    public const EVENT_LLM_SHADOW_WOULD_SEND = 'dm_llm_shadow_would_send';

    /** H4404: kind dm_auto_sent для реально отправленных LLM-ответов. */
    public const KIND_LLM_DRAFT = 'llm_draft';

    /** H4404: версии промпта LLM-ветки — единая точка для аудита и отчётов. */
    public const LLM_PROMPT_VERSION = SupportDmLlmReplyComposer::PROMPT_VERSION;

    /** H3765 A5: куратор нажал «Отправить как есть» под подсказкой. */
    public const EVENT_HINT_SEND_TAPPED = 'dm_hint_send_tapped';

    /** Префикс callback_data кнопки одного нажатия (см. TelegramWebhookController). */
    public const SEND_CALLBACK_PREFIX = 'sdm:';

    /**
     * Денежное намерение в тексте студента. Один список на две ветки —
     * LLM-отказ (H4404) и забор факт-автоответа (инцидент 19-09-2026): правка
     * списка не должна расходиться по копиям.
     */
    private const MONEY_INTENT_PATTERN = '/оплат|плат[еёжи]|денег|деньг|стоимост|сколько\s+стои|цен[аеуы]|\bтариф|рассрочк|доплат|предоплат|скидк|промокод|по\s+частям|сч[её]т|квитанц|возврат/iu';

    /**
     * Отчёт об оплате — прошедшее время/совершённое действие («я оплатила»,
     * «перевела вам деньги», «прислала чек»), не вопрос «как оплатить».
     * Отдельно от MONEY_INTENT_PATTERN: тот шире и матчит оба, а шаблон D2
     * «куда оплатить» нужен вопросам и вреден отчётам — инцидент 01-10-2026:
     * на «Перевела вам деньги для продолжение работы над Рамаяной» бот
     * автоотправил D2 со ссылкой на курс грамматики, угаданный резолвером.
     */
    private const MONEY_REPORT_PATTERN = '/оплатил|заплатил|перечислил|перев[её]л|закинул|скинул|произведен|сделал[аи]?\s+(?:перевод|оплату)|(?:прислал|отправил|прикрепил)[аи]?\s+(?:чек|оплату|деньги)/iu';

    /**
     * H5452: намерение пробного занятия — 🔥 на подсказке куратору рядом с
     * деньгами. Стемы узкие, чтобы «запись/записи» (категория B, инцидент
     * 19-09-2026) не загорались: «записатьс» и «записываюсь» совпадают, а
     * «запись» — нет.
     */
    private const TRIAL_INTENT_PATTERN = '/пробн|попробоват|записатьс|записываюсь|запиш(?:усь|итесь|ись)/iu';

    /**
     * H7642 (инцидент 01-11-2026, conv 240): «Потом же можно будет если что в
     * записи приобрести?» — покупочное/записное намерение, а бот ответил
     * canned-ссылкой на последнюю запись курса. Забор для recording-факта
     * (там же, где денежный 19-09-2026): купить запись или записаться на курс
     * решает куратор. Стемы узкие: «отправьте ссылку на запись» и «посмотреть
     * в записи» легитимны и сюда не попадают (записать vs запись).
     */
    private const PURCHASE_INTENT_PATTERN = '/куп\p{L}*|приобр\p{L}*|записать\p{L}*|записыва(?:юсь|етесь)|запиш(?:усь|итесь|ись)|запис[ьи]\s+на\s+курс/iu';

    /**
     * Просьба записать в группу / готовность оплатить / «дайте ссылку на
     * оплату» (20-10-2026). Узко: «запись урока» сюда не попадает.
     */
    /** Окно «человек уже в разговоре» для ветки записи, минут. */
    private const ENROLL_HUMAN_WINDOW_MINUTES = 30;

    private const ENROLL_INTENT_PATTERN = '/запиш(?:ите|ете|ешь)|записать|записатьс|записываюсь|готов[аы]?\s+(?:оплатить|платить|оплачивать)|ссылк\p{L}*\s+(?:на|для)\s+оплат|как\s+(?:можно\s+)?оплатить|куда\s+(?:оплатить|платить)|хочу\s+(?:оплатить|записат|в\s+групп)/iu';

    /**
     * Вопрос «как/где оплатить», «не могу оплатить через кабинет», «ссылка на
     * оплату следующего блока» (22-10-2026) — бот уточняет, что и какой блок.
     */
    private const PAY_HELP_PATTERN = '/(?:как|где|куда|через\s+что|каким\s+образом)\s+(?:\p{L}+\s+){0,2}(?:оплатить|оплачивать|заплатить|платить|внести\s+оплату)|(?:хочу|хотела?|хотим|нужно|надо)\s+(?:бы\s+)?(?:\p{L}+\s+)?(?:оплатить|заплатить|внести\s+оплату)|(?:оплатить|заплатить)[\s,]+(?:\p{L}+[\s,]+){0,2}(?:как|где|куда)(?!\p{L})|ссылк\p{L}*\s+(?:\p{L}+\s+)?(?:на|для)\s+оплат|оплатить\s+(?:\p{L}+\s+)?блок|не\s+(?:могу|можу|получается|выходит|удаётся|удается|проходит)\s+(?:\p{L}+\s+){0,2}(?:оплат|заплат)|оплат\p{L}*\s+не\s+(?:проход|получа|работа)|ошибк\p{L}*\s+(?:\p{L}+\s+)?(?:при|во\s+время)\s+оплат/iu';

    /** Оплата не проходит — к ссылке прикладываем подсказку куратору. */
    private const PAY_PROBLEM_PATTERN = '/не\s+(?:могу|можу|получается|выходит|удаётся|удается|проходит)|ошибк|не\s+(?:проход|работа)|не\s+открыва|не\s+пускает/iu';

    /** Деньги, которые решает человек: возврат, рассрочка, скидки, счета. */
    private const PAY_HUMAN_PATTERN = '/возврат|верн\p{L}*\s+(?:деньг|оплат)|рассрочк|по\s+частям|скидк|промокод|сч[её]т\p{L}*\s+(?:на|для)\s+(?:юр|организ|компан)|квитанц|из[\s-]+за\s+рубеж|зарубежн|иностранн\p{L}*\s+карт/iu';

    /** Сколько ждём ответа на уточняющий вопрос об оплате, часов. */
    /** Сколько раз бот уточняет, прежде чем передать куратору (23-10-2026). */
    private const PAY_CLARIFY_MAX_ROUNDS = 3;

    /** Предел вопросов в одном разговоре, даже если он продвигается (переспросы, блок). */
    private const PAY_CLARIFY_MAX_STEPS = 6;

    private const PAY_CLARIFY_WINDOW_HOURS = 2;

    /** Тень разбора разговора моделью: что решила LLM и что сделали регулярки. */
    public const EVENT_PAY_LLM_SHADOW = 'dm_pay_llm_shadow';

    /** H5452: подсказка не ушла куратору — сообщение отфильтровано как шум (reason в meta). */
    public const EVENT_HINT_SUPPRESSED = 'dm_hint_suppressed';

    /**
     * H5776, политика v1: отправка заблокирована гейтом send-policy
     * (money_amount_matches_system / no_personal_data_in_corpus /
     * citation_present_for_every_fact). Студенту молчание, куратору подсказка,
     * в meta — трейс: список гейтов с деталями + excerpt черновика.
     */
    public const EVENT_POLICY_BLOCKED = 'dm_policy_blocked';

    /**
     * H5776, политика v1: авто-стоп по потолку machinery (max_steps_per_ticket
     * / tokens_per_ticket). Трейс в meta: причина, счётчики, окно.
     */
    public const EVENT_CEILING_STOP = 'dm_ceiling_stop';

    /** @var list<string> */
    private const SIMPLE_CATEGORIES = [
        SupportAnswerSuggestion::CATEGORY_ZOOM,
        SupportAnswerSuggestion::CATEGORY_RECORDING,
        SupportAnswerSuggestion::CATEGORY_SCHEDULE,
    ];

    /**
     * Категории с привязанными канреплаями (D/E/F). Автоответ шлёт только
     * текст выверенного шаблона, а не LLM — потому и разрешён на деньгах.
     *
     * @var list<string>
     */
    private const TEMPLATE_CATEGORIES = SupportAnswerSuggestion::LLM_CATEGORIES;

    public function __construct(
        private readonly SupportAnswerSuggester $suggester,
        private readonly SupportAnswerFactResolver $facts,
        private readonly SupportReplyService $replies,
        private readonly TelegramAdminNotifier $admins,
        private readonly HybridRetriever $faq,
        private readonly SupportDmLinkInvite $linkInvite,
        private readonly SupportConversationManager $conversations,
        private readonly SupportFollowUpService $followUps,
        private readonly SupportDmLlmReplyComposer $llm,
        // H5065: общая база знаний — отвечающая полоса формулирует по ПОЛНЫМ
        // разделам, а не по 280-символьным сниппетам. `faq` (HybridRetriever)
        // остаётся: на нём подсказка куратору и цитата в ответе студенту.
        private readonly SharedKnowledgeBase $knowledge,
        // H5776: политика v1 — enforced. Гейты перед каждой автоотправкой
        // (sendAuto — единственная горловина исходящих бота) + потолки
        // machinery с авто-стопом и трейсом. См. policy/sufler.policy.yml v1.
        private readonly SendPolicyGate $policyGate,
        private readonly Ceilings $ceilings,
        private readonly EnrollmentGroupResolver $enrollGroups,
        private readonly PayChoiceOptions $payChoices,
        private readonly PayDialogInterpreter $payDialog,
        // H6767: сэмплер вариантов ответа (флаг support_reply_variant_sampling,
        // default OFF). RNG инъекцируется — сеемый в тестах. Опциональный
        // параметр — строго ПОСЛЕ обязательных (PHP: default после required).
        private readonly ReplyVariantSampler $variants = new ReplyVariantSampler,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('features.support_dm_auto_reply', false);
    }

    /**
     * @return array{status: string, category: ?string}
     */
    public function handle(TelegramSupportMessage $incoming, ?int $linkedUserId, string $chatType): array
    {
        if (! $this->isEnabled()) {
            return ['status' => 'off', 'category' => null];
        }

        if ($incoming->direction !== 'incoming' || $chatType !== 'private') {
            return ['status' => 'skip', 'category' => null];
        }

        $text = trim((string) $incoming->text);
        if ($text === '') {
            return ['status' => 'skip', 'category' => null];
        }

        if ($this->alreadyHandled($incoming)) {
            return ['status' => 'duplicate', 'category' => null];
        }

        // H3380 v2.2 (урок первого бэклог-реплея): первичный history-забор
        // приносит МЕСЯЦЫ старых входящих; автоответ/подсказка на них —
        // спам студентам и админам. Реагируем только на свежие сообщения.
        //
        // H3765 A2: один потолок стал двумя. Сообщение старше ПОДСКАЗОЧНОГО
        // потолка (24 ч) отбрасывается целиком, как и раньше. Сообщение между
        // двумя потолками (6–24 ч) студенту уже не отвечаем — просроченный
        // автоответ хуже молчания, — но куратору показываем: он решит сам.
        $ageDecision = $this->freshness($incoming);

        if ($ageDecision === 'stale') {
            // H3392: пропуск остаётся тихим для студента и куратора, но
            // помечается ОДНИМ маркером на сообщение (firstOrCreate — повторные
            // проходы синка дублей не плодят), иначе недельный отчёт пробы
            // support:auto-reply-weekly не видит объём бэклога.
            SupportAiReplyEvent::firstOrCreate(
                [
                    'telegram_support_message_id' => $incoming->id,
                    'event_type' => self::EVENT_STALE_SKIP,
                ],
                ['meta' => ['via' => self::VIA]],
            );

            return ['status' => 'stale_skip', 'category' => null];
        }

        $mayReachStudent = $ageDecision === 'fresh';

        // 0YW: owner-only тестовый режим — пока features.bot_owner_only ВКЛ,
        // автоответы лички только владельцу (ADMIN_TELEGRAM_ID); остальные идут
        // в подсказку куратору без автоответа (поведение hint_only).
        if ($mayReachStudent && $this->ownerOnlyBlocks($incoming)) {
            $mayReachStudent = false;
        }

        $category = $this->suggester->categorize($text);
        $user = $linkedUserId ? User::query()->find($linkedUserId) : null;

        // H3380 v2 (урок первого смоука): «Намо намах!» — это приветствие,
        // а не заявка; болванка «получили, ответим» на него — глупость.
        $smallTalk = $this->pureSmallTalkKind($text);

        if ($smallTalk === 'thanks') {
            // Благодарность не требует работы: молчим, куратору не дёргаем.
            return ['status' => 'skip', 'category' => null];
        }

        if ($smallTalk === 'greeting') {
            // Один тёплый ответ на приветствие за cooldown-окно чата; повторные
            // «намасте» и ответы студента на наш бот-ответ молчанием. Устаревшее
            // приветствие (H3765) не отвечаем и куратору не показываем: «Намасте»
            // суточной давности не требует ни ответа, ни разбора.
            if ($mayReachStudent
                && $user !== null
                && $this->accountAllowsAutoReply($incoming)
                && ! $this->recentOutgoingInChat($incoming)
            ) {
                return $this->sendAuto(
                    $incoming,
                    $user,
                    null,
                    (string) config(
                        'services.telegram_support.auto_greeting_text',
                        "Намасте!\n\nРады вас видеть. Напишите, по какому курсу или расписанию вопрос — с радостью поможем.",
                    ),
                    'greeting',
                );
            }

            return ['status' => 'skip', 'category' => null];
        }

        // 20-10-2026: «запишите меня / готова оплатить» + группа однозначно
        // понятна из переписки → чекаут блока этой группы. Стоит до факт-ветки:
        // та гасит любое денежное намерение, а здесь деньги считает система.
        // 21-10-2026: и для непривязанного контакта — ссылка понесёт его
        // (подписанно), после оплаты контакт привяжется к плательщику.
        if ($mayReachStudent) {
            // 22-10-2026: «как оплатить?» → вопрос «что и какой блок» → ссылка.
            // Раньше записи: «как оплатить» есть и в её намерении, но там блок
            // берётся текущий, а здесь студент называет его сам.
            $payChoice = $this->payClarify($incoming, $user, $category, $text);

            if ($payChoice !== null) {
                return $payChoice;
            }

            $enroll = $this->enrollPayLink($incoming, $user, $category, $text);

            if ($enroll !== null) {
                return $enroll;
            }
        }

        // H3999 (волна 1 leverage-плана): резолверов стало восемь, и решение
        // «отправить» больше не выводится из одной категории. Категория говорит,
        // ЧТО спросили; отправлять или нет — решают ДВЕ вещи: политика самого
        // ответа (send_policy) и список ЖИВЫХ типов фактов.
        //
        // По умолчанию живыми остаются РОВНО те три типа, что уходили студенту
        // до H3999 (zoom/schedule/recording) — поведение канала байт-в-байт
        // прежнее. Пять новых резолверов копят теневые события, пока человек не
        // откроет их после недели тени (рулинг V1). Деньги, доступ и сертификат
        // не откроются никогда: они вычёркиваются в КОДЕ (рулинг A1).
        $resolvedFacts = null;
        $escalation = null;

        if ($mayReachStudent && $user !== null && $category !== null) {
            $resolvedFacts = $this->facts->resolve($category, $user, $text);

            if ($resolvedFacts !== null && trim((string) $resolvedFacts['draft']) !== '') {
                // Инцидент 19-09-2026: студентка просила «ссылку для оплаты», а
                // вежливая оговорка «иногда буду… смотреть в записи» отдала
                // сообщение категории B — и бот ответил ссылкой на запись
                // урока. Классификатор чинится отдельно (узкая платёжная рука
                // поднята наверх), но забор стоит ЗДЕСЬ, в коде, а не в
                // классификаторе: денежное намерение в тексте означает, что
                // автоответить фактом LMS нельзя при ЛЮБОЙ категории — деньги
                // решает человек (R3), ровно как в llmRefusalReason() ниже.
                // H7642: у recording-факта тот же забор держит покупочное/
                // записное намерение — вопрос о покупке записи или записи на
                // курс уходит куратору, а не canned-ссылкой (01-11-2026).
                if ($this->factMayAutoSend($resolvedFacts)
                    && ! $this->moneyIntent($text)
                    && ! $this->recordingBlockedByIntent($resolvedFacts, $text)
                ) {
                    return $this->sendAuto(
                        $incoming,
                        $user,
                        $category,
                        (string) $resolvedFacts['draft'],
                        'facts',
                        ['fact_type' => (string) ($resolvedFacts['facts']['type'] ?? '')],
                    );
                }

                $this->recordFactShadowWouldSend($incoming, $user, $category, $resolvedFacts);

                // Рулинг A1: расчётная сумма разошлась с заявленной студентом —
                // студенту не уходит ничего, куратор получает подсказку без
                // кнопки, финансовому ведущему заводится задача.
                if (($resolvedFacts['send_policy'] ?? null) === SupportAnswerFactResolver::POLICY_ESCALATE) {
                    $escalation = $this->escalateBalanceDispute($incoming, $user, $resolvedFacts);
                    $resolvedFacts = null;
                }
            }
        }

        // H3768 (рулинг MG 31-08-2026 «только F»): живой автоответ из FAQ.
        //
        // Стоит ПЕРЕД шаблонами, и это измеренное решение, а не вкусовое.
        // Шаблон привязан к КАТЕГОРИИ целиком, а F — это и ДЗ, и материалы, и
        // сертификаты; на проде у F ровно один шаблон, про сдачу ДЗ. Значит
        // вопрос про сертификат сегодня получает автоответом инструкцию по
        // домашним заданиям. Порог разводит эти случаи сам (замер 31-08-2026
        // на живом faq.md): «куда загружать ДЗ» даёт 7.7–12.4 — НИЖЕ порога,
        // и выверенный шаблон по-прежнему отвечает; «будет ли сертификат» даёт
        // 19.3 и попадает в раздел «Сертификат» — выше порога, и отвечает FAQ.
        // То есть шаблон не проигрывает там, где он прав, и перестаёт отвечать
        // там, где он не про то.
        //
        // Категории берутся из конфига, но D (деньги) и E (доступы)
        // вычёркиваются в КОДЕ: рулинг R3 запрещает их безусловно, и правка
        // конфига не должна уметь это снять.
        //
        // Cooldown-инвариант тот же, что у ack/LLM/шаблонной ветки (класс
        // инцидента 01-10-2026): свежее исходящее в чате — человек уже
        // ответил, бот не добавляет своего.
        if ($mayReachStudent
            && $user !== null
            && $category !== null
            && in_array($category, $this->liveFaqCategories(), true)
            && $this->accountAllowsAutoReply($incoming)
            && ! $this->recentOutgoingInChat($incoming)
        ) {
            $hits = $this->faq->retrieve($text, 3);
            // H5065: порог читается в домене BM25 (HybridRetriever::bm25Score).
            // Прямое чтение ['score'] сравнивало RRF-скор 0.0246 с порогом
            // категории 15.7 и глушило живую FAQ-ветку целиком при включённой
            // плотной ноге.
            $score = HybridRetriever::bm25Score($hits[0] ?? []);

            if ($hits !== [] && $score >= $this->scoreFloor($category)) {
                $draft = $this->faqDraft($hits);

                if ($draft !== null) {
                    return $this->sendAuto($incoming, $user, $category, $draft, 'faq_rag', [
                        'chunk_id' => (string) ($hits[0]['chunk_id'] ?? ''),
                        'score' => round($score, 4),
                        'floor' => $this->scoreFloor($category),
                    ]);
                }
            }
        }

        // H4404 (рулинг MG 08-09-2026 «LLM-черновики»): LLM-ветка.
        //
        // Стоит ПОСЛЕ живой FAQ-ветки (приоритет измеренного): если BM25
        // уверенно достал раздел и порог F взят, студенту уходит выверенная
        // цитата, а не формулировка модели. До шаблонов — потому что шаблон
        // требует category != null, а классификатор в живом трафике не
        // стреляет (8/8 category=null в пробе H3380); эта ветка от категории
        // НЕ зависит вовсе.
        //
        // R3-гейты решают ДО вызова LLM: деньги/доступ/спам — refuse-and-
        // escalate, один LLM-ответ на серию (cooldown), свежий привязанный
        // студент. Живое включение — флаг features.support_dm_llm_drafts,
        // пока OFF: формулировка пишется в тень и студенту не уходит.
        if ($mayReachStudent && $user !== null && $this->llm->isEnabled()) {
            $llmResult = $this->llmReply($incoming, $user, $text);

            if ($llmResult !== null) {
                return $llmResult;
            }
        }

        // H3380: шаблонный автоответ D/E/F по привязке S9 — только на аккаунтах
        // с auto_reply_enabled, поведение основного support-аккаунта не меняется.
        //
        // Инцидент 01-10-2026 (чат Рады): куратор ответил студенту сам, а бот
        // через минуту ДОБАВИЛ шаблон D2 — шаблонная ветка оставалась
        // единственной без cooldown-инварианта ack/LLM (recentOutgoingInChat).
        // И сам шаблон «куда оплатить» ушёл на ОТЧЁТ об оплате, а не на вопрос.
        if ($mayReachStudent
            && $user !== null
            && $category !== null
            && in_array($category, self::TEMPLATE_CATEGORIES, true)
            && (bool) config('features.support_auto_reply_templates', false)
            && $this->accountAllowsAutoReply($incoming)
            && ! $this->recentOutgoingInChat($incoming)
            && ! $this->moneyReport($text)
        ) {
            // H6767: флаг support_reply_variant_sampling меняет «последний
            // updated_at выигрывает» на равномерный выбор из ВСЕХ строк пула
            // категории (осознанное изменение — см. policy/sufler.policy.yml,
            // блок sampling). Флаг OFF — прежний детерминированный выбор.
            $templateQuery = MessageTemplate::query()->boundToSuggesterCategory($category);

            $variantMeta = [];

            if ($this->variantSamplingEnabled()) {
                $pool = $templateQuery->get()->all();
                $template = $this->variants->pickTemplate($pool);
                $variantMeta = $template === null ? [] : $this->variantMeta('template', (int) $template->id, count($pool));
            } else {
                $template = $templateQuery->orderByDesc('updated_at')->first();
            }

            if ($template !== null) {
                $draft = $template->renderForSupport($user, $text);

                if (trim($draft) !== '') {
                    return $this->sendAuto($incoming, $user, $category, $draft, 'template', [
                        'template_id' => $template->id,
                        'template_title' => $template->title,
                        ...$variantMeta,
                    ]);
                }
            }
        }

        // H3380: ack «приняли, ответим», когда автоответить нечем. Раз в
        // cooldown-окно на чат: серия сообщений студента не плодит серию болванок.
        // Без linked-пользователя очередь не построить — только hint.
        if ($mayReachStudent && $user !== null && $this->ackEnabledFor($incoming)) {
            // H6767: при support_reply_variant_sampling ack берётся из пула
            // services.telegram_support.auto_ack_variants (равномерно, RNG);
            // пустой пул — прежний единственный auto_ack_text (вариант 0 из
            // пула размера 1). Флаг OFF — байт-в-байт прежняя строка.
            $fallbackAck = (string) config(
                'services.telegram_support.auto_ack_text',
                "Намасте!\n\nПолучили ваше сообщение и уже разбираемся. Ответим в течение рабочего дня.",
            );

            $ack = $this->variantSamplingEnabled()
                ? $this->variants->pickText($this->ackPool(), $fallbackAck)
                : ['text' => $fallbackAck, 'variant_id' => null, 'pool_size' => null];

            return $this->sendAuto(
                $incoming,
                $user,
                $category,
                $ack['text'],
                'ack',
                $ack['variant_id'] === null ? [] : $this->variantMeta('ack', $ack['variant_id'], $ack['pool_size']),
            );
        }

        // H3542: всё выше требовало linked-пользователя. Если сообщение свежее,
        // распознанной категории и автоответ блокирован ТОЛЬКО отсутствием связи —
        // один раз за cooldown-окно отправляем приглашение связать Telegram с
        // кабинетом (флаг support_dm_link_invite, пер-аккаунтный гейт внутри).
        if ($mayReachStudent && $user === null && $category !== null && $this->linkInvite->offerForIncoming($incoming)) {
            return ['status' => 'invite_sent', 'category' => $category];
        }

        return $this->hintComplex($incoming, $user, $category, $text, ! $mayReachStudent, $resolvedFacts, $escalation);
    }

    /**
     * H3765 A2: два потолка свежести вместо одного.
     *
     * 'fresh'     — моложе auto_reply_max_age_hours: разрешено всё, включая
     *               исходящее студенту.
     * 'hint_only' — между потолками: студенту молчим, куратору показываем.
     * 'stale'     — старше hint_max_age_hours (или подсказочный потолок ниже
     *               автоответного — тогда это прежнее одноступенчатое поведение):
     *               тихий пропуск с маркером.
     *
     * Сообщение без sent_at (возраст неизвестен) считаем свежим — как и до
     * H3765: домысливать возраст и молча гасить живой вопрос хуже.
     */
    private function freshness(TelegramSupportMessage $incoming): string
    {
        if ($incoming->sent_at === null) {
            return 'fresh';
        }

        $sendHours = (int) config('services.telegram_support.auto_reply_max_age_hours', 6);
        $hintHours = max($sendHours, (int) config('services.telegram_support.hint_max_age_hours', 24));

        if ($incoming->sent_at->lt(now()->subHours($hintHours))) {
            return 'stale';
        }

        return $incoming->sent_at->lt(now()->subHours($sendHours)) ? 'hint_only' : 'fresh';
    }

    /**
     * Ack включён и уместен: флаг, аккаунт, привязанный студент и ни одного
     * исходящего в чате внутри cooldown-окна (свежий человеческий ответ
     * снимает необходимость ack'а).
     */
    private function ackEnabledFor(TelegramSupportMessage $incoming): bool
    {
        if (! (bool) config('features.support_auto_ack', false)) {
            return false;
        }

        if (! $this->accountAllowsAutoReply($incoming)) {
            return false;
        }

        return ! $this->recentOutgoingInChat($incoming);
    }

    /**
     * H6767: включён ли сэмплинг вариантов ответа (один флаг на обе ветки —
     * ack и template). Default OFF (дисциплина флагов дома).
     */
    private function variantSamplingEnabled(): bool
    {
        return (bool) config('features.support_reply_variant_sampling', false);
    }

    /**
     * H6767: пул одобренных парафраз ack'а. Нормализуем к list<string> без
     * пустых строк: пустой/нестрочный мусор в конфиге = fallback на
     * единственный auto_ack_text, а не исключение в проде.
     *
     * @return list<string>
     */
    private function ackPool(): array
    {
        $pool = config('services.telegram_support.auto_ack_variants', []);

        if (! is_array($pool)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($text): string => (string) $text, $pool),
            static fn (string $text): bool => trim($text) !== '',
        ));
    }

    /**
     * H6767: провенанс варианта в meta dm_auto_sent — только id и размер
     * пула, НИКОГДА тексты (privacy-забор handoff H6767).
     *
     * @return array{variant_kind: string, variant_id: int|string, variant_pool_size: int}
     */
    private function variantMeta(string $kind, int|string $variantId, int $poolSize): array
    {
        return [
            'variant_kind' => $kind,
            'variant_id' => $variantId,
            'variant_pool_size' => $poolSize,
        ];
    }

    /**
     * Разрешает ли этот конкретный аккаунт автоответы (колонка H3380).
     */
    private function accountAllowsAutoReply(TelegramSupportMessage $incoming): bool
    {
        /** @var TelegramSupportAccount|null $account */
        $account = TelegramSupportAccount::query()->find($incoming->telegram_support_account_id);

        return $account !== null && (bool) $account->auto_reply_enabled;
    }

    /**
     * Owner-only тестовый режим (features.bot_owner_only): автоответы лички
     * разрешены только владельцу (ADMIN_TELEGRAM_ID). В private-чате
     * telegram_chat_id = telegram user id собеседника. Владелец не задан —
     * не блокируем (fail-open, нельзя запереть всех без ключа).
     */
    private function ownerOnlyBlocks(TelegramSupportMessage $incoming): bool
    {
        if (! (bool) config('features.bot_owner_only', false)) {
            return false;
        }

        $ownerIds = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('services.telegram.admin_id')),
        )));

        if ($ownerIds === []) {
            return false;
        }

        return ! in_array((string) $incoming->telegram_chat_id, $ownerIds, true);
    }

    /**
     * Кому слать подсказки на этом аккаунте (H3393): hint_recipients строки,
     * пусто — прежнее поведение (админы).
     *
     * @return list<string>
     */
    private function accountHintRecipients(TelegramSupportMessage $incoming): array
    {
        /** @var TelegramSupportAccount|null $account */
        $account = TelegramSupportAccount::query()->find($incoming->telegram_support_account_id);

        $recipients = $account?->hint_recipients;

        return is_array($recipients) ? array_values(array_map('strval', $recipients)) : [];
    }

    /**
     * Чистый small talk без вопроса: 'greeting' | 'thanks' | null.
     *
     * «Чистый» = после вырезания приветственных/благодарных оборотов и
     * вежливых обстоятельств («большое», «вам») не остаётся содержательного
     * слова. «Намасте, сколько стоит курс?» — НЕ small talk, идёт обычным
     * конвейером.
     */
    private function pureSmallTalkKind(string $text): ?string
    {
        return SupportSmallTalk::kind($text);
    }

    /**
     * Было ли исходящее в этом чате внутри cooldown-окна (любой автор):
     * свежий ответ куратора или бота снимает и ack, и повторное приветствие.
     */
    private function recentOutgoingInChat(TelegramSupportMessage $incoming): bool
    {
        $hours = max(1, (int) config('services.telegram_support.auto_ack_cooldown_hours', 6));

        return TelegramSupportMessage::query()
            ->where('telegram_chat_id', $incoming->telegram_chat_id)
            ->where('direction', 'outgoing')
            ->where('sent_at', '>=', now()->subHours($hours))
            ->exists();
    }

    /**
     * Поставить pending-исходящее и записать событие. $kind различает
     * facts / template / ack в meta одного события dm_auto_sent.
     *
     * @param  array<string, mixed>  $metaExtra
     * @return array{status: string, category: ?string}
     */
    private function sendAuto(
        TelegramSupportMessage $incoming,
        ?User $user,
        ?string $category,
        string $draft,
        string $kind,
        array $metaExtra = [],
    ): array {
        // H5776, политика v1, потолок первым: machinery со значением из
        // конфига. Нарушение = авто-стоп с трейсом (не вмешательство человека
        // в бота): студенту молчание, куратору подсказка, событие-трейс в meta.
        // Пилотные тестовые чаты (ENROLL_PILOT_TELEGRAM_IDS — сотрудники) потолком
        // не ограничены: прогон десятка диалогов подряд упирался в 8 автоответов
        // за сутки и выглядел как «бот молчит» (23-10-2026).
        $ceiling = EnrollPilot::listed([$incoming->telegram_chat_id])
            ? null
            : $this->ceilings->exceeded((int) $incoming->telegram_chat_id, $kind, $metaExtra);

        if ($ceiling !== null) {
            SupportAiReplyEvent::firstOrCreate(
                [
                    'telegram_support_message_id' => $incoming->id,
                    'event_type' => self::EVENT_CEILING_STOP,
                ],
                [
                    'meta' => [
                        'via' => self::VIA,
                        'kind' => $kind,
                        'category' => $category,
                        'reason' => $ceiling['reason'],
                        'detail' => $ceiling['detail'],
                        'window_hours' => $this->ceilings->windowHours(),
                        'source_telegram_message_id' => (int) $incoming->telegram_message_id,
                    ],
                ],
            );

            return $this->hintComplex(
                $incoming,
                $user,
                $category,
                (string) $incoming->text,
                false,
                null,
                '🛑 Авто-стоп по потолку ('.$ceiling['reason'].'): '.$ceiling['detail'].' Ответьте студенту сами.',
            );
        }

        // H5776, политика v1: гейты verify_gates_before_external_action перед
        // КАЖДОЙ автоотправкой. Нарушение любого = отправки нет, трейс
        // событием, маршрут человеку — конвейер падает в подсказку куратору.
        $violations = $this->policyGate->violations($draft, $kind, $metaExtra);

        if ($violations !== []) {
            SupportAiReplyEvent::firstOrCreate(
                [
                    'telegram_support_message_id' => $incoming->id,
                    'event_type' => self::EVENT_POLICY_BLOCKED,
                ],
                [
                    'meta' => [
                        'via' => self::VIA,
                        'kind' => $kind,
                        'category' => $category,
                        'gates' => $violations,
                        'draft_excerpt' => mb_substr($draft, 0, 200),
                        'source_telegram_message_id' => (int) $incoming->telegram_message_id,
                    ],
                ],
            );

            return $this->hintComplex(
                $incoming,
                $user,
                $category,
                (string) $incoming->text,
                false,
                null,
                '🛑 Черновик заблокирован политикой v1 ('.implode(
                    ', ',
                    array_map(static fn (array $v): string => $v['gate'], $violations),
                ).'). Ответьте студенту сами.',
            );
        }

        // Без привязки (21-10-2026, только ветка записи) — прямо в чат лички.
        $chat = $user === null ? $incoming->chat()->first() : null;
        $outgoing = $user !== null
            ? $this->replies->queueAiReply(
                $user,
                $draft,
                (int) $incoming->telegram_message_id,
                (int) $incoming->telegram_support_account_id ?: null,
            )
            : ($chat !== null
                ? $this->replies->queueUnlinkedDmMessage($chat, $draft, (int) $incoming->telegram_message_id, self::VIA)
                : null);

        if ($outgoing === null) {
            Log::warning('SupportDmAutoReply: не удалось поставить pending исходящее', [
                'user_id' => $user?->id,
                'incoming_id' => $incoming->id,
                'kind' => $kind,
            ]);

            return $this->hintComplex($incoming, $user, $category, (string) $incoming->text);
        }

        SupportAiReplyEvent::create([
            'telegram_support_message_id' => $outgoing->id,
            'event_type' => self::EVENT_SENT,
            'meta' => [
                'via' => self::VIA,
                'kind' => $kind,
                'category' => $category,
                'source_telegram_message_id' => (int) $incoming->telegram_message_id,
                ...$metaExtra,
            ],
        ]);

        return ['status' => 'sent', 'category' => $category];
    }

    /**
     * @return array{status: string, category: ?string}
     */
    /**
     * @param  array{draft: string, facts: array<string, mixed>, confidence: float, send_policy: string}|null  $resolvedFacts
     */
    private function hintComplex(
        TelegramSupportMessage $incoming,
        ?User $user,
        ?string $category,
        string $text,
        bool $aged = false,
        ?array $resolvedFacts = null,
        ?string $escalation = null,
        bool $standalone = false,
    ): array {
        // H5452: шум-фильтр на ХИНТ. Сервисные чаты и инфра-алерты («система
        // пишет сама себе») не занимают саппорт-полосу куратора. Молчаливое
        // подавление запрещено: каждое подавление = событие с причиной.
        // Автоответы/ack не тронуты — ветки выше требуют linked-пользователя,
        // у сервисных чатов его нет.
        $noiseReason = $this->hintNoiseReason($incoming, $text);

        if ($noiseReason !== null) {
            $this->recordHintSuppressed($incoming, $noiseReason);

            return ['status' => 'hint_suppressed', 'category' => $category];
        }

        // H5452: дедуп per-chat. Пока подсказка не погашена человеческим
        // ответом, серия сообщений одного чата обновляет существующий хинт
        // (счётчик серии в мете), а не плодит второй. 🔥 с любого сообщения
        // серии прилипает к открытому хинту.
        //
        // H7642: покупочное намерение рядом с записью — тёплый лид, куратору
        // нужен тот же 🔥, что у пробного.
        $fire = $this->moneyIntent($text) || $this->hasTrialIntent($text) || $this->purchaseIntent($text);

        // $standalone: подсказка несёт новое действие (готовая ссылка на оплату),
        // её нельзя дописать в старую серию — та могла висеть неделями (21-10-2026).
        if ($this->dedupEnabled() && ! $standalone) {
            $openHint = $this->openHintInChat($incoming);

            if ($openHint !== null) {
                if ((int) $openHint->telegram_support_message_id !== $incoming->id) {
                    $this->appendToOpenHint($openHint, $incoming, $fire);
                }

                return ['status' => 'hint_series', 'category' => $category];
            }
        }

        $hits = $this->faq->retrieve($text, 3);
        $name = $user?->name ?? 'без привязки';
        $catLabel = $category ?? 'без категории';
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeQuestion = htmlspecialchars(mb_substr($text, 0, 500), ENT_QUOTES, 'UTF-8');

        $lines = [
            ($fire ? '🔥' : '💡').' <b>Сложный вопрос — бот не ответил</b>',
            "Студент: {$safeName}",
            "Категория: {$catLabel}",
            '',
            "<i>{$safeQuestion}</i>",
        ];

        if ($hits !== []) {
            $lines[] = '';
            $lines[] = '<b>Из FAQ:</b>';
            foreach (array_slice($hits, 0, 3) as $i => $hit) {
                $title = htmlspecialchars((string) ($hit['title'] ?? $hit['chunk_id'] ?? ''), ENT_QUOTES, 'UTF-8');
                $snippet = htmlspecialchars(mb_substr((string) ($hit['snippet'] ?? ''), 0, 220), ENT_QUOTES, 'UTF-8');
                $n = $i + 1;
                $lines[] = "{$n}. {$title}";
                if ($snippet !== '') {
                    $lines[] = $snippet;
                }
            }
        }

        $lines[] = '';
        $lines[] = 'Студенту ничего не ушло. Ответьте в этом же Telegram.';

        if ($aged) {
            // H3765 A2: сообщение старше автоответного потолка. Куратор должен
            // видеть, что вопрос уже полежал: ответ «как ни в чём не бывало»
            // на позавчерашнее письмо читается хуже, чем ответ с оговоркой.
            $lines[] = sprintf(
                '⏳ Вопрос пролежал дольше %d ч — бот поэтому и промолчал.',
                (int) config('services.telegram_support.auto_reply_max_age_hours', 6),
            );
        }

        // H3765 A5: черновик под одну кнопку. Заводим его ДО отправки подсказки —
        // клавиатура несёт его id, и без записи кнопке нечего было бы отправить.
        //
        // H3999, рулинг A1: при расхождении по деньгам черновика нет ВООБЩЕ.
        // Иначе куратор получил бы под кнопку общую статью из FAQ («Оплата
        // из-за рубежа») ровно в тот момент, когда сумма спорная, — а «студенту
        // не уходит ничего» означает ничего, включая канреплай в один тап.
        $suggestion = $escalation !== null
            ? null
            : $this->oneTapSuggestion($incoming, $user, $category, $text, $hits, $resolvedFacts);

        // H4440 (MG 09-09-2026: «не надо каждый раз лазить в админку», вопрос-батарея
        // «кнопка для всех трёх»): кнопка под КАЖДЫМ черновиком — деньги/доступ/
        // сертификат больше не прячут её. Прежний draft_only-детур в админку
        // (H3999 A1) снят явным рулингом; маркер draft_only остаётся в facts.
        $sendable = $suggestion !== null;

        if ($sendable) {
            $lines[] = '';
            $lines[] = 'Кнопка ниже отправит студенту черновик как есть.';
        }

        if ($escalation !== null) {
            $lines[] = '';
            $lines[] = $escalation;
        }

        // H3393: подсказка уходит тому, кто реально отвечает на этом аккаунте
        // (hint_recipients), иначе — админам, как раньше.
        $recipients = $this->accountHintRecipients($incoming);
        $keyboard = ! $sendable ? null : [[[
            'text' => '📨 Отправить как есть',
            'callback_data' => self::SEND_CALLBACK_PREFIX.$suggestion->id,
        ]]];

        if ($recipients !== []) {
            $this->admins->notifyRecipients($recipients, implode("\n", $lines), $keyboard);
        } else {
            $this->admins->notifyAdmins(implode("\n", $lines), $keyboard);
        }

        $this->recordShadowWouldSend($incoming, $user, $category, $text, $hits);

        SupportAiReplyEvent::create([
            'telegram_support_message_id' => $incoming->id,
            'event_type' => self::EVENT_HINTED,
            'meta' => [
                'via' => self::VIA,
                'category' => $category,
                'source_telegram_message_id' => (int) $incoming->telegram_message_id,
                'aged' => $aged,
                'fire' => $fire,
                'series_count' => 1,
                'suggestion_id' => $suggestion?->id,
                'faq_chunk_ids' => array_values(array_map(
                    static fn (array $hit): string => (string) ($hit['chunk_id'] ?? ''),
                    $hits,
                )),
            ],
        ]);

        return ['status' => 'hinted', 'category' => $category];
    }

    /**
     * H3765 A5: запись-черновик, за которую цепляется inline-кнопка подсказки.
     *
     * H3999 (шаг I1a): раньше черновик заводился ТОЛЬКО из попадания в FAQ, и
     * потому подсказки по фактам и по шаблонам приходили куратору без кнопки —
     * то есть ровно те, которых в трафике большинство (FINDINGS §635). Теперь
     * источников три, в порядке убывания точности: попадание FAQ → факт LMS →
     * выверенный шаблон категории. Уникальный ключ (source_type, source_id)
     * держит инвариант «один черновик на сообщение»: повторный проход синка не
     * плодит вторую кнопку.
     *
     * Политика ответа переезжает в `facts.send_policy` черновика: отсюда её
     * читают и клавиатура подсказки, и кнопка {@see SupportHintSendButton}, и
     * очередь черновиков в админке. Резолвер только МЕТИТ, отправитель решает.
     *
     * @param  list<array<string, mixed>>  $hits
     * @param  array{draft: string, facts: array<string, mixed>, confidence: float, send_policy: string}|null  $resolvedFacts
     */
    private function oneTapSuggestion(
        TelegramSupportMessage $incoming,
        ?User $user,
        ?string $category,
        string $text,
        array $hits,
        ?array $resolvedFacts = null,
    ): ?SupportAnswerSuggestion {
        if ($user === null || $category === null) {
            return null;
        }

        // Порядок источников: СНАЧАЛА факты студента, потом FAQ, потом шаблон.
        //
        // Факты выше FAQ намеренно (H3999, найдено тестом забора): на вопрос
        // «сколько мне осталось доплатить» ретривер уверенно достаёт статью
        // «Сколько длится обучение» — та же категория, другой вопрос. Пока FAQ
        // шёл первым, куратор получал под кнопку общую статью ВМЕСТО расчёта
        // по кабинету этого студента, а посчитанный остаток не доезжал никуда.
        // Данные конкретного человека всегда точнее общей статьи.
        $draft = null;
        $kind = 'faq';
        $confidence = 0.0;
        $policy = SupportAnswerFactResolver::POLICY_AUTO;
        $extraFacts = [];

        if ($resolvedFacts !== null && trim((string) $resolvedFacts['draft']) !== '') {
            $draft = (string) $resolvedFacts['draft'];
            $kind = 'facts';
            $confidence = (float) ($resolvedFacts['confidence'] ?? 0.0);
            $policy = (string) ($resolvedFacts['send_policy'] ?? SupportAnswerFactResolver::POLICY_DRAFT_ONLY);
            $extraFacts = ['fact_type' => (string) ($resolvedFacts['facts']['type'] ?? '')];
        }

        if ($draft === null && $hits !== []) {
            $draft = $this->faqDraft($hits);
            $kind = 'faq';
            $confidence = HybridRetriever::bm25Score($hits[0] ?? []);
            $policy = SupportAnswerFactResolver::POLICY_AUTO;
            $extraFacts = $draft === null ? [] : [
                'faq_chunk_id' => (string) ($hits[0]['chunk_id'] ?? ''),
                'faq_title' => (string) ($hits[0]['title'] ?? ''),
            ];
        }

        if ($draft === null) {
            $template = $this->categoryTemplate($category, $user, $text);

            if ($template !== null) {
                $draft = $template['draft'];
                $kind = 'template';
                $confidence = 0.0;
                $extraFacts = [
                    'template_id' => $template['template_id'],
                    'template_title' => $template['template_title'],
                ];
            }
        }

        if ($draft === null) {
            return null;
        }

        return SupportAnswerSuggestion::firstOrCreate(
            [
                'source_type' => SupportAnswerSuggestion::SOURCE_TELEGRAM_SUPPORT_MESSAGE,
                'source_id' => $incoming->id,
            ],
            [
                'user_id' => $user->id,
                'category' => $category,
                'detected_text' => mb_substr($text, 0, 2000),
                'draft_text' => $draft,
                'facts' => [
                    'via' => self::VIA,
                    'kind' => $kind,
                    'send_policy' => $policy,
                    'source_telegram_message_id' => (int) $incoming->telegram_message_id,
                    ...$extraFacts,
                ],
                'confidence' => $confidence,
                'status' => SupportAnswerSuggestion::STATUS_PENDING,
            ],
        );
    }

    /**
     * Выверенный канреплай категории (S9/H1838) как черновик под кнопку.
     *
     * Отличие от автоответа шаблоном выше: там нужен пер-аккаунтный гейт и флаг
     * автоотправки, потому что текст уходит студенту сам. Здесь текст никуда не
     * уходит — его читает куратор, — поэтому гейт не нужен, а связь категории с
     * шаблоном одна и та же.
     *
     * @return array{draft: string, template_id: int, template_title: string}|null
     */
    private function categoryTemplate(string $category, User $user, ?string $text = null): ?array
    {
        $template = MessageTemplate::query()
            ->boundToSuggesterCategory($category)
            ->orderByDesc('updated_at')
            ->first();

        if ($template === null) {
            return null;
        }

        $draft = $template->renderForSupport($user, $text);

        if (trim($draft) === '') {
            return null;
        }

        return [
            'draft' => $draft,
            'template_id' => (int) $template->id,
            'template_title' => (string) $template->title,
        ];
    }

    /**
     * H3999, рулинг A1: может ли этот факт уйти студенту САМ.
     *
     * Два независимых условия, и оба обязательны. Политика ответа — что сказал
     * резолвер; список живых типов — что открыл человек после недели тени.
     *
     * @param  array{draft: string, facts: array<string, mixed>, confidence: float, send_policy: string}  $resolved
     */
    private function factMayAutoSend(array $resolved): bool
    {
        if (($resolved['send_policy'] ?? null) !== SupportAnswerFactResolver::POLICY_AUTO) {
            return false;
        }

        $type = (string) ($resolved['facts']['type'] ?? '');

        return $type !== '' && in_array($type, $this->liveFactTypes(), true);
    }

    /**
     * Типы фактов, которые бот отправляет студенту сам.
     *
     * Дефолт конфига — ровно те три, что уходили до H3999. Деньги, доступ и
     * сертификат вычёркиваются ЗДЕСЬ, в коде: правка конфига не должна уметь
     * снять запрет рулинга A1 — ровно так же, как D/E вычеркнуты из живых
     * категорий FAQ в {@see self::liveFaqCategories()}.
     *
     * @return list<string>
     */
    private function liveFactTypes(): array
    {
        $configured = config('support.facts.live_types', []);

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', $configured),
            static fn (string $type): bool => ! in_array($type, SupportAnswerFactResolver::NEVER_AUTO_TYPES, true),
        ));
    }

    /**
     * H3999, теневой сбор по фактам: «отправил бы, но тип ещё не живой».
     *
     * Пишем только то, что действительно ушло бы при открытом типе: черновики
     * навсегда (деньги/доступ/сертификат) в выборку недели не попадают —
     * иначе точность считалась бы по строкам, которые никто не собирался
     * отправлять.
     *
     * @param  array{draft: string, facts: array<string, mixed>, confidence: float, send_policy: string}  $resolved
     */
    private function recordFactShadowWouldSend(
        TelegramSupportMessage $incoming,
        User $user,
        string $category,
        array $resolved,
    ): void {
        if (! (bool) config('features.support_dm_auto_reply_shadow', false)) {
            return;
        }

        if (($resolved['send_policy'] ?? null) !== SupportAnswerFactResolver::POLICY_AUTO) {
            return;
        }

        SupportAiReplyEvent::firstOrCreate(
            [
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_FACT_SHADOW_WOULD_SEND,
            ],
            [
                'meta' => [
                    'via' => self::VIA,
                    'category' => $category,
                    'fact_type' => (string) ($resolved['facts']['type'] ?? ''),
                    'confidence' => (float) ($resolved['confidence'] ?? 0.0),
                    'draft' => (string) $resolved['draft'],
                    'user_id' => $user->id,
                    'telegram_chat_id' => (int) $incoming->telegram_chat_id,
                ],
            ],
        );
    }

    /**
     * H3999, рулинг A1: расчётный остаток разошёлся с суммой, названной
     * студентом. Студенту не уходит ничего; куратор видит подсказку без кнопки;
     * финансовому ведущему заводится follow-up.
     *
     * Проверенная оговорка: {@see SupportFollowUpService::create()} БРОСАЕТ при
     * выключенном флаге `features.support_follow_up_tasks`, поэтому флаг
     * проверяется здесь, а не ловится исключением. Флаг выключен — остаётся
     * обычная подсказка куратору, и это не деградация: человек в контуре был и
     * остаётся, задача лишь не заводится автоматически.
     *
     * @param  array{draft: string, facts: array<string, mixed>, confidence: float, send_policy: string}  $resolved
     */
    private function escalateBalanceDispute(
        TelegramSupportMessage $incoming,
        User $user,
        array $resolved,
    ): string {
        $claimed = $resolved['facts']['claimed_amount'] ?? null;
        $note = 'Расхождение по оплате: студент называет сумму '
            .($claimed === null ? '—' : number_format((float) $claimed, 0, ',', ' ').' ₽')
            .', расчёт по кабинету другой. Сверьте по кассе и ответьте студенту сами.';

        SupportAiReplyEvent::firstOrCreate(
            [
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_BALANCE_DISPUTE,
            ],
            [
                'meta' => [
                    'via' => self::VIA,
                    'user_id' => $user->id,
                    'claimed_amount' => $claimed === null ? null : (float) $claimed,
                    'courses' => $resolved['facts']['courses'] ?? [],
                ],
            ],
        );

        if (! (bool) config('features.support_follow_up_tasks', false)) {
            return '💸 Расхождение по оплате — студенту ничего не ушло. Задача не заведена: features.support_follow_up_tasks выключен.';
        }

        // Тред открываем, если открытого нет: follow-up цепляется к треду, и
        // «задачи нет, потому что треда не было» — худший исход расхождения по
        // деньгам. Открытие треда здесь не отправляет студенту ничего.
        $thread = $this->conversations->currentFor($user) ?? $this->conversations->openFor($user);

        $this->followUps->create(
            $thread,
            now()->addDay(),
            $this->financeLead(),
            FollowUpTask::TYPE_MESSAGE,
            $note,
        );

        return '💸 Расхождение по оплате — студенту ничего не ушло, задача финансовому ведущему заведена.';
    }

    /** Финансовый ведущий из конфига; null — задача остаётся неназначенной. */
    private function financeLead(): ?User
    {
        $id = config('support.escalation.finance_lead_user_id');

        // Пустая строка из .env — это «не задано», а не пользователь #0.
        return $id === null || trim((string) $id) === ''
            ? null
            : User::query()->find((int) $id);
    }

    /**
     * Черновик студенту из лучшего попадания FAQ. Цитата обязательна (рулинг
     * R3): студент должен видеть, откуда взят ответ, а куратор — что именно
     * уйдёт по кнопке.
     *
     * @param  list<array<string, mixed>>  $hits
     */
    private function faqDraft(array $hits): ?string
    {
        $best = $hits[0] ?? null;
        $snippet = trim((string) ($best['snippet'] ?? ''));
        if ($snippet === '') {
            return null;
        }

        $title = trim((string) ($best['title'] ?? ''));
        $citation = $title === '' ? 'наш FAQ' : "наш FAQ, раздел «{$title}»";

        return "Намасте!\n\n{$snippet}\n\nИсточник — {$citation}. Если вопрос остался, напишите — ответит куратор.";
    }

    /**
     * H3765 A3, теневой режим. Пишет «отправил бы» и НИЧЕГО не отправляет.
     *
     * Условия ровно те, при которых живая автоотправка была бы допущена
     * (рулинг R3): включён флаг тени, студент привязан, категория безопасная
     * (D-деньги и E-доступы исключены), лучший BM25-скор не ниже порога.
     * Событие пишется firstOrCreate — повторные заходы синка одного и того же
     * сообщения не раздувают недельную выборку.
     *
     * @param  list<array<string, mixed>>  $hits
     */
    private function recordShadowWouldSend(
        TelegramSupportMessage $incoming,
        ?User $user,
        ?string $category,
        string $text,
        array $hits,
    ): void {
        if (! (bool) config('features.support_dm_auto_reply_shadow', false)) {
            return;
        }

        if ($user === null || $category === null || $hits === []) {
            return;
        }

        $allowed = config('support.faq_rag.shadow_categories', ['A', 'B', 'C', 'F']);
        if (! is_array($allowed) || ! in_array($category, $allowed, true)) {
            return;
        }

        // H5065: теневая калибровка B5 выводилась в домене BM25 — и порог, и
        // записываемый в событие score обязаны быть в нём же, иначе недельный
        // отчёт support:shadow-report группирует RRF-скор по полосам BM25.
        $score = HybridRetriever::bm25Score($hits[0] ?? []);
        if ($score < $this->scoreFloor($category)) {
            return;
        }

        $draft = $this->faqDraft($hits);
        if ($draft === null) {
            return;
        }

        SupportAiReplyEvent::firstOrCreate(
            [
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_SHADOW_WOULD_SEND,
            ],
            [
                'meta' => [
                    'via' => self::VIA,
                    'category' => $category,
                    'score' => round($score, 4),
                    'chunk_id' => (string) ($hits[0]['chunk_id'] ?? ''),
                    'draft' => $draft,
                    // Сам вопрос в событие не кладём: недельный отчёт читает
                    // человек, а тексты студентов уже лежат в своей таблице.
                    // Хэш нужен только чтобы склеить повторы одного вопроса.
                    'question_hash' => hash('sha256', mb_strtolower(trim($text))),
                    'user_id' => $user->id,
                    'telegram_chat_id' => (int) $incoming->telegram_chat_id,
                ],
            ],
        );
    }

    /**
     * H3766 B5 — порог скора, выведенный ПОКАТЕГОРИЙНО на 100-вопросном наборе
     * (`php artisan faq:score-floor`). Категорийный порог всегда строже общего:
     * берём максимум, чтобы правка одного числа не могла ослабить другое.
     *
     * ОДНО определение на тень и на живую отправку — в этом весь смысл теневой
     * калибровки. Разойдись они, и «мы это неделю измеряли в тени» перестало бы
     * что-либо значить про то, что уходит студенту.
     */
    /**
     * H3768 — категории, в которых живой автоответ из FAQ вообще допускается.
     *
     * Рулинг MG 31-08-2026 «только F»: из четырёх теневых категорий живой
     * становится одна — материалы/ДЗ/сертификаты. Это единственная категория,
     * где выведенные B5 пороги дают обещанные R3 95 % точности при разумном
     * покрытии (41 %); у A/B/C 95 % достигаются только на 2–3 вопросах.
     *
     * D (деньги) и E (доступы) вычёркиваются здесь же и безусловно: рулинг R3
     * запрещает их независимо от скора, и запрет не должен зависеть от того,
     * что кто-то однажды впишет в конфиг.
     *
     * @return list<string>
     */
    private function liveFaqCategories(): array
    {
        if (! (bool) config('features.support_dm_auto_reply_live_faq', false)) {
            return [];
        }

        $configured = config('support.faq_rag.live_categories', []);
        if (! is_array($configured)) {
            return [];
        }

        $banned = [
            SupportAnswerSuggestion::CATEGORY_PAYMENT,
            SupportAnswerSuggestion::CATEGORY_ACCESS,
        ];

        return array_values(array_filter(
            array_map('strval', $configured),
            static fn (string $c): bool => ! in_array($c, $banned, true),
        ));
    }

    private function scoreFloor(string $category): float
    {
        // H3766 B5: один lookup — FaqScoreFloor (H6185), общий с web-полосой.
        return FaqScoreFloor::for($category);
    }

    /**
     * H4404: LLM-ветка целиком — refuse-гейты, формулировка, тень или
     * отправка. null — ветка не сработала (гейт не пустил или LLM не дал
     * текста); вызывающий идёт дальше по конвейеру (шаблон, ack, hint).
     *
     * @return array{status: string, category: ?string}|null
     */
    private function llmReply(TelegramSupportMessage $incoming, User $user, string $text): ?array
    {
        $refusal = $this->llmRefusalReason($text);

        if ($refusal !== null) {
            $this->recordLlmRefused($incoming, $user, $refusal);

            return null;
        }

        // Retrieval тот же, что у FAQ-ветки, но контекст — ОБЩАЯ база знаний:
        // LLM формулирует ТОЛЬКО по живым разделам справки. Ниже floor'а
        // формулировать не из чего — позволить LLM отвечать «по памяти»
        // значило бы снять рулинг R3.
        $context = $this->knowledge->context($text);
        // H5065: домен порога — BM25, см. scoreFloor()/llmScoreFloor().
        $score = $context->bestBm25Score();
        if ($context->isEmpty() || $score < $this->llmScoreFloor()) {
            $this->recordLlmRefused($incoming, $user, 'below_score_floor', $score);

            return null;
        }

        // H6918-2: per-conversation словарь — кто собеседник по профилю, а не
        // только по тексту. У нелинкованного студента users-строки нет, но
        // contact хранит display name/username: они закрывают bare-фамилию и
        // ник без @, которые текстовый проход может не увидеть.
        $participantNames = array_values(array_filter([
            (string) ($incoming->contact?->name ?? ''),
            (string) ($user->name ?? ''),
        ], static fn (string $value): bool => trim($value) !== ''));
        $participantNicks = array_values(array_filter([
            (string) ($incoming->contact?->username ?? ''),
            (string) ($user->telegram_username ?? ''),
        ], static fn (string $value): bool => trim($value) !== ''));

        $composed = $this->llm->compose($text, $context, $participantNames, $participantNicks);

        if ($composed === null) {
            // Неудача формулировки (ключ/провайдер/пустой ответ) — НЕ отказ
            // по политике, писать dm_llm_refused не нужно: конвейер сам уйдёт
            // в ack/hint, и студент не увидит лишнего.
            return null;
        }

        // H4429: живой режим = env-флаг ИЛИ штамп авто-рубильника в
        // marketing_settings (MG 08-09-2026: live после недели тени, без
        // переспрашивания). R3-гейты ниже остаются в коде при любом пути.
        if (! SupportDailyDigest::llmLive()) {
            $this->recordLlmShadowWouldSend($incoming, $user, $text, $composed, $score);

            return null;
        }

        // Рулинг W3: не чаще одного LLM-ответа на серию сообщений студента —
        // тот же cooldown-инвариант, что у ack (recentOutgoingInChat), плюс
        // пер-аккаунтный гейт: ветка шлёт сама, значит аккаунт должен был
        // разрешить автоответы.
        if (! $this->accountAllowsAutoReply($incoming) || $this->recentOutgoingInChat($incoming)) {
            $this->recordLlmRefused($incoming, $user, 'cooldown_or_account', $score);

            return null;
        }

        $result = $this->sendAuto($incoming, $user, null, $composed['draft'], self::KIND_LLM_DRAFT, [
            'prompt_version' => self::LLM_PROMPT_VERSION,
            'model' => $composed['model'],
            'usage' => $composed['usage'],
            'faq_chunk_ids' => $composed['chunk_ids'],
            'score' => round($score, 4),
        ]);

        return $result['status'] === 'sent' ? $result : null;
    }

    /**
     * R3-запреты LLM-ветки: причина отказа или null, если тема допустима.
     *
     * Проверка ДО вызова LLM, в коде, а не конфигом: правка .env не должна
     * уметь отправить формулировку модели на деньгах (D), доступах (E) или
     * спаме. Денежные вопросы дополнительно страхует fact-resolver выше по
     * конвейеру, но эта ветка не должна зависеть от классификатора — потому
     * свой, независимый список стоп-слов.
     */
    private function llmRefusalReason(string $text): ?string
    {
        $normalized = mb_strtolower($text);

        $spamPatterns = ['/теле[гг]рам\s*канал/iu', '/подписа[тт]ь/iu', '/реклам/iu', '/спам/iu'];
        foreach ($spamPatterns as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return 'spam';
            }
        }

        if ($this->moneyIntent($normalized)) {
            return 'money';
        }

        $accessPatterns = ['/нет\s+доступ|не\s+(?:могу\s+)?(?:войти|зайти|попасть)|парол|логин|\bкабинет/iu'];
        foreach ($accessPatterns as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return 'access';
            }
        }

        return null;
    }

    /**
     * Есть ли в тексте денежное намерение. Тот же список слов, что был в
     * llmRefusalReason() со дня H4404; вынесен сюда, чтобы им же пользовался
     * забор факт-автоответа (см. константу и инцидент 19-09-2026).
     */
    private function moneyIntent(string $text): bool
    {
        return preg_match(self::MONEY_INTENT_PATTERN, $text) === 1;
    }

    /**
     * H7642: recording-факт молчит на покупочном/записном намерении — вопрос
     * «приобрести запись» или «записаться на курс» решает куратор. Остальные
     * типы фактов (zoom/schedule) не трогаем: гасит только запись.
     *
     * @param  array{draft: string, facts: array<string, mixed>, confidence: float, send_policy: string}  $resolved
     */
    private function recordingBlockedByIntent(array $resolved, string $text): bool
    {
        if ((string) ($resolved['facts']['type'] ?? '') !== SupportAnswerFactResolver::TYPE_RECORDING) {
            return false;
        }

        return $this->purchaseIntent($text);
    }

    /** Покупка/запись намерением — тот же список слов, что в заборе выше. */
    private function purchaseIntent(string $text): bool
    {
        return preg_match(self::PURCHASE_INTENT_PATTERN, $text) === 1;
    }

    /**
     * Ссылка на оплату выбранной группы (features.support_enroll_pay_link).
     *
     * Ответ — kind 'facts': сумма и ссылка взяты из Tariff системой, так что
     * гейт money_amount_matches_system её пропускает (fact_type — цитата).
     * Человек уже отвечает в чате (свежее исходящее не от бота) → бот не
     * встревает, а кладёт готовую ссылку в подсказку куратору. Группа не
     * понята однозначно → подсказка со списком кандидатов. Одна и та же
     * ссылка в один чат — не чаще раза в сутки.
     *
     * @return array{status: string, category: ?string}|null null — ветка не про это сообщение
     */
    private function enrollPayLink(TelegramSupportMessage $incoming, ?User $user, ?string $category, string $text): ?array
    {
        if (! (bool) config('features.support_enroll_pay_link', false)
            || preg_match(self::ENROLL_INTENT_PATTERN, $text) !== 1
            || $this->moneyReport($text)
            || ! EnrollPilot::allows([$incoming->telegram_chat_id])
            // Пилотный аккаунт проверяется без auto_reply_enabled: включать
            // ради проверки все автоответы аккаунта нельзя (21-10-2026).
            || ! ($this->accountAllowsAutoReply($incoming) || EnrollPilot::listed([$incoming->telegram_chat_id]))
        ) {
            return null;
        }

        $history = $this->recentIncomingTexts($incoming);

        // Без привязки к кабинету — только контакт лички, ещё ни к кому не
        // привязанный: ссылку подпишем на него, привязку сделает оплата.
        $contact = null;
        if ($user === null) {
            $contact = $this->unlinkedContact($incoming);
            if ($contact === null) {
                return null;
            }
        }

        $resolved = $this->enrollGroups->resolve([$text, ...$history], $contact);

        if ($resolved === null) {
            return null;
        }

        $group = $resolved['group'];

        if ($group === null) {
            $names = $resolved['candidates']->take(5)->pluck('name')->implode('; ');

            return $this->hintComplex($incoming, $user, $category ?? SupportAnswerSuggestion::CATEGORY_PAYMENT, $text, false, null,
                $names !== ''
                    ? "🧭 Студент хочет записаться, группа неоднозначна: {$names}. Уточните и пришлите ссылку на оплату."
                    : '🧭 Студент хочет записаться, но подходящей группы с активным тарифом не нашлось. Ответьте сами.',
                standalone: true);
        }

        $tariff = $resolved['tariff'];
        $price = number_format((float) $tariff->price, 0, ',', ' ');
        $slot = $this->groupSlotLabel($group);
        $draft = "Намасте!\n\nЗаписываем вас в группу «{$group->name}»".($slot !== '' ? " ({$slot})" : '').'.'
            ."\n\nОплата блока {$resolved['block']} — {$price} ₽: {$resolved['url']}"
            ."\n\nПосле оплаты пришлём ссылку для входа в чат группы.";

        if ($this->recentHumanOutgoingInChat($incoming)) {
            return $this->hintComplex($incoming, $user, $category ?? SupportAnswerSuggestion::CATEGORY_PAYMENT, $text, false, null,
                "🧭 Готовая ссылка на оплату (группа «{$group->name}», блок {$resolved['block']}, {$price} ₽): {$resolved['url']}",
                standalone: true);
        }

        if (! TelegramSendGuard::claimKey('enroll-pay-link:'.$incoming->telegram_chat_id.':'.$group->id, 86400)) {
            return ['status' => 'skip', 'category' => $category];
        }

        return $this->sendAuto($incoming, $user, $category, $draft, 'facts', [
            'fact_type' => 'enroll_pay_link',
            'group_id' => $group->id,
            'tariff_id' => $tariff->id,
            'block' => $resolved['block'],
        ]);
    }

    /**
     * «Как оплатить?» (features.support_pay_clarify, 22-10-2026).
     *
     * Бот не угадывает, что студент хочет оплатить, а спрашивает — открыто,
     * без списка вариантов (23-10-2026): «курс или группа и какой блок». Ответ
     * разбирает {@see PayChoiceOptions::resolve()}: одна группа — ссылка на
     * чекаут; несколько — переспрос, называющий только подошедшие; группа без
     * блока — вопрос о блоке; ничего — «не нашёл, напишите название или номер».
     * Бот не молчит: после PAY_CLARIFY_MAX_ROUNDS непонятных ответов студенту
     * «передаю куратору», куратору подсказка. Вопрос — событие dm_auto_sent с
     * fact_type pay_clarify (meta: pay_ask, pay_target, pay_candidates, round).
     * Студент сразу назвал и что, и блок — ссылка без вопроса. «Не могу
     * оплатить / ошибка» — куратору параллельно подсказка «проблема с оплатой».
     *
     * Локальная модель ({@see PayDialogInterpreter}) читает весь разговор и
     * может сразу выбрать вариант; не выбрала — работают правила выше.
     *
     * @return array{status: string, category: ?string}|null null — ветка не про это сообщение
     */
    private function payClarify(TelegramSupportMessage $incoming, ?User $user, ?string $category, string $text): ?array
    {
        if (! (bool) config('features.support_pay_clarify', false)
            || $this->moneyReport($text)
            || ! EnrollPilot::allows([$incoming->telegram_chat_id])
            || ! ($this->accountAllowsAutoReply($incoming) || EnrollPilot::listed([$incoming->telegram_chat_id]))
        ) {
            return null;
        }

        $contact = null;
        if ($user === null) {
            $contact = $this->unlinkedContact($incoming);
            if ($contact === null) {
                return null;
            }
        }

        $category ??= SupportAnswerSuggestion::CATEGORY_PAYMENT;
        $open = $this->openPayClarify($incoming);
        $talkGoesOn = $open !== null || $this->payClarifyEvents($incoming, self::PAY_CLARIFY_WINDOW_HOURS)->isNotEmpty();
        $human = preg_match(self::PAY_HUMAN_PATTERN, $text) === 1;

        // Возврат, рассрочка, скидка посреди разговора об оплате — человек;
        // студенту говорим, что передали, а не молчим.
        if ($human) {
            return $talkGoesOn ? $this->payHandoff($open, $incoming, $user, $category, $text, 'human') : null;
        }

        $mode = (string) config('features.support_pay_dialog_llm', 'off');
        $decision = null;
        $llmCalled = false;

        if ($mode !== 'off'
            && ($talkGoesOn || $this->moneyIntent($text) || $this->asksToPay($text)
                || preg_match(self::ENROLL_INTENT_PATTERN, $text) === 1)
        ) {
            $decision = $this->payDialog->interpret($incoming, $user, [$text, ...$this->recentIncomingTexts($incoming)]);
            $llmCalled = true;
        }

        // «Всегда уточнять» (пилот 23-10-2026): на свежее «хочу оплатить» модель
        // выбрала вчерашнюю группу из истории. Без открытого вопроса и без
        // названного в сообщении курса/группы/блока — не угадываем, спрашиваем.
        if ($decision !== null && $decision['option'] !== null && $open === null
            && (! $this->payChoices->namesTarget($text)
                || (! $this->asksToPay($text) && ! $this->payChoices->namesBlock($text)))) {
            $decision = [...$decision, 'option' => null, 'missing' => 'what'];
        }

        // Модель выбирает, только когда правила по словам студента ничего не
        // нашли («тот же, что в прошлый раз»). Назвал курс, группу или день —
        // решают правила: модель брала группу из прошлого разговора («весь
        // курс санкхьи» → упанишады) и угадывала одну из нескольких («по
        // понедельникам»), пилот 23-10-2026.
        // И только как ответ на вопрос бота: на новое сообщение модель тянула
        // группу из прошлого разговора.
        if ($decision !== null && $decision['option'] !== null) {
            $rules = $this->payChoices->resolve($user, $text, $this->payContext($open));
            if ($open === null || $rules['kind'] !== 'none' || ($rules['note'] ?? null) !== null) {
                $decision = [...$decision, 'option' => null, 'missing' => $rules['kind'] === 'block' ? 'block' : 'what'];
            }
        }

        if ($llmCalled) {
            SupportAiReplyEvent::create([
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_PAY_LLM_SHADOW,
                'meta' => ['via' => self::VIA, 'mode' => $mode, 'llm' => $decision, 'text' => mb_substr($text, 0, 300)],
            ]);
        }

        if ($mode === 'live' && $decision !== null) {
            // Модель зовётся только на сообщения про оплату — «человек» здесь
            // и вне начатого разговора значит рассрочку, скидку, спор о сумме.
            if ($decision['intent'] === 'human') {
                return $this->payHandoff($open, $incoming, $user, $category, $text, 'human');
            }

            if ($decision['option'] !== null) {
                $this->closePayClarify($open, $incoming, 'link');
                $problem = $decision['intent'] === 'pay_problem' || (bool) ($open?->meta['pay_problem'] ?? false);
                if ($decision['intent'] === 'pay_problem') {
                    $this->payProblemHint($incoming, $user, $category, $text);
                }

                return $this->sendPayChoiceLink($incoming, $user, $contact, $category, $text, $decision['option'], $problem, answering: $open !== null);
            }
        }

        $result = $this->payClarifyByRules($incoming, $user, $contact, $category, $text, $open, $talkGoesOn);

        // Решение модели записано выше (и «не решила», llm = null) — рядом то,
        // что сделали правила: так видно, где она права, а где молчит.
        if ($llmCalled) {
            $event = SupportAiReplyEvent::query()->where('telegram_support_message_id', $incoming->id)
                ->where('event_type', self::EVENT_PAY_LLM_SHADOW)->latest('id')->first();
            $event?->forceFill(['meta' => [...$event->meta, 'rules_status' => $result['status'] ?? null]])->save();
        }

        return $result;
    }

    /**
     * Путь на правилах (он же запасной, когда модель молчит).
     *
     * @return array{status: string, category: ?string}|null
     */
    private function payClarifyByRules(
        TelegramSupportMessage $incoming,
        ?User $user,
        ?TelegramSupportContact $contact,
        string $category,
        string $text,
        ?SupportAiReplyEvent $open,
        bool $talkGoesOn,
    ): ?array {
        if ($open !== null) {
            return $this->answerPayClarify($open, $incoming, $user, $contact, $category, $text);
        }

        // Разговор об оплате уже идёт (вопрос был недавно): «философия санкхья
        // 2 блок» без слова «оплатить» — тоже просьба о ссылке (22-10-2026).
        $payTalk = $this->asksToPay($text);

        if (! $payTalk && ! $talkGoesOn) {
            return null;
        }

        $problem = $payTalk && preg_match(self::PAY_PROBLEM_PATTERN, $text) === 1;
        $resolved = $this->payChoices->namesTarget($text) ? $this->payChoices->resolve($user, $text) : ['kind' => 'none'];

        // Продолжение разговора без слова «оплатить»: ссылка, только если
        // названы и группа, и блок («санкхья 2 блок»); «а в гр.63 когда
        // занятие?» — уже о другом.
        if (! $payTalk && ($resolved['kind'] !== 'link' || ! $this->payChoices->namesBlock($text))) {
            return null;
        }

        if ($problem) {
            $this->payProblemHint($incoming, $user, $category, $text);
        }

        if ($resolved['kind'] === 'link') {
            return $this->sendPayChoiceLink($incoming, $user, $contact, $category, $text, $resolved['option'], $problem);
        }

        if ($this->recentHumanOutgoingInChat($incoming)) {
            return $this->hintComplex($incoming, $user, $category, $text, false, null,
                '🧭 Студент спрашивает, как оплатить. Уточните, что именно и какой блок, и пришлите ссылку.',
                standalone: true);
        }

        return $this->askPayQuestion($incoming, $user, $category, $text, $problem, $resolved, 1,
            $this->payChoices->namesTarget($text) ? [$text] : []);
    }

    /**
     * Ответ на вопрос бота «что оплатить».
     *
     * @return array{status: string, category: ?string}|null
     */
    private function answerPayClarify(
        SupportAiReplyEvent $open,
        TelegramSupportMessage $incoming,
        ?User $user,
        ?TelegramSupportContact $contact,
        string $category,
        string $text,
    ): ?array {
        $resolved = $this->payChoices->resolve($user, $text, $this->payContext($open));

        // Ни группы, ни блока, ни слова об оплате — это другой вопрос, а не
        // ответ: его обработает обычный конвейер, вопрос об оплате ждёт.
        if ($resolved['kind'] === 'none' && ! $this->payChoices->namesTarget($text) && ! $this->moneyIntent($text)
            && ! $this->asksToPay($text)) {
            return null;
        }

        $problem = (bool) ($open->meta['pay_problem'] ?? false);

        if ($resolved['kind'] === 'link') {
            $this->closePayClarify($open, $incoming, 'link');

            return $this->sendPayChoiceLink($incoming, $user, $contact, $category, $text, $resolved['option'], $problem, answering: true);
        }

        // Считаются только непонятые ответы: «по понедельникам» → «какая
        // из групп» → «по грамматике» — разговор идёт, это не промах.
        $round = (int) ($open->meta['round'] ?? 1);
        $misses = (int) ($open->meta['misses'] ?? 0) + ($resolved['kind'] === 'none' && ($resolved['note'] ?? null) === null ? 1 : 0);
        if ($misses >= self::PAY_CLARIFY_MAX_ROUNDS || $round >= self::PAY_CLARIFY_MAX_STEPS) {
            return $this->payHandoff($open, $incoming, $user, $category, $text, 'unparsed');
        }

        $this->closePayClarify($open, $incoming, 'asked');

        $said = array_slice([...$this->payContext($open)['texts'], $text], -4);

        return $this->askPayQuestion($incoming, $user, $category, $text, $problem, $resolved, $round + 1, $said, $misses);
    }

    /**
     * Вопрос студенту: что оплатить (none), какая из групп (which), какой
     * блок (block). Без цен и без списка «на выбор» — только то, что назвал
     * сам студент.
     *
     * @param  array{kind: string, targets?: list<array{course_id: int, group_id: ?int}>, target?: array{course_id: int, group_id: ?int}, note?: ?string}  $resolved
     * @param  list<string>  $said  что студент уже сказал в этом разговоре
     * @return array{status: string, category: ?string}|null
     */
    private function askPayQuestion(
        TelegramSupportMessage $incoming,
        ?User $user,
        string $category,
        string $text,
        bool $problem,
        array $resolved,
        int $round,
        array $said = [],
        int $misses = 0,
    ): ?array {
        $kind = $resolved['kind'];
        $note = $resolved['note'] ?? null;

        $draft = match ($kind) {
            'which' => "Нашёл несколько подходящих групп:\n"
                .implode("\n", array_map(fn (array $t) => '— '.$this->payChoices->targetLabel($t), $resolved['targets']))
                ."\n\nКакую из них оплатить и какой блок?",
            'block' => trim(($resolved['note'] ?? '')."\n\nКакой блок ".$this->payChoices->targetLabel($resolved['target']).' оплатить? Напишите номер блока — пришлю ссылку.'),
            default => match (true) {
                $note !== null => $note."\n\nЧто ещё хотите оплатить? Напишите название курса или номер группы и блок.",
                $round === 1 => "Намасте!\n\nПодскажите, пожалуйста, что хотите оплатить: название курса или группы (можно номер группы или день и время занятий) и какой блок. Пришлю ссылку на оплату.",
                default => 'Не нашёл такой курс или группу. Напишите, пожалуйста, название курса или номер группы (например, «гр.63») и блок.',
            },
        };

        if (! TelegramSendGuard::claimKey('pay-clarify:'.$incoming->telegram_chat_id.':'.$incoming->id, 300)) {
            return null;
        }

        return $this->sendAuto($incoming, $user, $category, $draft, 'facts', [
            'fact_type' => 'pay_clarify',
            'pay_ask' => $kind,
            'pay_target' => $resolved['target'] ?? null,
            'pay_candidates' => $resolved['targets'] ?? [],
            'pay_problem' => $problem,
            'pay_texts' => array_values($said),
            'pay_rejected' => $resolved['rejected'] ?? [],
            'round' => $round,
            'misses' => $misses,
        ]);
    }

    /**
     * Бот дальше не справится (не понял ответ или тема для человека):
     * студенту — «передаю куратору», куратору — подсказка с контекстом.
     *
     * @return array{status: string, category: ?string}
     */
    private function payHandoff(
        ?SupportAiReplyEvent $open,
        TelegramSupportMessage $incoming,
        ?User $user,
        string $category,
        string $text,
        string $reason,
    ): array {
        $this->closePayClarify($open, $incoming, $reason === 'human' ? 'human' : 'unparsed');

        $hint = $this->hintComplex($incoming, $user, $category, $text, false, null,
            $reason === 'human'
                ? '🧭 В разговоре об оплате студенту нужен человек (возврат, рассрочка, скидка или спор о сумме). Бот ответил, что передал вам.'
                : '🧭 Бот несколько раз уточнял, что оплатить, и не понял ответ. Бот ответил, что передал вам — пришлите ссылку сами.',
            standalone: true);

        if (! TelegramSendGuard::claimKey('pay-handoff:'.$incoming->telegram_chat_id.':'.$incoming->id, 300)) {
            return $hint;
        }

        return $this->sendAuto($incoming, $user, $category,
            'Передаю ваш вопрос куратору — он ответит здесь, в этом чате.', 'facts', [
                'fact_type' => 'pay_handoff',
                'reason' => $reason,
            ]);
    }

    /**
     * Просьба об оплате: «как оплатить», «хочу оплатить», а также «можно сразу
     * за весь курс санкхьи?» и «оплата 2 блока гр.63» — слово об оплате или
     * «за весь курс / за N блок» рядом с названным курсом или группой.
     */
    private function asksToPay(string $text): bool
    {
        if (preg_match(self::PAY_HELP_PATTERN, $text) === 1) {
            return true;
        }

        return (preg_match('/оплат|заплат|ссылк\p{L}*\s+на\s+оплат/iu', $text) === 1
                || preg_match('/(?<!\p{L})за\s+(?:весь|целый|\d{1,2}|\p{L}+\s+блок)/iu', $text) === 1)
            && $this->payChoices->namesTarget($text);
    }

    /**
     * Разговор, который ведёт открытый вопрос: что бот уточнял и что студент
     * уже сказал ({@see PayChoiceOptions::resolve()}).
     *
     * @return array{target: ?array, candidates: list<array>, texts: list<string>, rejected: list<array>}
     */
    private function payContext(?SupportAiReplyEvent $open): array
    {
        $meta = $open?->meta ?? [];

        return [
            'target' => is_array($meta['pay_target'] ?? null) ? $meta['pay_target'] : null,
            'candidates' => array_values(array_filter((array) ($meta['pay_candidates'] ?? []), 'is_array')),
            'texts' => array_values(array_filter((array) ($meta['pay_texts'] ?? []), 'is_string')),
            'rejected' => array_values(array_filter((array) ($meta['pay_rejected'] ?? []), 'is_array')),
        ];
    }

    private function closePayClarify(?SupportAiReplyEvent $open, TelegramSupportMessage $incoming, string $outcome): void
    {
        $open?->forceFill(['meta' => [
            ...$open->meta,
            'closed_at' => now()->toIso8601String(),
            'answer_message_id' => $incoming->id,
            'outcome' => $outcome,
        ]])->save();
    }

    /**
     * Открытый вопрос «что оплатить» в этом чате: моложе окна, не закрыт, и
     * после него человек в чат не писал (тогда студент отвечает человеку).
     */
    private function openPayClarify(TelegramSupportMessage $incoming): ?SupportAiReplyEvent
    {
        $event = $this->payClarifyEvents($incoming, self::PAY_CLARIFY_WINDOW_HOURS)
            ->first(fn (SupportAiReplyEvent $e) => ($e->meta['fact_type'] ?? null) === 'pay_clarify' && empty($e->meta['closed_at']));

        if ($event === null) {
            return null;
        }

        $humanAfter = TelegramSupportMessage::query()
            ->where('telegram_chat_id', $incoming->telegram_chat_id)
            ->where('direction', 'outgoing')
            ->where('id', '>', $event->telegram_support_message_id)
            ->where(fn ($q) => $q->whereNull('responder_type')->orWhere('responder_type', '!=', 'ai'))
            ->exists();

        return $humanAfter ? null : $event;
    }

    /**
     * Вопросы «что оплатить» в этом чате за последние $hours, новые первыми.
     *
     * @return Collection<int, SupportAiReplyEvent>
     */
    private function payClarifyEvents(TelegramSupportMessage $incoming, int $hours): Collection
    {
        return SupportAiReplyEvent::query()
            ->where('event_type', self::EVENT_SENT)
            ->where('created_at', '>=', now()->subHours($hours))
            ->whereIn('telegram_support_message_id', TelegramSupportMessage::query()
                ->select('id')
                ->where('telegram_chat_id', $incoming->telegram_chat_id)
                ->where('direction', 'outgoing'))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->filter(fn (SupportAiReplyEvent $e) => in_array($e->meta['fact_type'] ?? null, ['pay_clarify', 'pay_choice_link'], true))
            ->values();
    }

    /**
     * @param  array{course_id: int, group_id: ?int, block: int}  $option
     * @return array{status: string, category: ?string}
     */
    private function sendPayChoiceLink(
        TelegramSupportMessage $incoming,
        ?User $user,
        ?TelegramSupportContact $contact,
        string $category,
        string $text,
        array $option,
        bool $problem,
        bool $answering = false,
    ): array {
        $link = $this->payChoices->link($option, $user, $contact);

        if ($link === null) {
            return $this->hintComplex($incoming, $user, $category, $text, false, null,
                '🧭 Студент хочет оплатить, но активного тарифа на этот блок нет. Ответьте сами.', standalone: true);
        }

        $price = number_format($link['amount'], 0, ',', ' ');
        $what = $link['group'] !== null ? "группы «{$link['group']->name}»" : "курса «{$link['course']->title}»";
        $block = $link['block'] === PayChoiceOptions::FULL ? 'всего курса' : "блока {$link['block']}";
        $draft = "Ссылка на оплату {$block} {$what} — {$price} ₽: {$link['url']}"
            ."\n\nПосле оплаты доступ откроется автоматически."
            .($link['block'] !== PayChoiceOptions::FULL ? ' Нужен другой блок — напишите его номер.' : '')
            .($problem ? "\n\nЕсли оплата снова не пройдёт, пришлите, пожалуйста, снимок экрана — подключим куратора." : '');

        // Ответ на наш вопрос: человек после него не писал (openPayClarify).
        if (! $answering && $this->recentHumanOutgoingInChat($incoming)) {
            return $this->hintComplex($incoming, $user, $category, $text, false, null,
                "🧭 Готовая ссылка на оплату ({$block} {$what}, {$price} ₽): {$link['url']}", standalone: true);
        }

        if (! TelegramSendGuard::claimKey('pay-choice-link:'.$incoming->telegram_chat_id.':'.$link['tariff']->id, 3600)) {
            return ['status' => 'skip', 'category' => $category];
        }

        return $this->sendAuto($incoming, $user, $category, $draft, 'facts', [
            'fact_type' => 'pay_choice_link',
            'tariff_id' => $link['tariff']->id,
            'group_id' => $link['group']?->id,
            'block' => $link['block'],
        ]);
    }

    private function payProblemHint(TelegramSupportMessage $incoming, ?User $user, string $category, string $text): void
    {
        $this->hintComplex($incoming, $user, $category, $text, false, null,
            '🧾 Проблема с оплатой: студенту бот даёт прямую ссылку на чекаут в обход кабинета. Проверьте, что именно не проходит.',
            standalone: true);
    }

    /** Свежие входящие этого чата (без текущего), новые первыми — контекст переписки. */
    private function recentIncomingTexts(TelegramSupportMessage $incoming): array
    {
        return TelegramSupportMessage::query()
            ->where('telegram_chat_id', $incoming->telegram_chat_id)
            ->where('direction', 'incoming')
            ->where('sent_at', '>=', now()->subHours(48))
            ->where('id', '!=', $incoming->id)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(15)
            ->pluck('text')
            ->all();
    }

    /** Контакт лички, ещё ни к кому не привязанный и с чатом — ссылку подпишем на него. */
    private function unlinkedContact(TelegramSupportMessage $incoming): ?TelegramSupportContact
    {
        $contact = $incoming->contact()->with('chat')->first();

        return $contact !== null && $contact->linked_user_id === null && $contact->chat !== null ? $contact : null;
    }

    /** «суббота 11:00» по ближайшему будущему занятию группы; нет занятий — пусто. */
    private function groupSlotLabel(Group $group): string
    {
        $next = $group->schedules()->where('start', '>=', now())->orderBy('start')->first();

        return $next?->start ? $next->start->locale('ru')->isoFormat('dddd HH:mm') : '';
    }

    /** Свежее исходящее в чате, написанное человеком (не ботом). */
    private function recentHumanOutgoingInChat(TelegramSupportMessage $incoming): bool
    {
        // Человек «уже отвечает» — только живой разговор, а не любое исходящее
        // за cooldown ack'а: письмо школы трёхчасовой давности о другом не
        // повод молчать на «запишите меня» (21-10-2026).
        return TelegramSupportMessage::query()
            ->where('telegram_chat_id', $incoming->telegram_chat_id)
            ->where('direction', 'outgoing')
            ->where('sent_at', '>=', now()->subMinutes(self::ENROLL_HUMAN_WINDOW_MINUTES))
            ->where(fn ($q) => $q->whereNull('responder_type')->orWhere('responder_type', '!=', 'ai'))
            ->exists();
    }

    /**
     * Отчёт об оплате («я оплатила», «перевела вам деньги») — в отличие от
     * вопроса про оплату («как оплатить», «сколько стоит») шаблонную
     * автоотправку гасит: см. {@see self::MONEY_REPORT_PATTERN}.
     */
    private function moneyReport(string $text): bool
    {
        return preg_match(self::MONEY_REPORT_PATTERN, $text) === 1;
    }

    /**
     * H5452: намерение пробного занятия («хочу на пробное», «запишитесь на
     * группу») — 🔥 на подсказке, тот же маркер в дайджесте 09:00.
     */
    private function hasTrialIntent(string $text): bool
    {
        $normalized = mb_strtolower($text);

        if (preg_match(self::TRIAL_INTENT_PATTERN, $normalized) === 1) {
            return true;
        }

        // «Группы» + «как/когда попасть» — второй сигнал пробного из замера
        // 24-09-2026 («что нужно, чтобы на пробное прийти» без слова «пробное»).
        return str_contains($normalized, 'групп') && str_contains($normalized, 'попасть');
    }

    /**
     * H5452: причина подавить подсказку для этого сообщения или null.
     *
     * Два источника шума, оба за конфигом («фильтр может быть ON по умолчанию,
     * но за конфигом»): сервисные чаты (Telegram-системный аккаунт 777000 и
     * сослужебные диалоги) и известные префиксы инфра-алертов — «система
     * пишет сама себе», а классификатор хинтит куратору. Фильтр стоит только
     * на ХИНТ; ack/автоответы не тронуты: у сервисных чатов нет linked-юзера,
     * и их инвариант «не отвечаем» зафиксирован тестом.
     */
    private function hintNoiseReason(TelegramSupportMessage $incoming, string $text): ?string
    {
        $chatIds = config('support.hints.suppressed_chat_ids', []);
        if (is_array($chatIds) && in_array((int) $incoming->telegram_chat_id, array_map('intval', $chatIds), true)) {
            return 'service_chat';
        }

        $prefixes = config('support.hints.suppressed_prefixes', []);
        if (is_array($prefixes)) {
            foreach ($prefixes as $prefix) {
                $prefix = (string) $prefix;

                if ($prefix !== '' && mb_strpos($text, $prefix) === 0) {
                    return 'infra_prefix';
                }
            }
        }

        return null;
    }

    /** H5452: подавление остаётся событием с причиной — молчаливого нет. */
    private function recordHintSuppressed(TelegramSupportMessage $incoming, string $reason): void
    {
        SupportAiReplyEvent::firstOrCreate(
            [
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_HINT_SUPPRESSED,
            ],
            [
                'meta' => [
                    'via' => self::VIA,
                    'reason' => $reason,
                    'telegram_chat_id' => (int) $incoming->telegram_chat_id,
                ],
            ],
        );
    }

    private function dedupEnabled(): bool
    {
        return (bool) config('support.hints.dedup_enabled', true);
    }

    /**
     * H5452: последний dm_hinted в чате, не погашенный человеческим ответом
     * (ни одного human-исходящего в чате после него), или null. Снимает
     * блокировку ровно то, что гасит и ack — любое human-исходящее; исходящее
     * бота (ack/FAQ/LLM) погасить подсказку не может.
     */
    private function openHintInChat(TelegramSupportMessage $incoming): ?SupportAiReplyEvent
    {
        $chatId = (int) $incoming->telegram_chat_id;

        $messageIds = TelegramSupportMessage::query()
            ->where('telegram_chat_id', $chatId)
            ->pluck('id');

        if ($messageIds->isEmpty()) {
            return null;
        }

        $event = SupportAiReplyEvent::query()
            ->where('event_type', self::EVENT_HINTED)
            ->whereIn('telegram_support_message_id', $messageIds)
            ->orderByDesc('id')
            ->first();

        if ($event === null) {
            return null;
        }

        $humanAnswered = TelegramSupportMessage::query()
            ->where('telegram_chat_id', $chatId)
            ->where('direction', 'outgoing')
            ->where('sent_at', '>=', $event->created_at)
            ->where(fn ($q) => $q
                ->where('responder_type', 'human')
                ->orWhere(fn ($qq) => $qq->whereNull('responder_type')->where('role', 'human')))
            ->exists();

        return $humanAnswered ? null : $event;
    }

    /**
     * H5452: сообщение серии не создаёт второй хинт — в мете открытого хинта
     * растёт счётчик серии и запоминается последнее сообщение; 🔥 прилипает.
     */
    private function appendToOpenHint(SupportAiReplyEvent $openHint, TelegramSupportMessage $incoming, bool $fire): void
    {
        $meta = is_array($openHint->meta) ? $openHint->meta : [];
        $meta['series_count'] = (int) ($meta['series_count'] ?? 1) + 1;
        $meta['series_last_message_id'] = (int) $incoming->telegram_message_id;
        $meta['series_last_at'] = now()->toIso8601String();

        if ($fire) {
            $meta['fire'] = true;
        }

        $openHint->meta = $meta;
        $openHint->save();
    }

    /**
     * Порог retrieval'а для LLM-ветки. Отдельный ключ конфига (не
     * shadow_min_score): теневая калибровка B5 выводилась ПОКАТЕГОРИЙНО, а
     * эта ветка по категории не ходит; дефолт равен глобальному floor'у.
     */
    private function llmScoreFloor(): float
    {
        return (float) config('support.llm_replies.min_score', 8.0);
    }

    private function recordLlmRefused(TelegramSupportMessage $incoming, User $user, string $reason, ?float $score = null): void
    {
        SupportAiReplyEvent::firstOrCreate(
            [
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_LLM_REFUSED,
            ],
            [
                'meta' => [
                    'via' => self::VIA,
                    'reason' => $reason,
                    'score' => $score === null ? null : round($score, 4),
                    'user_id' => $user->id,
                    'question_hash' => hash('sha256', mb_strtolower(trim($incoming->text ?? ''))),
                ],
            ],
        );
    }

    /**
     * @param  array{draft: string, model: ?string, usage: ?array{prompt_tokens: int, completion_tokens: int}, chunk_ids: list<string>}  $composed
     */
    private function recordLlmShadowWouldSend(
        TelegramSupportMessage $incoming,
        User $user,
        string $text,
        array $composed,
        float $score,
    ): void {
        if (! (bool) config('features.support_dm_auto_reply_shadow', false)) {
            return;
        }

        SupportAiReplyEvent::firstOrCreate(
            [
                'telegram_support_message_id' => $incoming->id,
                'event_type' => self::EVENT_LLM_SHADOW_WOULD_SEND,
            ],
            [
                'meta' => [
                    'via' => self::VIA,
                    'prompt_version' => self::LLM_PROMPT_VERSION,
                    'model' => $composed['model'],
                    'usage' => $composed['usage'],
                    'faq_chunk_ids' => $composed['chunk_ids'],
                    'score' => round($score, 4),
                    'draft' => $composed['draft'],
                    'user_id' => $user->id,
                    'telegram_chat_id' => (int) $incoming->telegram_chat_id,
                    'question_hash' => hash('sha256', mb_strtolower(trim($text))),
                ],
            ],
        );
    }

    private function alreadyHandled(TelegramSupportMessage $incoming): bool
    {
        $msgId = (int) $incoming->telegram_message_id;

        return TelegramSupportMessage::query()
            ->where('telegram_chat_id', $incoming->telegram_chat_id)
            ->where('direction', 'outgoing')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->contains(function (TelegramSupportMessage $outgoing) use ($msgId): bool {
                $payload = $outgoing->raw_payload ?? [];

                return ($payload['via'] ?? null) === self::VIA
                    && (int) ($payload['reply_to_msg_id'] ?? 0) === $msgId;
            });
    }
}
