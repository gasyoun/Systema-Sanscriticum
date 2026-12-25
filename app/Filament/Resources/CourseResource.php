<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CourseResource\Pages;
use App\Models\Category;
use App\Models\Course;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Services\ProgrammeShellGraph;
use App\Services\Schedule\FullSchedulePost;
use App\Services\Schedule\SchedulePostSender;
use App\Support\RoleGate;
use App\Support\Roles;
use App\Support\VideoEmbed;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use FilamentTiptapEditor\TiptapEditor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class CourseResource extends Resource
{
    protected static ?string $model = Course::class;

    public static function canViewAny(): bool
    {
        // Рулинг MG 07-09-2026: куратору (manager) нужен просмотр карточек
        // (датировка /online по подтверждениям преподавателей). Редактирование
        // остаётся у админа/препода своей дисциплины — canEdit не расширен.
        return RoleGate::any(Roles::ADMIN, Roles::TEACHER, Roles::MANAGER);
    }

    public static function canCreate(): bool
    {
        // Учитель не создаёт курсы — только админ.
        return RoleGate::adminOnly();
    }

    public static function canEdit($record): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }
        if ($user->isAdminLike()) {
            return true;
        }

        // Учитель может редактировать курс, где он основной ИЛИ со-препод. Без
        // teacher_id — никаких прав (isTaughtBy(null) === false).
        return $user->isTeacher()
            && $record->isTaughtBy($user->teacher_id);
    }

    public static function canDelete($record): bool
    {
        return RoleGate::adminOnly();
    }

    public static function canDeleteAny(): bool
    {
        return RoleGate::adminOnly();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        $user = auth()->user();
        if ($user && $user->isTeacher()) {
            // Курсы препода: основной ИЛИ со-препод. Без teacher_id — ничего
            // (scopeForTeacher(null) → whereRaw('1=0')).
            $query->forTeacher($user->teacher_id);
        }

        return $query;
    }

    protected static ?string $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationGroup = 'Обучение';

    protected static ?string $navigationLabel = 'Курсы';

    protected static ?string $pluralModelLabel = 'Курсы';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                // ==========================================
                // БЛОК: ИНФОРМАЦИЯ О КУРСЕ
                // ==========================================
                Forms\Components\Section::make('Информация о курсе')
                    ->schema([
                        // БЛОК 1: Название и Slug
                        Forms\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\TextInput::make('title')
                                    ->required()
                                    ->label('Название курса')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (string $operation, $state, Forms\Set $set) => $operation === 'create' ? $set('slug', Str::slug($state)) : null
                                    ),

                                Forms\Components\TextInput::make('slug')
                                    ->required()
                                    ->unique(ignoreRecord: true)
                                    ->label('URL-адрес (slug)')
                                    ->helperText('Короткий канон: кабинет /c/{slug}/u/{id}, витрина /k/{slug}. Пример: hindi-2_sb1300-2026. При смене старый slug сохраняется как 301-алиас.'),

                                Forms\Components\TextInput::make('course_family')
                                    ->label('Семья потоков')
                                    ->maxLength(190)
                                    ->placeholder('kasmirskii-sivaizm')
                                    ->helperText('Заполняется автоматически по названию (команда courses:backfill-families); ручное значение всегда побеждает. Курсы с одинаковым значением встают в одну таблицу «Потоки курса». Пусто — курс вне семьи.')
                                    // Семью ставит администратор: публичный статус-блок
                                    // лендинга выбирает группу по course_family.
                                    ->visible(fn (): bool => RoleGate::adminOnly())
                                    ->dehydrated(fn (): bool => RoleGate::adminOnly()),
                            ]),

                        // БЛОК 2: Описание
                        TiptapEditor::make('description')
                            ->label('Описание')
                            ->profile('simple')
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('video_announce_url')
                            ->label('Видео-анонс курса')
                            ->url()
                            ->maxLength(1024)
                            ->placeholder('https://www.youtube.com/watch?v=... или https://rutube.ru/video/... или https://vk.com/video...')
                            ->helperText('Ссылка на YouTube, RuTube или VK video. Показывается в hero-блоке продающей страницы вместо обложки. Пусто — показывается обложка курса.')
                            ->rule(
                                fn () => function (string $attribute, $value, Closure $fail): void {
                                    if ($value && ! VideoEmbed::embed($value)) {
                                        $fail('Ссылка не распознана как YouTube, RuTube или VK video.');
                                    }
                                }
                            )
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('chat_url')
                            ->label('Ссылка на чат курса')
                            ->url()
                            ->maxLength(500)
                            ->placeholder('https://vk.me/join/... или https://t.me/...')
                            ->helperText('Универсальная ссылка на чат курса (VK, Telegram, Discord). Если пусто — кнопка в кабинете студента не показывается.')
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('zoom_link')
                            ->label('Zoom-ссылка курса (единая)')
                            ->url()
                            ->maxLength(1024)
                            ->placeholder('https://us02web.zoom.us/j/000000000?pwd=...')
                            ->prefixIcon('heroicon-m-video-camera')
                            ->helperText('Постоянная ссылка на конференцию курса (создаётся вручную на zoom.us). Генератор расписания подставит её в каждое занятие; meeting_id для учёта посещаемости извлекается автоматически.')
                            ->columnSpanFull(),

                        // БЛОК 3: Статистика
                        Forms\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\TextInput::make('lessons_count')
                                    ->numeric()
                                    ->label('Количество уроков')
                                    ->placeholder('Например: 12')
                                    ->default(12),

                                Forms\Components\TextInput::make('hours_count')
                                    ->numeric()
                                    ->label('Академических часов')
                                    ->placeholder('Например: 24')
                                    ->default(24),
                            ]),

                        // БЛОК 4: Доступ и Видимость
                        // Только админ — учитель не должен раздавать доступ группам.
                        Forms\Components\Select::make('groups')
                            ->multiple()
                            ->relationship('groups', 'name')
                            ->preload()
                            ->searchable()
                            ->label('Доступ для групп')
                            ->helperText('Студенты из выбранных групп увидят этот курс у себя в кабинете.')
                            ->columnSpanFull()
                            ->visible(fn () => RoleGate::adminOnly())
                            ->dehydrated(fn () => RoleGate::adminOnly()),

                        // --- ИЗМЕНЕНИЕ ЗДЕСЬ: Объединили два свитча в сетку ---
                        Forms\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\Toggle::make('is_visible')
                                    ->label('Показывать на сайте')
                                    ->default(true)
                                    ->onColor('success')
                                    ->offColor('danger'),

                                Forms\Components\Toggle::make('is_elective')
                                    ->label('Это факультатив')
                                    ->helperText('Курс участвует в программе лояльности (скидки за объем)')
                                    ->default(false)
                                    ->onColor('warning'), // Золотой цвет для выделения

                                // Архивация закрывает кабинет даже оплатившим.
                                // Учитель правит содержание курса, доступ
                                // студентам переключает только админ.
                                Forms\Components\Toggle::make('is_active')
                                    ->label('Доступен студентам в ЛК')
                                    ->helperText('Если выключить — курс исчезнет из личных кабинетов студентов, даже если они его купили. Используйте для архивации.')
                                    ->default(true)
                                    ->onColor('success')
                                    ->inline(false)
                                    ->visible(fn () => RoleGate::adminOnly())
                                    ->dehydrated(fn () => RoleGate::adminOnly()),

                                Forms\Components\Toggle::make('guest_visit_enabled')
                                    ->label('Разовое бесплатное посещение')
                                    ->helperText('Студент с другого курса может один раз занять место на живом занятии этого курса. Курс появится у него в блоке «Бесплатное знакомство» в кабинете.')
                                    ->default(false)
                                    ->onColor('success')
                                    ->inline(false)
                                    // Гостевое место — доступ, а не контент курса. Учитель его не открывает.
                                    ->visible(fn () => RoleGate::adminOnly())
                                    ->dehydrated(fn () => RoleGate::adminOnly()),

                                Forms\Components\Toggle::make('is_completed')
                                    ->label('Курс завершён (продаём записи)')
                                    ->helperText('Поток закончился, записи опубликованы, повторного набора нет. Вместе с тарифом-записью и включённым флагом course_recordings_sales переключает лендинг с «Записаться» на «Купить запись».')
                                    ->default(false)
                                    ->onColor('warning')
                                    ->inline(false),

                                Forms\Components\Toggle::make('never_repeat')
                                    ->label('Живой повтор не планируется')
                                    ->helperText('Известно заранее: живой поток больше не набираем. Куратор говорит «повтора не будет, есть запись» — не «уточню».')
                                    ->default(false)
                                    ->onColor('danger')
                                    ->inline(false),
                            ]),

                        // Новизна для анонсов «только новые курсы» (MG 31-08-2026):
                        // no_repeat дублирует never_repeat для витрины; при выборе
                        // no_repeat флаг never_repeat проставляется автоматически.
                        Forms\Components\Select::make('novelty')
                            ->label('Новизна (для анонсов)')
                            ->options(Course::NOVELTIES)
                            ->default('usual')
                            ->helperText('«Впервые» / «Возвращается» попадают в анонсы новых курсов; «Повтора не будет» — нет (проставляет «Живой повтор не планируется»).')
                            ->afterStateUpdated(function (string $state, Forms\Set $set): void {
                                if ($state === 'no_repeat') {
                                    $set('never_repeat', true);
                                }
                            }),

                        // БЛОК: КАТЕГОРИИ И ФОРМАТ
                        Forms\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\Select::make('categories')
                                    ->label('Категории')
                                    ->multiple()
                                    ->relationship('categories', 'name')
                                    ->preload()
                                    ->searchable()
                                    ->createOptionForm(fn (): ?array => RoleGate::adminOnly() ? [
                                        // Создание категории прямо из формы курса — быстрый сценарий
                                        Forms\Components\TextInput::make('name')
                                            ->required()
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('slug', Str::slug($state))
                                            ),
                                        Forms\Components\TextInput::make('slug')
                                            ->required()
                                            ->unique('categories', 'slug'),
                                        Forms\Components\TextInput::make('icon')
                                            ->placeholder('fa-om'),
                                        Forms\Components\ColorPicker::make('color'),
                                    ] : null)
                                    ->createOptionUsing(function (array $data): int {
                                        abort_unless(RoleGate::adminOnly(), 403);

                                        $category = new Category;
                                        $category->fill($data);
                                        $category->save();

                                        return (int) $category->getKey();
                                    })
                                    ->helperText('Курс может относиться к нескольким категориям (Философия, Лингвистика и т.д.)')
                                    ->columnSpanFull(),

                                Forms\Components\Radio::make('format')
                                    ->label('Формат курса')
                                    ->options(Course::FORMAT_LABELS)
                                    ->default('recorded')
                                    ->required()
                                    ->inline(false)
                                    // «Идёт набор / донабор» — живой курс, который ещё можно купить:
                                    // жёлтый бейдж на карточке, своя секция и чип-фильтр каталога.
                                    ->helperText('«Идёт набор / донабор» — живой курс, ещё продаётся. До первого занятия бейдж «Идет набор», после — «Продолжается донабор» (выводится из расписания). Переключать на «Идёт сейчас» на старте не нужно; в «В записи» — когда занятия кончились.')
                                    ->columnSpanFull(),

                                Forms\Components\Select::make('level')
                                    ->label('Уровень')
                                    ->options(Course::LEVELS)
                                    ->placeholder('Не задан')
                                    ->helperText('«С нуля» / «Продолжающим» / «Продвинутый» — бейдж на карточке и фильтр каталога. Пусто — бейджа нет и курс не участвует в фильтре по уровню.')
                                    ->nullable()
                                    ->columnSpanFull(),

                                Forms\Components\Select::make('predecessor_course_id')
                                    ->label('Начало программы (предшественник)')
                                    ->relationship(
                                        'predecessor',
                                        'title',
                                        fn ($query) => $query->orderBy('title'),
                                        ignoreRecord: true,
                                    )
                                    ->searchable()
                                    ->preload()
                                    ->nullable()
                                    ->helperText('Если этот поток — продолжение, укажите курс с более ранними занятиями. Цепочка строится по одному предшественнику на поток (гр. 5 → гр. 3 → гр. 2). Цикл (A→B→A) сохранить нельзя. Баннер в кабинете — одно звено; плейлист читает всю цепочку.')
                                    ->rule(function (?Course $record): Closure {
                                        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                            if ($value === null || $value === '' || $record === null) {
                                                return;
                                            }
                                            if (app(ProgrammeShellGraph::class)->wouldCycle((int) $record->id, (int) $value)) {
                                                $fail('Цепочка курсов не может содержать цикл (A→B→A). Выберите другого предшественника.');
                                            }
                                        };
                                    })
                                    // Цепочку программы ставит куратор: баннер кабинета
                                    // печатает название предшественника, в том числе скрытого.
                                    ->visible(fn (): bool => RoleGate::adminOnly())
                                    ->dehydrated(fn (): bool => RoleGate::adminOnly())
                                    ->columnSpanFull(),

                                Forms\Components\TextInput::make('continues_from_lesson')
                                    ->label('С какого занятия этот поток')
                                    ->numeric()
                                    ->minValue(2)
                                    ->maxValue(999)
                                    ->nullable()
                                    ->helperText('Например 13 — «записи с 13-го занятия». Пусто — попробуем вывести из заголовка первого урока.')
                                    ->visible(fn (): bool => RoleGate::adminOnly())
                                    ->dehydrated(fn (): bool => RoleGate::adminOnly())
                                    ->columnSpanFull(),
                            ]),
                    ]),

                // ==========================================
                // БЛОК: ПРОДАЮЩАЯ СТРАНИЦА (ЛЕНДИНГ)
                // ==========================================
                Forms\Components\Section::make('🛒 Продающая страница')
                    ->description('Дополнительные блоки публичной страницы курса. Пустые поля — соответствующий блок просто не показывается.')
                    ->schema([
                        Forms\Components\TagsInput::make('audience')
                            ->label('Для кого этот курс')
                            ->helperText('Каждый пункт — отдельный тег (Enter). Пусто — блок скрыт.')
                            ->placeholder('Добавить пункт')
                            ->columnSpanFull(),

                        Forms\Components\TagsInput::make('outcomes')
                            ->label('Чему научатся')
                            ->helperText('Результаты обучения. Каждый пункт — отдельный тег (Enter).')
                            ->placeholder('Добавить пункт')
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('tech_requirements')
                            ->label('Технические требования (переопределение)')
                            ->helperText('Пусто — показывается общий текст по умолчанию.')
                            ->rows(3)
                            ->columnSpanFull(),

                        Forms\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\TextInput::make('meta_title')
                                    ->label('SEO: заголовок (title)')
                                    ->helperText('Пусто — берётся название курса.')
                                    ->maxLength(255),

                                Forms\Components\TextInput::make('meta_description')
                                    ->label('SEO: описание (meta description)')
                                    ->helperText('Пусто — берётся усечённое описание курса.')
                                    ->maxLength(255),
                            ]),

                        Forms\Components\TextInput::make('cta_subject')
                            ->label('Тема для финального CTA (винительный падеж)')
                            ->helperText('Например «философию», «хинди», «календарь». Пусто — используется «Готовы начать?».')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ])
                    ->collapsible()
                    ->collapsed(),

                // Цены брони и пробного, как тарифы, ведёт администратор.
                // Секции не оставляем в схеме скрытыми: иначе учитель видит сумму
                // и может сохранить новую цену.
                ...(RoleGate::adminOnly() ? [
                    Forms\Components\Section::make('📌 Предоплата за бронь курса')
                        ->description('Сумма, за которую студент может «забронировать» этот курс. Будет зачтена при последующей оплате тарифа. Кнопка «Забронировать» показывается на витрине только если поле заполнено И глобальный тогл в маркетинг-настройках включён.')
                        ->schema([
                            Forms\Components\TextInput::make('deposit_amount')
                                ->label('Сумма депозита, ₽')
                                ->helperText('Пусто/0 — бронь для этого курса не предлагается, даже если глобально депозиты включены.')
                                ->numeric()
                                ->minValue(0)
                                ->step('0.01')
                                ->suffix('₽'),
                        ])
                        ->collapsible(),

                    Forms\Components\Section::make('🎟 Пробное занятие')
                        ->description('Платное пробное занятие с витрины: купивший попадает на выбранное занятие из расписания — предстоящее (живьём по Zoom) или прошедшее (его запись). На сохранении курса создаётся урок-заготовка — n8n позже дозальёт в неё запись. Кнопка показывается, если задана цена И выбрано событие. Сумма зачтётся при покупке курса.')
                        ->schema([
                            Forms\Components\TextInput::make('trial_price')
                                ->label('Цена пробного, ₽')
                                ->helperText('Пусто/0 — пробное занятие не продаётся.')
                                ->numeric()
                                ->minValue(0)
                                ->step('0.01')
                                ->suffix('₽'),

                            Forms\Components\Select::make('trial_schedule_id')
                                ->label('Занятие из расписания (живое или запись)')
                                ->helperText('Предстоящее событие — пробное откроет живое занятие (Zoom-ссылка и дата берутся из него). Прошедшее событие — пробное откроет его запись (когда она залита в урок-заготовку). Группа события должна совпадать с той, что присылает n8n.')
                                ->options(fn (?Course $record): array => $record
                                    ? Schedule::query()
                                        ->where('course_id', $record->id)
                                        ->orderByDesc('start')
                                        ->get()
                                        ->mapWithKeys(fn (Schedule $s) => [
                                            $s->id => $s->start->format('d.m.Y H:i').' — '.$s->title
                                                .($s->start->isPast() ? ' (прошло — запись)' : ''),
                                        ])
                                        ->all()
                                    : [])
                                ->searchable()
                                ->preload()
                                ->nullable(),
                        ])
                        ->columns(2)
                        ->collapsible(),
                ] : []),

                // ==========================================
                // БЛОК: ПРЕПОДАВАТЕЛЬ И ЗАРПЛАТА
                // ==========================================
                // canEdit() пускает учителя на свой курс (для правки контента),
                // но teacher_id/salary_type/salary_value — admin-only: иначе
                // учитель сможет переназначить курс или поднять себе ставку.
                Forms\Components\Section::make('Преподаватель и Зарплата')
                    ->visible(fn () => RoleGate::adminOnly())
                    ->schema([
                        Forms\Components\Select::make('teacher_id')
                            ->label('Преподаватель')
                            ->relationship('teacher', 'name')
                            ->searchable()
                            ->preload(),

                        Forms\Components\Select::make('salary_type')
                            ->label('Схема расчета')
                            ->options([
                                'percent' => 'Процент от продаж всего курса (%)',
                                'fix_per_student' => 'Фикс за каждого студента (₽)',
                                'fix_total' => 'Фикс за весь курс (₽)',
                                'percent_per_block' => 'Процент с каждого блока (%)',
                                'fix_per_block' => 'Фикс за каждый блок (₽)', // <--- ИЗМЕНИЛИ ТЕКСТ ЗДЕСЬ
                            ]),

                        Forms\Components\TextInput::make('salary_value')
                            ->label('Ставка (Цифра)')
                            ->numeric()
                            ->helperText('Например: 30 (для 30%) или 5000 (для 5000 руб)'),

                        // Второй (и далее) преподаватель: полный доступ к курсу +
                        // СВОИ условия ЗП. Начисление независимое — каждый от той же
                        // выручки по своей ставке. Хранится в pivot course_teacher
                        // (синхронизируется в CreateCourse/EditCourse).
                        Forms\Components\Repeater::make('co_teachers')
                            ->label('Второй преподаватель (доступ наравне + своя ЗП)')
                            ->dehydrated(false)
                            ->columnSpanFull()
                            ->schema([
                                Forms\Components\Select::make('teacher_id')
                                    ->label('Преподаватель')
                                    ->options(function (Forms\Get $get) {
                                        $primary = $get('../../teacher_id');

                                        return Teacher::query()
                                            ->when($primary, fn ($q) => $q->whereKeyNot($primary))
                                            ->orderBy('name')
                                            ->pluck('name', 'id');
                                    })
                                    ->searchable()
                                    ->required()
                                    ->distinct(),
                                Forms\Components\Select::make('salary_type')
                                    ->label('Схема расчёта')
                                    ->options([
                                        'percent' => 'Процент от продаж всего курса (%)',
                                        'fix_per_student' => 'Фикс за каждого студента (₽)',
                                        'fix_total' => 'Фикс за весь курс (₽)',
                                        'percent_per_block' => 'Процент с каждого блока (%)',
                                        'fix_per_block' => 'Фикс за каждый блок (₽)',
                                    ])
                                    ->required(),
                                Forms\Components\TextInput::make('salary_value')
                                    ->label('Ставка (Цифра)')
                                    ->numeric()
                                    ->helperText('30 (для 30%) или 5000 (₽)'),
                            ])
                            ->columns(3)
                            ->addActionLabel('Добавить преподавателя')
                            ->defaultItems(0),
                    ])->columns(3),

                // ==========================================
                // БЛОК: ТАРИФЫ И ЦЕНЫ
                // ==========================================
                // Тарифы — admin-only: иначе учитель сможет переписать цену
                // своего курса или включить/выключить тарифы.
                // Секцию нельзя оставлять в схеме скрытой: relationship-репитер
                // всё равно кладёт цены, включая выключенные тарифы, в состояние страницы.
                ...(RoleGate::adminOnly() ? [
                    Forms\Components\Section::make('Тарифы и цены')
                        ->schema([
                            Forms\Components\Repeater::make('tariffs')
                                ->relationship('tariffs')
                                ->schema([
                                    Forms\Components\TextInput::make('title')
                                        ->label('Название тарифа (например: Блок 1, Полный курс)')
                                        ->required(),

                                    Forms\Components\Select::make('type')
                                        ->label('Тип доступа')
                                        ->options([
                                            'full' => 'Весь курс целиком',
                                            'block' => 'Отдельный блок',
                                        ])
                                        ->required(),

                                    Forms\Components\TextInput::make('block_number')
                                        ->label('Номер блока')
                                        ->numeric(),

                                    Forms\Components\TextInput::make('price')
                                        ->label('Цена (₽)')
                                        ->numeric()
                                        ->required(),

                                    Forms\Components\TextInput::make('old_price')
                                        ->label('Старая цена (₽)')
                                        ->numeric(),

                                    Forms\Components\Textarea::make('description')
                                        ->label('Описание тарифа')
                                        ->rows(2),

                                    Forms\Components\Toggle::make('is_active')
                                        ->label('Активен')
                                        ->default(true),

                                    Forms\Components\Toggle::make('is_recording')
                                        ->label('Тариф-запись (evergreen)')
                                        ->helperText('Продаёт запись завершённого курса, а не участие в живом потоке.')
                                        ->default(false),
                                ])
                                ->columns(2)
                                ->addActionLabel('Добавить тариф')
                                ->reorderable()
                                ->collapsible(),
                        ]),
                ] : []),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Course $record) => Str::limit(strip_tags($record->description ?? ''), 50))
                    ->label('Название'),

                Tables\Columns\TextColumn::make('groups.name')
                    ->label('Доступен группам')
                    ->badge()
                    ->color('info')
                    ->limitList(2),

                Tables\Columns\TextColumn::make('slug')
                    ->label('Slug')
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                // --- НОВАЯ КОЛОНКА В ТАБЛИЦЕ ---
                Tables\Columns\IconColumn::make('is_elective')
                    ->boolean()
                    ->label('Факультатив'),

                Tables\Columns\IconColumn::make('is_visible')
                    ->boolean()
                    ->label('Показывать на сайте'),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Активен в ЛК')
                    ->boolean()
                    ->sortable(),

                // Гостевые места (01-12-2026): курс открыт для разового
                // бесплатного посещения живого занятия студентом с другого курса.
                Tables\Columns\IconColumn::make('guest_visit_enabled')
                    ->label('Гостям')
                    ->boolean()
                    ->sortable()
                    ->tooltip('Разовое бесплатное посещение: курс виден в кабинете в блоке «Бесплатное знакомство»'),

                // H5134 — сердечки «Избранное» на курсе (сигнал направлений).
                Tables\Columns\TextColumn::make('favorites_count')
                    ->label('♥ Сердца')
                    ->counts('favorites')
                    ->badge()
                    ->color('danger')
                    ->sortable(),
            ])
            ->filters([
                // --- НОВЫЙ ФИЛЬТР ПО ФАКУЛЬТАТИВАМ ---
                Tables\Filters\TernaryFilter::make('is_elective')
                    ->label('Тип курса')
                    ->trueLabel('Только факультативы')
                    ->falseLabel('Только базовые курсы')
                    ->placeholder('Все курсы'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),

                // H4328: полный пост расписания курса в чаты обучения групп
                // (за флагом features.schedule_full_post).
                Tables\Actions\Action::make('post_full_schedule')
                    ->label('Пост расписания в чаты')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('gray')
                    ->visible(function (Course $record): bool {
                        if (! config('features.schedule_full_post', false) || ! RoleGate::adminOnly()) {
                            return false;
                        }

                        return $record->groups()->whereNotNull('telegram_chat_id')->exists()
                            || Schedule::where('course_id', $record->id)->exists();
                    })
                    ->form(fn (Course $record): array => [
                        Forms\Components\Placeholder::make('preview')
                            ->label('Предпросмотр (по группе потока)')
                            ->content(function () use ($record): string {
                                $posts = FullSchedulePost::forCourse($record);
                                if ($posts === []) {
                                    return 'У курса нет занятий — пост не строится.';
                                }

                                return $posts[0]->text();
                            }),
                    ])
                    ->requiresConfirmation()
                    ->modalHeading('Отправить расписание в чаты обучения')
                    ->modalDescription('Пост (обзорное + занятия 1–N) уйдёт в telegram-чат каждой группы курса. Если текст не менялся с прошлой отправки — повторно не уйдёт.')
                    ->action(function (Course $record): void {
                        $result = app(SchedulePostSender::class)->sendForCourse($record);

                        Notification::make()
                            ->title($result['sent'] > 0 ? 'Отправлено' : 'Нечего отправлять')
                            ->body("Постов отправлено: {$result['sent']} (пропущено: {$result['skipped']}).")
                            ->{$result['sent'] > 0 ? 'success' : 'warning'}()
                            ->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            CourseResource\RelationManagers\FaqsRelationManager::class,
            CourseResource\RelationManagers\TestimonialsRelationManager::class,
            CourseResource\RelationManagers\CertificateMilestonesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCourses::route('/'),
            'create' => Pages\CreateCourse::route('/create'),
            'edit' => Pages\EditCourse::route('/{record}/edit'),
        ];
    }

    /**
     * Учитель правит контент своего курса. Предшественника программы и номер
     * первого занятия сохраняет только администратор.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutAdminProgrammeFields(array $data): array
    {
        if (RoleGate::adminOnly()) {
            return $data;
        }

        unset(
            $data['predecessor_course_id'],
            $data['continues_from_lesson'],
        );

        return $data;
    }

    /**
     * Учитель правит контент своего курса. Цену брони, цену пробного и
     * гостевое место сохраняет только администратор.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutAdminCommercialFields(array $data): array
    {
        if (RoleGate::adminOnly()) {
            return $data;
        }

        unset(
            $data['deposit_amount'],
            $data['trial_price'],
            $data['trial_schedule_id'],
            $data['guest_visit_enabled'],
        );

        return $data;
    }

    /**
     * Учитель правит контент своего курса. Семью потоков сохраняет только
     * администратор: по ней публичный статус-блок выбирает группу набора.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutAdminFamilyField(array $data): array
    {
        if (RoleGate::adminOnly()) {
            return $data;
        }

        unset($data['course_family']);

        return $data;
    }

    /**
     * Синхронизировать со-преподавателей курса (pivot course_teacher) из строк
     * репитера формы. Основного препода (course.teacher_id) в pivot не пишем.
     * Вызывается из CreateCourse::afterCreate и EditCourse::afterSave.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function syncCoTeachers(Course $course, array $rows): void
    {
        $pivot = collect($rows)
            ->filter(fn ($r) => ! empty($r['teacher_id']))
            ->reject(fn ($r) => (int) $r['teacher_id'] === (int) $course->teacher_id)
            ->mapWithKeys(fn ($r) => [(int) $r['teacher_id'] => [
                'salary_type' => $r['salary_type'] ?? null,
                'salary_value' => ($r['salary_value'] ?? '') !== '' ? $r['salary_value'] : null,
            ]])
            ->all();

        $course->teachers()->sync($pivot);
    }
}
