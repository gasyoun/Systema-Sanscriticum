<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\SalaryScheme;
use App\Filament\Exports\TeacherSalariesExporter;
use App\Filament\Resources\TeacherPayoutResource;
use App\Filament\Resources\TeacherResource;
use App\Filament\Widgets\TeacherSalariesTotalWidget;
use App\Filament\Widgets\TochkaClosingAvailableWidget;
use App\Mail\TeacherPayoutReportMail;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\MarketingSetting;
use App\Models\MutualSettlement;
use App\Models\SalaryClosedPeriod;
use App\Models\Teacher;
use App\Models\TeacherPayout;
use App\Services\CurrencyRateProvider;
use App\Services\MutualSettlementService;
use App\Services\TeacherPayoutPoster;
use App\Services\TeacherSalaryService;
use App\Support\RoleGate;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;

class TeacherSalaries extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Продажи';

    protected static ?int $navigationSort = 72;

    protected static ?string $navigationLabel = 'Зарплаты';

    protected static ?string $title = 'Зарплаты преподавателей';

    protected static ?string $slug = 'teacher-salaries';

    protected static string $view = 'filament.pages.teacher-salaries';

    /** @var array<string, array<int, array<string, mixed>>>  кэш сводки по периоду */
    private array $summaryCache = [];

    /** @var array<string, array<int, int>>  period => {teacher_id => 1} закрытых */
    private array $closedTeacherCache = [];

    public static function canAccess(): bool
    {
        return RoleGate::seesOwnSalary();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return RoleGate::seesOwnSalary();
    }

    public static function getNavigationLabel(): string
    {
        return RoleGate::accounting() ? 'Зарплаты' : 'Моя зарплата';
    }

    public function getTitle(): string|Htmlable
    {
        return RoleGate::accounting() ? 'Зарплаты преподавателей' : 'Моя зарплата';
    }

    protected function getHeaderWidgets(): array
    {
        return [TochkaClosingAvailableWidget::class, TeacherSalariesTotalWidget::class];
    }

    /**
     * Прокидываем выбранный период в header-виджет (он помечен #[Reactive] $period),
     * чтобы при смене фильтра «Период» виджет пересчитывался.
     *
     * @return array<string, mixed>
     */
    public function getWidgetData(): array
    {
        return ['period' => $this->resolvePeriod()];
    }

    protected function getHeaderActions(): array
    {
        if (! RoleGate::accounting()) {
            return [];
        }

        return [$this->blockPayoutAction(), AccountantGuide::openAction()];
    }

    /**
     * Калькулятор выплаты по блоку/группе:
     *   (база × коэф%) × процент_препода% + допзанятия × коэф%.
     * Преподаватель выбирается в форме; результат сохраняется как TeacherPayout.
     */
    private function blockPayoutAction(): Actions\Action
    {
        return Actions\Action::make('block_payout')
            ->label('Рассчитать выплату по блоку')
            ->icon('heroicon-o-calculator')
            ->color('primary')
            ->modalHeading('Расчёт выплаты по блоку')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Записать выплату')
            ->fillForm(fn (): array => ['coefficient' => 92, 'post_to_finance' => true, 'compare_percent' => $this->referenceTeacherPercent()])
            ->form([
                // Снимок модели ЗП выбранного курса — управляет видимостью полей и формулой.
                Forms\Components\Hidden::make('salary_type')->default('percent'),
                // Валюта выплаты преподавателя (PayPal) — управляет блоком конвертации.
                Forms\Components\Hidden::make('payout_currency'),

                Forms\Components\Select::make('teacher_id')
                    ->label('Преподаватель')
                    ->options(fn () => Teacher::query()->orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, Forms\Set $set): void {
                        $set('course_id', null);
                        $teacher = $state ? Teacher::find($state) : null;
                        // Валюта выплаты преподавателя управляет блоком «Курс PayPal».
                        $set('payout_currency', $teacher?->payout_currency);
                        // Прямые платежи преподавателю по умолчанию все выбраны (зачитываем
                        // целиком; ненужные можно снять). При смене препода — пересобираем.
                        $set('direct_receipt_ids', $teacher
                            ? array_column(app(TeacherSalaryService::class)->availableDirectReceipts($teacher), 'payment_id')
                            : []);
                    }),

                Forms\Components\Select::make('course_id')
                    ->label('Курс')
                    // Курсы препода: где он основной ИЛИ со-препод (pivot course_teacher).
                    ->options(fn (Forms\Get $get) => $get('teacher_id')
                        ? Course::query()->forTeacher((int) $get('teacher_id'))->orderBy('title')->pluck('title', 'id')
                        : [])
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set): void {
                        $course = $state ? Course::find($state) : null;
                        // Эффективные условия ЭТОГО препода на курсе (основной — с
                        // курса, со-препод — из pivot).
                        $terms = $course?->salaryTermsFor($get('teacher_id') ? (int) $get('teacher_id') : null);
                        $type = (string) ($terms['type'] ?? 'percent');
                        $value = $terms['value'] ?? null;
                        $set('salary_type', $type);

                        // Для фикс-моделей salary_value — это ставка в ₽, не процент.
                        if ($this->isFixedModel($type)) {
                            $set('fixed_rate', $value);
                            $set('teacher_percent', null);
                        } else {
                            $set('teacher_percent', $value);
                            $set('fixed_rate', null);
                        }

                        $set('block_number', null);
                        $set('group_id', null);
                        $this->refreshBaseRevenue($get, $set);
                    }),

                Forms\Components\Grid::make(2)->schema([
                    Forms\Components\Select::make('block_number')
                        ->label('Блок')
                        ->options(fn (Forms\Get $get) => $get('course_id')
                            ? CourseBlock::query()
                                ->where('course_id', $get('course_id'))
                                ->orderBy('number')
                                ->get()
                                ->mapWithKeys(fn (CourseBlock $b) => [
                                    $b->number => 'Блок '.$b->number.($b->title ? ' · '.$b->title : ''),
                                ])
                            : [])
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => $this->refreshBaseRevenue($get, $set)),

                    Forms\Components\Select::make('group_id')
                        ->label('Группа')
                        ->options(fn (Forms\Get $get) => $get('course_id')
                            ? Course::find($get('course_id'))?->groups()->orderBy('name')->pluck('name', 'groups.id') ?? []
                            : [])
                        ->searchable()
                        ->placeholder('Все студенты курса')
                        ->live()
                        ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => $this->refreshBaseRevenue($get, $set)),
                ]),

                Forms\Components\Placeholder::make('block_details')
                    ->label('Период блока и вошедшие оплаты')
                    ->content(function (Forms\Get $get) {
                        $courseId = $get('course_id');
                        $blockNumber = $get('block_number');
                        if (! $courseId || ! $blockNumber) {
                            return new HtmlString('<span class="text-sm text-gray-400">Выберите курс и блок…</span>');
                        }

                        $block = CourseBlock::query()
                            ->where('course_id', $courseId)
                            ->where('number', $blockNumber)
                            ->first();
                        $groupId = $get('group_id') ? (int) $get('group_id') : null;
                        $detail = app(TeacherSalaryService::class)
                            ->blockGroupRevenueDetail((int) $courseId, (int) $blockNumber, $groupId, [
                                'teacher_id' => (int) $get('teacher_id'),
                            ]);

                        return view('filament.teacher-salaries.revenue-lines', [
                            'block' => $block,
                            'detail' => $detail,
                        ]);
                    }),

                Forms\Components\Grid::make(3)->schema([
                    // percent-модели: выручка за блок.
                    Forms\Components\TextInput::make('base_revenue')
                        ->label('Сумма за блок (₽)')
                        ->numeric()
                        ->visible(fn (Forms\Get $get) => ! $this->isFixedModel($get('salary_type')))
                        ->required(fn (Forms\Get $get) => ! $this->isFixedModel($get('salary_type')))
                        ->live(onBlur: true)
                        ->helperText('Авто по группе+блоку, можно поправить.'),

                    // фикс-модели: ставка из курса (₽).
                    Forms\Components\TextInput::make('fixed_rate')
                        ->label(fn (Forms\Get $get) => match ($get('salary_type')) {
                            'fix_per_student' => 'Ставка за студента (₽)',
                            'fix_per_block' => 'Ставка за блок (₽)',
                            'fix_total' => 'Ставка за курс (₽)',
                            default => 'Ставка (₽)',
                        })
                        ->numeric()
                        ->visible(fn (Forms\Get $get) => $this->isFixedModel($get('salary_type')))
                        ->required(fn (Forms\Get $get) => $this->isFixedModel($get('salary_type')))
                        ->live(onBlur: true)
                        ->helperText('Из ставки курса.'),

                    // только fix_per_student: число студентов блока/группы.
                    Forms\Components\TextInput::make('student_count')
                        ->label('Студентов')
                        ->numeric()
                        ->visible(fn (Forms\Get $get) => $get('salary_type') === 'fix_per_student')
                        ->required(fn (Forms\Get $get) => $get('salary_type') === 'fix_per_student')
                        ->live(onBlur: true)
                        ->helperText('Авто по блоку+группе, можно поправить.'),

                    Forms\Components\TextInput::make('coefficient')
                        ->label('Коэффициент')
                        ->numeric()
                        ->suffix('%')
                        ->live(onBlur: true)
                        ->helperText('Необязательно. Пусто = 100%. Напр. 92 (минус ~8%).'),

                    Forms\Components\TextInput::make('teacher_percent')
                        ->label('Процент препода')
                        ->numeric()
                        ->suffix('%')
                        ->visible(fn (Forms\Get $get) => ! $this->isFixedModel($get('salary_type')))
                        ->required(fn (Forms\Get $get) => ! $this->isFixedModel($get('salary_type')))
                        ->live(onBlur: true)
                        ->helperText('Из ставки курса.'),

                    // фикс-модели: гипотетический процент для сравнения «фикс vs процент».
                    Forms\Components\TextInput::make('compare_percent')
                        ->label('Сравнить с % от выручки')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->suffix('%')
                        ->visible(fn (Forms\Get $get) => $this->isFixedModel($get('salary_type')))
                        ->live(onBlur: true)
                        ->helperText('Гипотетический процент. По умолчанию из настроек.'),
                ]),

                // Что вышло бы, будь эта фикс-ставка процентом от выручки блока.
                Forms\Components\Placeholder::make('whatif_percent')
                    ->label('Что было бы при проценте')
                    ->visible(fn (Forms\Get $get) => $this->isFixedModel($get('salary_type')))
                    ->content(fn (Forms\Get $get) => $this->whatIfPercentContent($get)),

                Forms\Components\Repeater::make('extras')
                    ->label('Допзанятия')
                    ->schema([
                        Forms\Components\TextInput::make('description')
                            ->label('Описание')
                            ->placeholder('Доп. занятие'),
                        Forms\Components\TextInput::make('count')
                            ->label('Кол-во')
                            ->numeric()
                            ->default(1)
                            ->required(),
                        Forms\Components\TextInput::make('price')
                            ->label('Цена за занятие (₽)')
                            ->numeric()
                            ->required(),
                    ])
                    ->columns(3)
                    ->addActionLabel('Добавить допзанятие')
                    ->live()
                    ->default([]),

                Forms\Components\TextInput::make('surcharge')
                    ->label('Доплата (₽)')
                    ->numeric()
                    ->default(0)
                    ->live(onBlur: true)
                    ->helperText('Фиксированная добавка к итогу, если расчёт не дотягивает до минимума. Идёт сверх формулы (без коэффициента и процента).'),

                Forms\Components\TextInput::make('deduction')
                    ->label('Удержание (₽)')
                    ->numeric()
                    ->default(0)
                    ->live(onBlur: true)
                    ->helperText('Фиксированный вычет из итога (штраф/аванс/корректировка). Вычитается из суммы как есть (без коэффициента и процента).'),

                // === Поздние оплаты прошлых блоков (по всем курсам преподавателя) ===
                Forms\Components\Grid::make(2)
                    ->visible(fn (Forms\Get $get) => filled($get('teacher_id')))
                    ->schema([
                        Forms\Components\Select::make('prior_filter_course')
                            ->label('Фильтр: курс')
                            ->placeholder('Все курсы')
                            ->live()
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('prior_filter_block', null))
                            ->options(function (Forms\Get $get): array {
                                return collect($this->availablePriorBlockItems($get))
                                    ->mapWithKeys(fn (array $i) => [$i['course_id'] => $i['course_title']])
                                    ->all();
                            }),

                        Forms\Components\Select::make('prior_filter_block')
                            ->label('Фильтр: блок')
                            ->placeholder('Все блоки')
                            ->live()
                            ->options(function (Forms\Get $get): array {
                                $courseFilter = $get('prior_filter_course');

                                return collect($this->availablePriorBlockItems($get))
                                    ->when($courseFilter, fn ($c) => $c->where('course_id', (int) $courseFilter))
                                    ->mapWithKeys(fn (array $i) => [$i['block_number'] => 'Блок '.$i['block_number']])
                                    ->all();
                            }),
                    ]),

                Forms\Components\CheckboxList::make('prior_block_keys')
                    ->label('Поздние оплаты прошлых блоков')
                    ->visible(fn (Forms\Get $get) => filled($get('teacher_id')))
                    ->live()
                    ->columns(1)
                    ->bulkToggleable()
                    ->searchable()
                    ->noSearchResultsMessage('Ничего не найдено.')
                    ->searchPrompt('Поиск по студенту / курсу / блоку')
                    ->options(function (Forms\Get $get): array {
                        $courseFilter = $get('prior_filter_course');
                        $blockFilter = $get('prior_filter_block');

                        return collect($this->availablePriorBlockItems($get))
                            ->when($courseFilter, fn ($c) => $c->where('course_id', (int) $courseFilter))
                            ->when($blockFilter !== null && $blockFilter !== '', fn ($c) => $c->where('block_number', (int) $blockFilter))
                            ->mapWithKeys(fn (array $i) => [
                                $i['key'] => $i['course_title'].' · Блок '.$i['block_number'].' · '.$i['user_name']
                                    .' — '.number_format($i['share'], 0, '.', ' ').' ₽ → '
                                    .number_format($i['teacher_amount'], 0, '.', ' ').' ₽',
                            ])->all();
                    })
                    ->helperText('Доли платежей прошлых блоков, ещё не вошедшие ни в одну выплату. '
                        .'Сумма добавится к итогу по ставке своего курса × коэффициент блока. Выбранные сохраняются при смене фильтра.'),

                Forms\Components\Placeholder::make('prior_blocks_preview')
                    ->label('Добавлено с прошлых блоков')
                    ->visible(fn (Forms\Get $get) => $this->priorBlocksTotal($get) > 0)
                    // Эффективная сумма — уже через коэффициент текущего блока (как
                    // основная выручка). При коэф ≠ 100 поясняем, из чего получилось.
                    ->content(function (Forms\Get $get): string {
                        $raw = $this->priorBlocksTotal($get);
                        $coef = $this->normalizeCoef($get('coefficient'));
                        $effective = round($raw * $coef / 100, 2);

                        return '+ '.number_format($effective, 2, '.', ' ').' ₽'
                            .($coef != 100.0
                                ? ' (= '.number_format($raw, 0, '.', ' ').' × '.number_format($coef, 0, '.', ' ').'%)'
                                : '');
                    }),

                // === Прямые платежи преподавателю (зачёт по номиналу в валюте выплаты) ===
                Forms\Components\CheckboxList::make('direct_receipt_ids')
                    ->label('Прямые платежи преподавателю (зачёт)')
                    ->visible(fn (Forms\Get $get) => filled($get('teacher_id')) && ! empty($this->availableDirectReceiptItems($get)))
                    ->live()
                    ->columns(1)
                    ->bulkToggleable()
                    ->options(function (Forms\Get $get): array {
                        return collect($this->availableDirectReceiptItems($get))
                            ->mapWithKeys(fn (array $i) => [
                                $i['payment_id'] => $i['course_title'].' · '.($i['student'] ?? '—').' · '.$i['date']
                                    .' — '.number_format($i['amount'], 2, '.', ' ').' '.TeacherPayout::currencySymbol($i['currency'])
                                    .($i['payer_note'] ? ' ('.$i['payer_note'].')' : ''),
                            ])->all();
                    })
                    ->helperText('Платежи, пришедшие напрямую на личный счёт преподавателя и ещё не зачтённые ни в одной выплате. '
                        .'По умолчанию выбраны все — ненужные снимите. Вычитаются из итога по номиналу в валюте выплаты '
                        .'(через курс). Один платёж дважды не зачтётся.'),

                Forms\Components\Placeholder::make('direct_offset_preview')
                    ->label('Зачёт прямых платежей')
                    ->visible(fn (Forms\Get $get) => $this->directOffsetForeign($get) > 0)
                    ->content(function (Forms\Get $get): string {
                        $eur = $this->directOffsetForeign($get);
                        $sym = TeacherPayout::currencySymbol($get('payout_currency'));
                        $rate = (float) ($get('exchange_rate') ?: 0);

                        return '− '.number_format($eur, 2, '.', ' ').' '.$sym
                            .($rate > 0
                                ? ' (= '.number_format($this->directOffsetRub($get), 0, '.', ' ').' ₽ по курсу '.number_format($rate, 2, '.', ' ').')'
                                : ' — укажите курс на дату, чтобы зачесть');
                    }),

                // === Взаимозачёт преподаватель-ученик (H1730 B5) ===
                // Зафиксированный неизрасходованный акт вычитается из итога ДО
                // создания выплаты — деньги не выходят из школы и не возвращаются,
                // значит НПД не теряется на каждом проходе (ruling MG 27-07-2026).
                Forms\Components\Select::make('mutual_settlement_id')
                    ->label('Взаимозачёт (акт преподаватель-ученик)')
                    ->visible(fn (Forms\Get $get) => ! empty($this->availableSettlementItems($get)))
                    ->live()
                    ->options(function (Forms\Get $get): array {
                        return collect($this->availableSettlementItems($get))
                            ->mapWithKeys(fn (array $s) => [
                                $s['settlement_id'] => 'Акт #'.$s['settlement_id']
                                    .' · '.($s['period_from'] ?? '—').'—'.($s['period_to'] ?? '—')
                                    .($s['block_number'] ? ' · блок '.$s['block_number'] : '')
                                    .' — '.number_format($s['offset_amount'], 2, '.', ' ').' ₽',
                            ])->all();
                    })
                    ->helperText('Зафиксированные акты этого преподавателя, ещё не зачтённые ни в одной выплате. '
                        .'Вычитается из итога как есть, в рублях. Один акт дважды не зачтётся.'),

                Forms\Components\Placeholder::make('settlement_offset_preview')
                    ->label('Зачёт по акту взаимозачёта')
                    ->visible(fn (Forms\Get $get) => $this->settlementOffset($get) > 0)
                    ->content(fn (Forms\Get $get): string => '− '.number_format($this->settlementOffset($get), 2, '.', ' ').' ₽'),

                Forms\Components\Placeholder::make('preview')
                    ->label('Итог к выплате')
                    ->content(function (Forms\Get $get): string {
                        $state = [
                            'salary_type' => $get('salary_type'),
                            'course_id' => $get('course_id'),
                            'base_revenue' => $get('base_revenue'),
                            'teacher_percent' => $get('teacher_percent'),
                            'fixed_rate' => $get('fixed_rate'),
                            'student_count' => $get('student_count'),
                        ];
                        ['base' => $base, 'pct' => $pct] = $this->effectiveBaseAndPct($state);
                        $coef = $this->normalizeCoef($get('coefficient'));
                        $extrasTotal = $this->extrasTotal($get('extras') ?? []);
                        $surcharge = (float) ($get('surcharge') ?: 0);
                        $deduction = (float) ($get('deduction') ?: 0);
                        $priorBlocksTotal = $this->priorBlocksTotal($get);
                        $directOffset = $this->directOffsetRub($get);

                        $grossTotal = TeacherSalaryService::blockPayoutTotal(base: $base, coef: $coef, teacherPct: $pct, extrasTotal: $extrasTotal, surcharge: $surcharge, deduction: $deduction, priorBlocksTotal: $priorBlocksTotal, directOffset: $directOffset);
                        // Взаимозачёт вычитается ПЕРЕД авансом: аванс — деньги, уже
                        // выданные на руки, и зачитывать их сверх того, что реально
                        // остаётся к выплате, нельзя. Без акта $afterSettlement равен
                        // $grossTotal, и ветка аванса считает ровно как считала.
                        $settlementOffset = min($grossTotal, $this->settlementOffset($get));
                        $afterSettlement = max(0, round($grossTotal - $settlementOffset, 2));
                        $advanceOffset = $this->advanceOffsetForTotal($get, $afterSettlement);
                        $total = max(0, round($afterSettlement - $advanceOffset, 2));

                        $formula = $this->formulaText($state, $coef, $extrasTotal, $surcharge, $deduction);
                        if ($priorBlocksTotal > 0) {
                            $formula .= ' + поздние оплаты '.number_format($priorBlocksTotal, 0, '.', ' ').' ₽'
                                .($coef != 100.0 ? ' × '.number_format($coef, 0, '.', ' ').'%' : '');
                        }
                        if ($directOffset > 0) {
                            $formula .= ' − прямые платежи '.number_format($this->directOffsetForeign($get), 2, '.', ' ')
                                .' '.TeacherPayout::currencySymbol($get('payout_currency'))
                                .' ('.number_format($directOffset, 0, '.', ' ').' ₽)';
                        }
                        if ($settlementOffset > 0) {
                            $formula .= ' − взаимозачёт '.number_format($settlementOffset, 0, '.', ' ').' ₽';
                        }
                        if ($advanceOffset > 0) {
                            $formula .= ' − аванс '.number_format($advanceOffset, 0, '.', ' ').' ₽';
                        }

                        return $formula.' = '.number_format($total, 0, '.', ' ').' ₽';
                    }),

                // === Валютная конвертация (PayPal) — только если у преподавателя задана валюта ===
                Forms\Components\DatePicker::make('rate_date')
                    ->label('Курс на дату')
                    ->native(false)
                    ->default(now())
                    ->maxDate(now())
                    ->visible(fn (Forms\Get $get) => ! empty($get('payout_currency')))
                    ->required(fn (Forms\Get $get) => ! empty($get('payout_currency')))
                    ->live()
                    ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => $this->fillExchangeRate($get, $set))
                    ->helperText('Дата, на которую берётся курс. По ней курс подтягивается автоматически.'),

                Forms\Components\TextInput::make('exchange_rate')
                    ->label(fn (Forms\Get $get) => 'Курс PayPal (₽ за 1 '.TeacherPayout::currencySymbol($get('payout_currency')).')')
                    ->numeric()
                    ->visible(fn (Forms\Get $get) => ! empty($get('payout_currency')))
                    ->required(fn (Forms\Get $get) => ! empty($get('payout_currency')))
                    ->live(onBlur: true)
                    ->suffixAction(
                        Forms\Components\Actions\Action::make('fetchRate')
                            ->icon('heroicon-m-arrow-path')
                            ->tooltip('Подтянуть курс на выбранную дату')
                            ->action(fn (Forms\Get $get, Forms\Set $set) => $this->fillExchangeRate($get, $set, notify: true)),
                    )
                    ->helperText('Подтягивается с exchangerate.host на выбранную дату — можно поправить вручную.'),

                Forms\Components\Placeholder::make('foreign_preview')
                    ->label('Сумма в валюте')
                    ->visible(fn (Forms\Get $get) => ! empty($get('payout_currency')))
                    ->content(function (Forms\Get $get): string {
                        $rate = (float) ($get('exchange_rate') ?: 0);
                        if ($rate <= 0) {
                            return '— укажите курс';
                        }
                        $foreign = round($this->currentTotal($get) / $rate, 2);

                        return number_format($foreign, 2, '.', ' ').' '.TeacherPayout::currencySymbol($get('payout_currency'));
                    }),

                Forms\Components\Toggle::make('email_report')
                    ->label('Отправить отчёт преподавателю на почту')
                    ->default(false)
                    ->visible(fn (Forms\Get $get) => ! empty($get('payout_currency')))
                    ->helperText('Прозрачная расшифровка (студенты × ставка = ₽, курс, итог в валюте) уйдёт на email преподавателя.'),

                Forms\Components\Toggle::make('post_to_finance')
                    ->label('Провести в Финансах')
                    ->default(true)
                    ->helperText('Создаст транзакцию-отток в «Финансах» (тип «Выплата ЗП») на этом курсе и блоке.'),
            ])
            ->action(function (array $data): void {
                // Атомарность + сериализация одновременных выплат одному
                // преподавателю: блокировка строки препода не даёт зачесть один
                // прямой платёж (availableDirectReceipts) дважды при гонке двух
                // параллельных submit'ов, а выплата + зачёт аванса + проводка в
                // «Финансы» фиксируются целиком либо откатываются вместе (audit #4).
                DB::transaction(function () use ($data): void {
                    if (! empty($data['teacher_id'])) {
                        Teacher::whereKey((int) $data['teacher_id'])->lockForUpdate()->first();
                    }

                    // H5442 (P0, D13): один расчётный пакет на блок — стабильный
                    // ключ (препод+курс+блок+группа) и unique-индекс. Раньше база
                    // бралась из формы, и двойной submit создавал две выплаты и два
                    // зеркала в «Финансах». Повтор — отказ без записи; повторить
                    // можно только после отмены (удаления) первой выплаты.
                    $settlementKey = config('features.payment_fix_wave1') && ! empty($data['teacher_id'])
                        ? TeacherPayout::blockSettlementKey(
                            (int) $data['teacher_id'],
                            (int) ($data['course_id'] ?? 0),
                            (int) ($data['block_number'] ?? 0),
                            ! empty($data['group_id']) ? (int) $data['group_id'] : null,
                        )
                        : null;
                    if ($settlementKey !== null
                        && ($existing = TeacherPayout::query()->where('settlement_key', $settlementKey)->first()) !== null) {
                        Notification::make()
                            ->title('Этот блок уже выплачен')
                            ->body('Выплата #'.$existing->id.' от '.($existing->paid_at?->format('d.m.Y') ?? '—')
                                .' уже закрывает этот блок у этого преподавателя. Вторая выплата не записана. Поздние оплаты добавляются в выплату следующего блока, разовая доплата — через «Записать выплату».')
                            ->danger()
                            ->send();

                        return;
                    }

                    $course = $data['course_id'] ? Course::find($data['course_id']) : null;
                    $salaryType = (string) ($data['salary_type'] ?? 'percent');
                    $isFixed = $this->isFixedModel($salaryType);

                    ['base' => $base, 'pct' => $pct] = $this->effectiveBaseAndPct($data);
                    $coef = $this->normalizeCoef($data['coefficient'] ?? null);
                    $extras = $data['extras'] ?? [];
                    $extrasTotal = $this->extrasTotal($extras);
                    $surcharge = (float) ($data['surcharge'] ?? 0);
                    $deduction = (float) ($data['deduction'] ?? 0);

                    // Поздние оплаты прошлых блоков (по всем курсам препода): деривим заново
                    // по выбранным ключам, суммируем готовые рубли (% уже применён).
                    $priorItems = $this->selectedPriorBlockItems(
                        $data['teacher_id'] ? (int) $data['teacher_id'] : null,
                        $data['course_id'] ? (int) $data['course_id'] : null,
                        $data['block_number'] ? (int) $data['block_number'] : null,
                        (float) ($data['teacher_percent'] ?? 0),
                        $data['prior_block_keys'] ?? [],
                    );
                    $priorBlocksTotal = round(array_sum(array_column($priorItems, 'teacher_amount')), 2);

                    // Прямые платежи преподавателю (зачёт): деривим выбранные заново из
                    // доступных (не доверяя клиенту), считаем номинал в валюте выплаты и
                    // его рублёвый эквивалент по курсу. Снимок пишем в breakdown — он же
                    // источник «уже зачтено» (settledDirectReceiptIds), поэтому удаление
                    // выплаты автоматически освобождает эти платежи.
                    $teacherForReceipts = $data['teacher_id'] ? Teacher::find($data['teacher_id']) : null;
                    $selectedReceiptIds = array_flip(array_map('intval', $data['direct_receipt_ids'] ?? []));
                    $directLines = $teacherForReceipts
                        ? array_values(array_filter(
                            app(TeacherSalaryService::class)->availableDirectReceipts($teacherForReceipts),
                            fn (array $i) => isset($selectedReceiptIds[$i['payment_id']]),
                        ))
                        : [];
                    $directOffsetForeign = round(array_sum(array_column($directLines, 'amount')), 2);
                    $directOffsetRub = round($directOffsetForeign * (float) ($data['exchange_rate'] ?? 0), 2);

                    $grossTotal = TeacherSalaryService::blockPayoutTotal(base: $base, coef: $coef, teacherPct: $pct, extrasTotal: $extrasTotal, surcharge: $surcharge, deduction: $deduction, priorBlocksTotal: $priorBlocksTotal, directOffset: $directOffsetRub);

                    // Взаимозачёт преподаватель-ученик (H1730 B5): выбранный акт
                    // деривим ЗАНОВО из доступных, не доверяя клиенту, — иначе
                    // подменённым id можно было бы зачесть чужой или уже
                    // израсходованный акт.
                    $teacherForSettlement = $data['teacher_id'] ? Teacher::find($data['teacher_id']) : null;
                    $settlementId = ($data['mutual_settlement_id'] ?? null) ? (int) $data['mutual_settlement_id'] : null;
                    $settlementItem = ($teacherForSettlement && $settlementId)
                        ? collect(app(MutualSettlementService::class)->availableForTeacher($teacherForSettlement))
                            ->firstWhere('settlement_id', $settlementId)
                        : null;
                    $settlementOffset = $settlementItem ? min($grossTotal, round((float) $settlementItem['offset_amount'], 2)) : 0.0;
                    $afterSettlement = max(0, round($grossTotal - $settlementOffset, 2));

                    $teacherForAdvances = $data['teacher_id'] ? Teacher::find($data['teacher_id']) : null;
                    $advanceOffset = $teacherForAdvances
                        ? min($afterSettlement, round(array_sum(array_column(app(TeacherSalaryService::class)->outstandingAdvanceItems($teacherForAdvances), 'remaining')), 2))
                        : 0.0;
                    $total = max(0, round($afterSettlement - $advanceOffset, 2));

                    $blockNumber = (int) $data['block_number'];
                    $courseId = (int) $data['course_id'];
                    $period = $this->blockPeriodMonth($courseId, $blockNumber);

                    $groupId = $data['group_id'] ? (int) $data['group_id'] : null;
                    $detail = app(TeacherSalaryService::class)
                        ->blockGroupRevenueDetail($courseId, $blockNumber, $groupId, [
                            'teacher_id' => (int) $data['teacher_id'],
                        ]);

                    $block = CourseBlock::query()
                        ->where('course_id', $courseId)
                        ->where('number', $blockNumber)
                        ->first();

                    $comment = sprintf(
                        'Блок %d%s: %s%s = %s ₽',
                        $blockNumber,
                        $course ? ' · '.$course->title : '',
                        $this->formulaText($data, $coef, $extrasTotal, $surcharge, $deduction),
                        $priorBlocksTotal > 0
                            ? ' + поздние оплаты ('.count($priorItems).' шт.) '.number_format($priorBlocksTotal, 0, '.', ' ').' ₽'
                                .($coef != 100.0 ? ' × '.number_format($coef, 0, '.', ' ').'%' : '')
                            : '',
                        number_format($total, 0, '.', ' '),
                    );

                    if ($directOffsetForeign > 0) {
                        $comment .= sprintf(
                            ' − прямые платежи (%d шт.) %s %s (%s ₽)',
                            count($directLines),
                            number_format($directOffsetForeign, 2, '.', ' '),
                            TeacherPayout::currencySymbol($data['payout_currency'] ?: null),
                            number_format($directOffsetRub, 0, '.', ' '),
                        );
                    }
                    if ($settlementOffset > 0) {
                        $comment .= sprintf(
                            ' − взаимозачёт (акт #%d) %s ₽',
                            $settlementItem['settlement_id'],
                            number_format($settlementOffset, 0, '.', ' '),
                        );
                    }
                    if ($advanceOffset > 0) {
                        $comment .= ' − аванс '.number_format($advanceOffset, 0, '.', ' ').' ₽';
                    }

                    $fixedRate = (float) ($data['fixed_rate'] ?? 0);

                    // Число слушателей блока/группы — для прозрачного отчёта («X студентов»),
                    // независимо от модели ЗП. Для fix_per_student источник правды — ручной ввод.
                    $studentCount = $salaryType === 'fix_per_student'
                        ? (int) ($data['student_count'] ?? 0)
                        : collect($detail['lines'])->pluck('user_id')->unique()->count();

                    // Состав слушателей для письма: платные (платёж > 0) и льготники
                    // (нулевая оплата). Считаем из платежей, независимо от модели ЗП.
                    $paidStudentCount = collect($detail['lines'])->pluck('user_id')->unique()->count();
                    $freeStudentCount = app(TeacherSalaryService::class)
                        ->blockFreeStudentCount($courseId, $blockNumber, $groupId);

                    // Валютная конвертация (PayPal): курс на выбранную дату, сумма в валюте справочная.
                    $currency = $data['payout_currency'] ?: null;
                    $rate = (float) ($data['exchange_rate'] ?? 0);
                    $rateDate = $data['rate_date'] ?? null;
                    $amountForeign = ($currency && $rate > 0) ? round($total / $rate, 2) : null;

                    $payout = Teacher::find($data['teacher_id'])?->payouts()->create([
                        'settlement_key' => $settlementKey,
                        'amount' => $total,
                        'paid_at' => now()->toDateString(),
                        'period_month' => $period,
                        'course_id' => $course?->id,
                        'salary_type' => $salaryType,
                        'salary_value' => $isFixed ? $fixedRate : $pct,
                        'payout_currency' => $amountForeign !== null ? $currency : null,
                        'exchange_rate' => $amountForeign !== null ? $rate : null,
                        'rate_date' => $amountForeign !== null ? $rateDate : null,
                        'amount_foreign' => $amountForeign,
                        'comment' => $comment,
                        'breakdown' => [
                            'course_id' => $course?->id,
                            'block_number' => $blockNumber,
                            'group_id' => $groupId,
                            'block_period' => [
                                'starts_at' => $block?->starts_at?->toDateString(),
                                'ends_at' => $block?->ends_at?->toDateString(),
                            ],
                            'salary_type' => $salaryType,
                            'base_revenue' => $base,
                            'coefficient' => $coef,
                            'teacher_percent' => $pct,
                            'fixed_rate' => $isFixed ? $fixedRate : null,
                            'student_count' => $studentCount,
                            'paid_student_count' => $paidStudentCount,
                            'free_student_count' => $freeStudentCount,
                            'extras' => array_values($extras),
                            'extras_total' => $extrasTotal,
                            'surcharge' => $surcharge,
                            'deduction' => abs($deduction),
                            'total' => $total,
                            'payout_currency' => $amountForeign !== null ? $currency : null,
                            'exchange_rate' => $amountForeign !== null ? $rate : null,
                            'rate_date' => $amountForeign !== null ? $rateDate : null,
                            'amount_foreign' => $amountForeign,
                            // Какие оплаты автоматически вошли в сумму за блок (на момент расчёта).
                            'payments' => $detail['lines'],
                            'payments_total' => $detail['total'],
                            // Поздние оплаты прошлых блоков, добавленные вручную (дедуп на будущее).
                            'prior_blocks_paid' => $priorItems,
                            'prior_blocks_total' => $priorBlocksTotal,
                            // Прямые платежи преподавателю, зачтённые этой выплатой (источник
                            // «уже зачтено» — settledDirectReceiptIds читает именно это).
                            'direct_receipts' => $directLines,
                            'direct_offset_foreign' => $directOffsetForeign,
                            'direct_offset_rub' => $directOffsetRub,
                            // Взаимозачёт преподаватель-ученик: какой акт зачтён и на
                            // какую сумму (аудит — по нему сверяется акт и выплата).
                            'mutual_settlement_id' => $settlementItem['settlement_id'] ?? null,
                            'mutual_settlement_offset' => $settlementOffset,
                            'mutual_settlement' => $settlementItem,
                            'advance_offset' => $advanceOffset,
                            'advance_settlements' => [],
                            'gross_before_advances' => $grossTotal,
                        ],
                    ]);

                    // Помечаем акт израсходованным. Условный update внутри consume()
                    // — гарантия однократности на уровне данных. Если акт увели
                    // параллельно, зачёт из выплаты снимаем, а не молчим: иначе
                    // преподаватель недополучил бы деньги без следа в аудите.
                    if ($payout && $settlementItem) {
                        $settlement = MutualSettlement::find($settlementItem['settlement_id']);
                        $claimed = $settlement && app(MutualSettlementService::class)->consume($settlement, (int) $payout->id);

                        if (! $claimed) {
                            $breakdown = $payout->breakdown ?? [];
                            $breakdown['mutual_settlement_id'] = null;
                            $breakdown['mutual_settlement_offset'] = 0.0;
                            $breakdown['mutual_settlement'] = null;
                            $breakdown['mutual_settlement_conflict'] = $settlementItem['settlement_id'];
                            $payout->updateQuietly([
                                'amount' => round((float) $payout->amount + $settlementOffset, 2),
                                'breakdown' => $breakdown,
                            ]);
                            $settlementOffset = 0.0;

                            Notification::make()
                                ->title('Акт взаимозачёта уже был зачтён')
                                ->body('Акт #'.$settlementItem['settlement_id'].' успели зачесть в другой выплате — зачёт из этой выплаты снят, сумма возвращена.')
                                ->warning()
                                ->send();
                        }
                    }

                    if ($payout && $teacherForAdvances && $advanceOffset > 0) {
                        $advanceSettlement = app(TeacherSalaryService::class)
                            ->settleAdvancesForBlockPayout($teacherForAdvances, $advanceOffset, auth()->id());
                        $breakdown = $payout->breakdown ?? [];
                        $breakdown['advance_settlements'] = $advanceSettlement['lines'];
                        $breakdown['advance_offset'] = $advanceSettlement['total'];
                        $payout->updateQuietly(['breakdown' => $breakdown]);
                    }

                    if ($payout && ($data['post_to_finance'] ?? true)) {
                        app(TeacherPayoutPoster::class)->post($payout);
                    }

                    // Прозрачный отчёт преподавателю на почту (по галочке, только при конвертации).
                    $teacher = $payout?->teacher;
                    if ($payout && ($data['email_report'] ?? false) && $teacher?->email) {
                        Mail::to($teacher->email)->queue(new TeacherPayoutReportMail($payout->id));
                    }

                    Notification::make()
                        ->title('Выплата записана')
                        ->body('Итог: '.number_format($total, 0, '.', ' ').' ₽'
                            .($amountForeign !== null ? ' ≈ '.number_format($amountForeign, 2, '.', ' ').' '.TeacherPayout::currencySymbol($currency) : ''))
                        ->success()
                        ->send();
                });
            });
    }

    /**
     * Подтянуть курс PayPal на выбранную дату с exchangerate.host и записать в
     * поле exchange_rate. Поле остаётся редактируемым. Если курс не получен
     * (нет ключа / API недоступен / дата без данных) — оставляем как есть; при
     * $notify (нажата кнопка «Подтянуть») показываем предупреждение.
     */
    private function fillExchangeRate(Forms\Get $get, Forms\Set $set, bool $notify = false): void
    {
        $currency = $get('payout_currency');
        $date = $get('rate_date');

        if (empty($currency) || empty($date)) {
            return;
        }

        $rate = app(CurrencyRateProvider::class)->rublesPerUnit($currency, Carbon::parse($date));

        if ($rate !== null) {
            $set('exchange_rate', $rate);

            if ($notify) {
                Notification::make()
                    ->title('Курс подтянут: '.$rate.' ₽ / '.TeacherPayout::currencySymbol($currency))
                    ->success()
                    ->send();
            }

            return;
        }

        if ($notify) {
            Notification::make()
                ->title('Не удалось получить курс')
                ->body('Проверьте ключ exchangerate.host или введите курс вручную.')
                ->warning()
                ->send();
        }
    }

    /**
     * Подставить «сумму за блок» из выручки группы за блок, когда выбраны
     * курс и блок.
     */
    private function refreshBaseRevenue(Forms\Get $get, Forms\Set $set): void
    {
        $courseId = $get('course_id');
        $blockNumber = $get('block_number');
        if (! $courseId || ! $blockNumber) {
            return;
        }

        $groupId = $get('group_id') ? (int) $get('group_id') : null;
        $detail = app(TeacherSalaryService::class)
            ->blockGroupRevenueDetail((int) $courseId, (int) $blockNumber, $groupId, [
                'teacher_id' => (int) $get('teacher_id'),
            ]);

        $set('base_revenue', $detail['total']);

        // Для «фикс за студента» подставляем число студентов блока/группы.
        // Строки-возвраты (Расход) исключаем — это не активные слушатели.
        if ($get('salary_type') === 'fix_per_student') {
            $set('student_count', collect($detail['lines'])
                ->reject(fn ($line) => $line['is_return'] ?? false)
                ->pluck('user_id')->unique()->count());
        }
    }

    /** Фикс-модели ЗП (ставка в ₽, без процента и без выручки). */
    private function isFixedModel(?string $type): bool
    {
        return SalaryScheme::isFixedType($type);
    }

    /** Коэффициент: пусто ⇒ 100% (без скидки). */
    private function normalizeCoef(mixed $raw): float
    {
        return ($raw === null || $raw === '') ? 100.0 : (float) $raw;
    }

    /** Текущий итог выплаты (₽) из состояния формы — для превью суммы в валюте. */
    private function currentTotal(Forms\Get $get): float
    {
        $state = [
            'salary_type' => $get('salary_type'),
            'course_id' => $get('course_id'),
            'base_revenue' => $get('base_revenue'),
            'teacher_percent' => $get('teacher_percent'),
            'fixed_rate' => $get('fixed_rate'),
            'student_count' => $get('student_count'),
        ];
        ['base' => $base, 'pct' => $pct] = $this->effectiveBaseAndPct($state);

        $gross = TeacherSalaryService::blockPayoutTotal(
            base: $base,
            coef: $this->normalizeCoef($get('coefficient')),
            teacherPct: $pct,
            extrasTotal: $this->extrasTotal($get('extras') ?? []),
            surcharge: (float) ($get('surcharge') ?: 0),
            deduction: (float) ($get('deduction') ?: 0),
            priorBlocksTotal: $this->priorBlocksTotal($get),
            directOffset: $this->directOffsetRub($get),
        );

        // Тот же порядок, что в preview: взаимозачёт, затем аванс от остатка.
        $afterSettlement = max(0, round($gross - min($gross, $this->settlementOffset($get)), 2));

        return max(0, round($afterSettlement - $this->advanceOffsetForTotal($get, $afterSettlement), 2));
    }

    /** Request-scoped мемо доступных актов взаимозачёта (по преподавателю). */
    private array $settlementsMemo = [];

    /**
     * Зафиксированные неизрасходованные акты выбранного преподавателя (H1730 B5).
     *
     * @return list<array<string, mixed>>
     */
    private function availableSettlementItems(Forms\Get $get): array
    {
        $teacherId = $get('teacher_id') ? (int) $get('teacher_id') : null;
        if (! $teacherId || ! ($teacher = Teacher::find($teacherId))) {
            return [];
        }

        return $this->settlementsMemo[$teacherId] ??= app(MutualSettlementService::class)->availableForTeacher($teacher);
    }

    /**
     * Сумма зачёта по выбранному акту (₽). Деривим по id из доступных, не
     * доверяя клиенту, — тот же приём, что у прямых платежей.
     */
    private function settlementOffset(Forms\Get $get): float
    {
        $id = $get('mutual_settlement_id') ? (int) $get('mutual_settlement_id') : null;
        if (! $id) {
            return 0.0;
        }

        $item = collect($this->availableSettlementItems($get))->firstWhere('settlement_id', $id);

        return $item ? round((float) $item['offset_amount'], 2) : 0.0;
    }

    private function advanceOffsetForTotal(Forms\Get $get, float $total): float
    {
        $teacherId = $get('teacher_id') ? (int) $get('teacher_id') : null;
        if (! $teacherId || $total <= 0 || ! ($teacher = Teacher::find($teacherId))) {
            return 0.0;
        }

        $outstanding = round(array_sum(array_column(app(TeacherSalaryService::class)->outstandingAdvanceItems($teacher), 'remaining')), 2);

        return min($outstanding, round($total, 2));
    }

    /** Request-scoped мемо доступных прямых зачётов (по преподавателю). */
    private array $directReceiptsMemo = [];

    /**
     * Прямые платежи преподавателю, готовые к зачёту, по состоянию формы.
     *
     * @return list<array<string, mixed>>
     */
    private function availableDirectReceiptItems(Forms\Get $get): array
    {
        $teacherId = $get('teacher_id') ? (int) $get('teacher_id') : null;
        if (! $teacherId || ! ($teacher = Teacher::find($teacherId))) {
            return [];
        }

        return $this->directReceiptsMemo[$teacherId] ??= app(TeacherSalaryService::class)->availableDirectReceipts($teacher);
    }

    /** Выбранные прямые платежи (деривим заново по id, не доверяя клиенту). */
    private function selectedDirectReceiptItems(Forms\Get $get): array
    {
        $keys = $get('direct_receipt_ids') ?? [];
        if (empty($keys)) {
            return [];
        }
        $selected = array_flip(array_map('intval', $keys));

        return array_values(array_filter(
            $this->availableDirectReceiptItems($get),
            fn (array $i) => isset($selected[$i['payment_id']]),
        ));
    }

    /** Сумма выбранных прямых платежей в валюте выплаты (номинал). */
    private function directOffsetForeign(Forms\Get $get): float
    {
        return round(array_sum(array_column($this->selectedDirectReceiptItems($get), 'amount')), 2);
    }

    /** Тот же зачёт в рублях по курсу выплаты — для вычета из рублёвого итога. */
    private function directOffsetRub(Forms\Get $get): float
    {
        return round($this->directOffsetForeign($get) * (float) ($get('exchange_rate') ?: 0), 2);
    }

    /** Request-scoped мемо для availablePriorBlockPayments (несколько вызовов за рендер). */
    private array $priorItemsMemo = [];

    /**
     * Доступные к добавлению поздние оплаты прошлых блоков по выбранному
     * преподавателю (с учётом текущей пары курс+блок и процента из расчёта).
     *
     * @return list<array<string, mixed>>
     */
    private function priorBlockItems(?int $teacherId, ?int $courseId, ?int $blockNumber, float $percent): array
    {
        if (! $teacherId || ! ($teacher = Teacher::find($teacherId))) {
            return [];
        }

        $memo = $teacherId.':'.$courseId.':'.$blockNumber.':'.$percent;

        return $this->priorItemsMemo[$memo] ??= app(TeacherSalaryService::class)
            ->availablePriorBlockPayments($teacher, $courseId, $blockNumber, $percent);
    }

    /** Полный список доступных поздних оплат по состоянию формы. */
    private function availablePriorBlockItems(Forms\Get $get): array
    {
        return $this->priorBlockItems(
            $get('teacher_id') ? (int) $get('teacher_id') : null,
            $get('course_id') ? (int) $get('course_id') : null,
            $get('block_number') ? (int) $get('block_number') : null,
            (float) ($get('teacher_percent') ?: 0),
        );
    }

    /** Выбранные элементы поздних оплат (деривим заново, не доверяя клиенту). */
    private function selectedPriorBlockItems(?int $teacherId, ?int $courseId, ?int $blockNumber, float $percent, array $keys): array
    {
        if (empty($keys)) {
            return [];
        }

        $selected = array_flip($keys);

        return array_values(array_filter(
            $this->priorBlockItems($teacherId, $courseId, $blockNumber, $percent),
            fn (array $i) => isset($selected[$i['key']]),
        ));
    }

    /** Сумма выбранных поздних оплат (₽, % уже применён) — для preview и currentTotal. */
    private function priorBlocksTotal(Forms\Get $get): float
    {
        $items = $this->selectedPriorBlockItems(
            $get('teacher_id') ? (int) $get('teacher_id') : null,
            $get('course_id') ? (int) $get('course_id') : null,
            $get('block_number') ? (int) $get('block_number') : null,
            (float) ($get('teacher_percent') ?: 0),
            $get('prior_block_keys') ?? [],
        );

        return round(array_sum(array_column($items, 'teacher_amount')), 2);
    }

    /**
     * Эффективные база и процент для blockPayoutTotal по модели ЗП курса.
     * Фикс-модели сводятся к pct=100 и базе из ставки (× студентов / ÷ блоки).
     *
     * @param  array<string, mixed>  $s  состояние формы
     * @return array{base: float, pct: float}
     */
    private function effectiveBaseAndPct(array $s): array
    {
        $type = (string) ($s['salary_type'] ?? 'percent');
        $rate = (float) ($s['fixed_rate'] ?? 0);

        return match ($type) {
            'fix_per_student' => ['base' => $rate * (float) ($s['student_count'] ?? 0), 'pct' => 100.0],
            'fix_per_block' => ['base' => $rate, 'pct' => 100.0],
            'fix_total' => ['base' => $rate / max(1, $this->courseBlockCount((int) ($s['course_id'] ?? 0))), 'pct' => 100.0],
            default => ['base' => (float) ($s['base_revenue'] ?? 0), 'pct' => (float) ($s['teacher_percent'] ?? 0)],
        };
    }

    private function courseBlockCount(int $courseId): int
    {
        return $courseId ? CourseBlock::where('course_id', $courseId)->count() : 0;
    }

    /**
     * Опорный процент преподавателя для сравнения «фикс vs процент»
     * (из маркетинговых настроек, дефолт 30%).
     */
    private function referenceTeacherPercent(): float
    {
        return (float) (MarketingSetting::first()?->reference_teacher_percent ?? 30);
    }

    /**
     * Сравнение «фикс vs процент» для калькулятора: сколько препод получил бы,
     * будь его фикс-ставка процентом от выручки блока. Обе величины считаются
     * через ОДИН коэффициент, поэтому допзанятия/доплаты/удержания (одинаковые
     * в обоих сценариях) в разнице сокращаются — сравниваем схемную часть.
     */
    /**
     * Схемная часть выплаты в обоих сценариях (через один коэффициент) и их
     * разница: percent = выручка × сравн.% × коэф; fixed = фикс-база × коэф.
     * delta > 0 → процент дороже школе; delta < 0 → фикс дешевле.
     *
     * @return array{fixed: float, percent: float, delta: float}
     */
    public static function whatIfPercentBreakdown(float $revenue, float $comparePct, float $coef, float $fixedBase): array
    {
        $fixed = round($fixedBase * $coef / 100, 2);
        $percent = round($revenue * $comparePct / 100 * $coef / 100, 2);

        return ['fixed' => $fixed, 'percent' => $percent, 'delta' => round($percent - $fixed, 2)];
    }

    private function whatIfPercentContent(Forms\Get $get): HtmlString
    {
        $courseId = (int) ($get('course_id') ?? 0);
        $blockNumber = (int) ($get('block_number') ?? 0);
        if (! $courseId || ! $blockNumber) {
            return new HtmlString('<span class="text-sm text-gray-400">Выберите курс и блок…</span>');
        }

        $groupId = $get('group_id') ? (int) $get('group_id') : null;
        $revenue = app(TeacherSalaryService::class)
            ->blockGroupRevenue($courseId, $blockNumber, $groupId, ['teacher_id' => (int) $get('teacher_id')]);

        $coef = $this->normalizeCoef($get('coefficient'));
        $comparePct = (float) ($get('compare_percent') ?: 0);
        $fixedBase = $this->effectiveBaseAndPct([
            'salary_type' => $get('salary_type'),
            'fixed_rate' => $get('fixed_rate'),
            'student_count' => $get('student_count'),
            'course_id' => $courseId,
        ])['base'];

        ['fixed' => $fixedCore, 'percent' => $hypothetical, 'delta' => $delta]
            = self::whatIfPercentBreakdown($revenue, $comparePct, $coef, $fixedBase);

        $pctText = rtrim(rtrim(number_format($comparePct, 2, '.', ''), '0'), '.');
        $coefNote = $coef != 100.0
            ? ' · коэф. '.rtrim(rtrim(number_format($coef, 2, '.', ''), '0'), '.').'%'
            : '';

        if ($delta > 0) {
            $verdict = '<span class="text-warning-600 dark:text-warning-400">процент дороже школе на '.$this->money(abs($delta)).'</span>';
        } elseif ($delta < 0) {
            $verdict = '<span class="text-success-600 dark:text-success-400">фикс дешевле школе на '.$this->money(abs($delta)).'</span>';
        } else {
            $verdict = 'фикс и процент равны';
        }

        return new HtmlString(
            '<div class="text-sm space-y-1">'
            .'<div>Выручка блока: <b>'.$this->money($revenue).'</b>'.$coefNote.'</div>'
            .'<div>При <b>'.$pctText.'%</b> от выручки: <b>'.$this->money($hypothetical).'</b></div>'
            .'<div>Сейчас (фикс): <b>'.$this->money($fixedCore).'</b></div>'
            .'<div>Разница: <b>'.$this->money($delta).'</b> — '.$verdict.'</div>'
            .'</div>'
        );
    }

    /**
     * Текст формулы для превью и комментария — по модели ЗП.
     *
     * @param  array<string, mixed>  $s  состояние формы
     */
    private function formulaText(array $s, float $coef, float $extrasTotal, float $surcharge, float $deduction): string
    {
        $fmt = fn ($v) => number_format((float) $v, 0, '.', ' ');
        $type = (string) ($s['salary_type'] ?? 'percent');
        $coefPart = $coef != 100.0 ? " × {$fmt($coef)}%" : '';

        $core = match ($type) {
            'fix_per_student' => "{$fmt($s['fixed_rate'] ?? 0)} ₽ × {$fmt($s['student_count'] ?? 0)} студ.{$coefPart}",
            'fix_per_block' => "{$fmt($s['fixed_rate'] ?? 0)} ₽{$coefPart}",
            'fix_total' => "{$fmt($s['fixed_rate'] ?? 0)} ₽ ÷ блоки{$coefPart}",
            default => "({$fmt($s['base_revenue'] ?? 0)} × {$fmt($coef)}%) × {$fmt($s['teacher_percent'] ?? 0)}%",
        };

        if ($extrasTotal != 0.0) {
            $core .= " + {$fmt($extrasTotal)} × {$fmt($coef)}%";
        }
        if ($surcharge != 0.0) {
            $core .= " + доплата {$fmt($surcharge)}";
        }
        if ($deduction != 0.0) {
            $core .= " − удержание {$fmt(abs($deduction))}";
        }

        return $core;
    }

    /**
     * Сумма допзанятий: Σ count × price.
     *
     * @param  array<int, array<string, mixed>>  $extras
     */
    private function extrasTotal(array $extras): float
    {
        $sum = 0.0;
        foreach ($extras as $row) {
            $sum += (float) ($row['count'] ?? 0) * (float) ($row['price'] ?? 0);
        }

        return $sum;
    }

    /**
     * Месяц блока (YYYY-MM) по CourseBlock.starts_at, иначе текущий.
     */
    private function blockPeriodMonth(int $courseId, int $blockNumber): string
    {
        $block = CourseBlock::query()
            ->where('course_id', $courseId)
            ->where('number', $blockNumber)
            ->first();

        return $block?->starts_at?->format('Y-m') ?? now()->format('Y-m');
    }

    /**
     * Выбранный в фильтре месяц (YYYY-MM), по умолчанию — текущий.
     */
    public function resolvePeriod(): string
    {
        $value = $this->tableFilters['period']['value'] ?? null;

        return $value ?: now()->format('Y-m');
    }

    /**
     * Сводка по конкретному преподавателю за выбранный период (мемоизирована).
     *
     * @return array<string, mixed>
     */
    private function salaryFor(int $teacherId): array
    {
        $period = $this->resolvePeriod();
        $this->summaryCache[$period] ??= app(TeacherSalaryService::class)->summaryForAll($period);

        return $this->summaryCache[$period][$teacherId] ?? [
            'earned_period' => 0.0,
            'earned_period_gross' => 0.0,
            'returns_period' => 0.0,
            'earned_all_time' => 0.0,
            'paid_all_time' => 0.0,
            'balance' => 0.0,
            'advances_outstanding' => 0.0,
            'last_paid_at' => null,
            'days_since_last_payout' => null,
        ];
    }

    /**
     * Закрыт ли выбранный период у преподавателя (кэш на запрос).
     */
    private function isPeriodClosed(int $teacherId): bool
    {
        $period = $this->resolvePeriod();
        if (! isset($this->closedTeacherCache[$period])) {
            $this->closedTeacherCache[$period] = SalaryClosedPeriod::query()
                ->where('period_month', $period)
                ->pluck('teacher_id')
                ->mapWithKeys(fn ($id) => [(int) $id => 1])
                ->all();
        }

        return isset($this->closedTeacherCache[$period][$teacherId]);
    }

    private function periodLabel(): string
    {
        return Carbon::parse($this->resolvePeriod().'-01')->translatedFormat('F Y');
    }

    /**
     * Тултип «из чего минус»: список возвратов/расходов преподавателя за период.
     */
    private function returnsTooltip(int $teacherId): ?string
    {
        if ((float) $this->salaryFor($teacherId)['returns_period'] == 0.0) {
            return null;
        }

        $teacher = Teacher::with('courses')->find($teacherId);
        if (! $teacher) {
            return null;
        }

        [$start, $end] = $this->periodBounds($this->resolvePeriod());
        $lines = app(TeacherSalaryService::class)->returnsForTeacher($teacher, $start, $end);

        $parts = [];
        foreach ($lines as $l) {
            $row = $l['course_title'].': '.number_format((float) $l['amount'], 0, '.', ' ').' ₽';
            if ((float) $l['effect'] != 0.0) {
                $row .= ' (→ '.number_format((float) $l['effect'], 0, '.', ' ').' ₽ к ЗП)';
            }
            if (! empty($l['date'])) {
                $row .= ' · '.$l['date'];
            }
            if (! empty($l['note'])) {
                $row .= ' · '.$l['note'];
            }
            $parts[] = $row;
        }

        return $parts ? implode("\n", $parts) : null;
    }

    public function table(Table $table): Table
    {
        $teachers = Teacher::query()->withCount('courses');
        $ownId = RoleGate::ownTeacherId();
        if ($ownId !== null) {
            $teachers->whereKey($ownId);
        }

        return $table
            ->query($teachers)
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Преподаватель')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Model $r): string => '#'.$r->id),

                Tables\Columns\TextColumn::make('courses_count')
                    ->label('Курсов')
                    ->badge()
                    ->color('info')
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('earned_period')
                    ->label('Начислено за месяц')
                    ->alignRight()
                    ->getStateUsing(fn (Model $r): string => $this->money($this->salaryFor((int) $r->id)['earned_period_gross'])),

                Tables\Columns\TextColumn::make('returns_period')
                    ->label('Возвраты за месяц')
                    ->alignRight()
                    ->color('danger')
                    ->getStateUsing(function (Model $r): string {
                        $returns = (float) $this->salaryFor((int) $r->id)['returns_period'];

                        return $returns != 0.0 ? $this->money($returns) : '—';
                    })
                    ->tooltip(fn (Model $r): ?string => $this->returnsTooltip((int) $r->id)),

                Tables\Columns\TextColumn::make('earned_all_time')
                    ->label('Начислено всего')
                    ->alignRight()
                    ->toggleable()
                    ->getStateUsing(fn (Model $r): string => $this->money($this->salaryFor((int) $r->id)['earned_all_time'])),

                Tables\Columns\TextColumn::make('paid_all_time')
                    ->label('Выплачено всего')
                    ->alignRight()
                    ->toggleable()
                    ->getStateUsing(fn (Model $r): string => $this->money($this->salaryFor((int) $r->id)['paid_all_time'])),

                Tables\Columns\TextColumn::make('balance')
                    ->label('К выплате')
                    ->alignRight()
                    ->weight('bold')
                    ->badge()
                    ->getStateUsing(fn (Model $r): string => $this->money($this->salaryFor((int) $r->id)['balance']))
                    ->color(fn (Model $r): string => $this->salaryFor((int) $r->id)['balance'] > 0 ? 'warning' : 'success'),

                Tables\Columns\TextColumn::make('days_since_last_payout')
                    ->label('Дней без выплаты')
                    ->alignCenter()
                    ->visible(fn (): bool => RoleGate::accounting())
                    ->getStateUsing(function (Model $r): string {
                        $days = $this->salaryFor((int) $r->id)['days_since_last_payout'];

                        return $days === null ? '—' : (string) $days;
                    })
                    ->color(function (Model $r): string {
                        $days = $this->salaryFor((int) $r->id)['days_since_last_payout'];
                        if ($days === null) {
                            return 'gray';
                        }

                        return match (true) {
                            $days >= 30 => 'danger',
                            $days >= 14 => 'warning',
                            default => 'gray',
                        };
                    })
                    ->tooltip(function (Model $r): ?string {
                        $row = $this->salaryFor((int) $r->id);
                        if (empty($row['last_paid_at'])) {
                            return 'Выплат ещё не было.';
                        }

                        $date = Carbon::parse($row['last_paid_at'])->format('d.m.Y');

                        return 'Последняя выплата: '.$date.' · '.$this->money($row['paid_all_time']).' всего выплачено';
                    }),

                Tables\Columns\TextColumn::make('advances_outstanding')
                    ->label('Авансы (не зачтены)')
                    ->alignRight()
                    ->toggleable()
                    ->getStateUsing(fn (Model $r): string => $this->money($this->salaryFor((int) $r->id)['advances_outstanding']))
                    ->color(fn (Model $r): string => ($this->salaryFor((int) $r->id)['advances_outstanding'] ?? 0) > 0 ? 'warning' : 'gray')
                    ->tooltip('Деньги выданы авансом, но ещё не зачтены в счёт ЗП. Зачёт — при записи выплаты.'),

                Tables\Columns\IconColumn::make('period_closed')
                    ->label('Месяц закрыт')
                    ->alignCenter()
                    ->getStateUsing(fn (Model $r): bool => $this->isPeriodClosed((int) $r->id))
                    ->trueIcon('heroicon-s-lock-closed')
                    ->falseIcon('heroicon-o-lock-open')
                    ->trueColor('danger')
                    ->falseColor('gray')
                    ->tooltip(fn (Model $r): string => $this->isPeriodClosed((int) $r->id)
                        ? 'Месяц закрыт: новые начисления переносятся в ближайший открытый.'
                        : 'Месяц открыт.'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('period')
                    ->label('Период')
                    ->options(TeacherPayoutResource::periodOptions())
                    ->default(now()->format('Y-m'))
                    // Фильтр НЕ режет выборку преподов — он лишь хранит выбранный
                    // месяц, который читают колонки начислений/выплат за период.
                    ->query(fn ($query) => $query),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    $this->breakdownAction(),
                    $this->recordPayoutAction()->visible(fn (): bool => RoleGate::accounting()),
                    $this->issueAdvanceAction()->visible(fn (): bool => RoleGate::accounting()),
                    $this->toggleCloseAction()->visible(fn (): bool => RoleGate::accounting()),
                    $this->openCardAction()->visible(fn (): bool => RoleGate::accounting()),
                ]),
            ])
            ->headerActions([
                Tables\Actions\ExportAction::make()
                    ->exporter(TeacherSalariesExporter::class)
                    ->options(fn (): array => ['period' => $this->resolvePeriod()])
                    ->label('Экспорт')
                    ->visible(fn (): bool => RoleGate::accounting()),
            ])
            ->defaultSort('name', 'asc')
            ->emptyStateHeading('Преподавателей нет')
            ->emptyStateDescription('Заведите преподавателей и привяжите к ним курсы.');
    }

    private function breakdownAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('breakdown')
            ->label('Разбивка')
            ->icon('heroicon-o-table-cells')
            ->color('gray')
            ->modalHeading(fn (Model $r): string => 'Разбивка ЗП: '.$r->name)
            ->modalWidth('4xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть')
            ->modalContent(function (Model $r) {
                $teacher = Teacher::with('courses')->find($r->id);
                $period = $this->resolvePeriod();
                [$start, $end] = $this->periodBounds($period);
                $service = app(TeacherSalaryService::class);

                return view('filament.teacher-salaries.breakdown', [
                    'teacher' => $teacher,
                    'periodLabel' => Carbon::parse($period.'-01')->translatedFormat('F Y'),
                    'breakdown' => $service->breakdownForTeacher($teacher, $start, $end),
                    'payments' => $service->paymentsForTeacher($teacher, $start, $end),
                ]);
            });
    }

    private function recordPayoutAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('record_payout')
            ->label('Записать выплату')
            ->icon('heroicon-o-plus-circle')
            ->color('primary')
            ->modalHeading(fn (Model $r): string => 'Выплата: '.$r->name)
            ->fillForm(function (Model $r): array {
                $s = $this->salaryFor((int) $r->id);
                $advances = (float) ($s['advances_outstanding'] ?? 0);

                return [
                    'paid_at' => now()->toDateString(),
                    'period_month' => $this->resolvePeriod(),
                    'post_to_finance' => true,
                    // По умолчанию зачитываем непогашенный аванс и предлагаем доплату
                    // = остаток − аванс (аванс уже выдан деньгами ранее).
                    'settle_advances' => $advances > 0,
                    'amount' => max(0, round((float) ($s['balance'] ?? 0) - $advances, 2)),
                ];
            })
            ->form([
                Forms\Components\TextInput::make('amount')
                    ->label('Сумма выплаты (₽)')
                    ->numeric()
                    ->required()
                    ->minValue(1)
                    // Мягкий контроль переплаты: не блокируем (бонус/корректировка —
                    // легитимны), но предупреждаем, когда сумма выше остатка к выплате
                    // (баланс − непогашенный аванс), чтобы баланс не ушёл в минус по
                    // опечатке (audit #2).
                    ->live(onBlur: true)
                    ->helperText(function (Model $r, Forms\Get $get): string|HtmlString {
                        $s = $this->salaryFor((int) $r->id);
                        $available = round((float) ($s['balance'] ?? 0) - (float) ($s['advances_outstanding'] ?? 0), 2);
                        $entered = (float) $get('amount');

                        if ($entered > $available + 0.001) {
                            return new HtmlString('<span class="text-warning-600 dark:text-warning-400">Выше остатка к выплате ('.$this->money($available).') — переплата (бонус/корректировка), баланс уйдёт в минус.</span>');
                        }

                        return 'Остаток к выплате: '.$this->money($available).'.';
                    }),
                Forms\Components\DatePicker::make('paid_at')
                    ->label('Дата выплаты')
                    ->native(false)
                    ->required(),
                Forms\Components\Select::make('period_month')
                    ->label('За период')
                    ->options(TeacherPayoutResource::periodOptions())
                    ->required(),
                Forms\Components\Select::make('course_id')
                    ->label('Курс (необязательно)')
                    ->options(fn (Model $r) => Course::query()
                        ->forTeacher((int) $r->id)
                        ->orderBy('title')
                        ->pluck('title', 'id'))
                    ->helperText('Если выбрать — зафиксируем снимок ставки курса в выплате.'),
                Forms\Components\Textarea::make('comment')
                    ->label('Комментарий')
                    ->rows(2)
                    ->placeholder('Например: ЗП за март'),
                Forms\Components\Toggle::make('settle_advances')
                    ->label(fn (Model $r): string => 'Зачесть аванс ('.$this->money($this->salaryFor((int) $r->id)['advances_outstanding'] ?? 0).')')
                    ->helperText('Пометит ранее выданные авансы зачтёнными. Сумма выше — доплата (остаток за вычетом аванса).')
                    ->visible(fn (Model $r): bool => ($this->salaryFor((int) $r->id)['advances_outstanding'] ?? 0) > 0),
                Forms\Components\Toggle::make('post_to_finance')
                    ->label('Провести в Финансах')
                    ->default(true)
                    ->helperText('Создаст транзакцию-отток в «Финансах» (тип «Выплата ЗП»).'),
            ])
            ->action(function (Model $r, array $data): void {
                $course = ! empty($data['course_id']) ? Course::find($data['course_id']) : null;

                // Снимок ЭФФЕКТИВНЫХ условий этого препода (основной — с курса,
                // со-препод — из pivot), а не всегда основного.
                $terms = $course?->salaryTermsFor((int) $r->id);

                $teacher = Teacher::find($r->id);
                if ($teacher === null) {
                    return;
                }

                // H5007 (audit H7): создание выплаты + проводка в «Финансах» +
                // зачёт авансов — ОДНА транзакция, и зачёт FIFO НЕ БОЛЬШЕ суммы
                // выплаты (тот же settleAdvancesForBlockPayout, что у поблочной
                // выплаты). Раньше «Зачесть аванс» гасил ВСЕ авансы целиком
                // независимо от суммы, и падение проводки оставляло выплату
                // без транзакции-оттока.
                app(TeacherSalaryService::class)->recordManualPayout(
                    $teacher,
                    [
                        'amount' => (float) $data['amount'],
                        'paid_at' => $data['paid_at'],
                        'period_month' => $data['period_month'] ?? null,
                        'course_id' => $course?->id,
                        'salary_type' => $terms['type'] ?? null,
                        'salary_value' => $terms['value'] ?? null,
                        'comment' => $data['comment'] ?? null,
                    ],
                    (bool) ($data['post_to_finance'] ?? true),
                    ! empty($data['settle_advances']),
                    auth()->id(),
                );

                Notification::make()
                    ->title('Выплата записана')
                    ->success()
                    ->send();
            });
    }

    /**
     * Выдать аванс: реальные деньги уходят (проводятся в «Финансы»), но к ЗП
     * аванс не зачтён — висит как «не зачтён», пока не зачтут при полной выплате.
     */
    private function issueAdvanceAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('issue_advance')
            ->label('Выдать аванс')
            ->icon('heroicon-o-banknotes')
            ->color('warning')
            ->modalHeading(fn (Model $r): string => 'Аванс: '.$r->name)
            ->fillForm(fn (): array => [
                'paid_at' => now()->toDateString(),
                'post_to_finance' => true,
            ])
            ->form([
                Forms\Components\TextInput::make('amount')
                    ->label('Сумма аванса (₽)')
                    ->numeric()
                    ->required()
                    ->minValue(1),
                Forms\Components\DatePicker::make('paid_at')
                    ->label('Дата выдачи')
                    ->native(false)
                    ->required(),
                Forms\Components\Textarea::make('comment')
                    ->label('Комментарий')
                    ->rows(2)
                    ->placeholder('Например: аванс в счёт ЗП за июнь'),
                Forms\Components\Toggle::make('post_to_finance')
                    ->label('Провести в Финансах')
                    ->default(true)
                    ->helperText('Создаст транзакцию-отток в «Финансах» (реальные деньги выданы).'),
            ])
            ->action(function (Model $r, array $data): void {
                $payout = Teacher::find($r->id)?->payouts()->create([
                    'amount' => $data['amount'],
                    'type' => TeacherPayout::TYPE_ADVANCE,
                    'paid_at' => $data['paid_at'],
                    'comment' => $data['comment'] ?? null,
                ]);

                if ($payout && ($data['post_to_finance'] ?? true)) {
                    app(TeacherPayoutPoster::class)->post($payout);
                }

                Notification::make()
                    ->title('Аванс выдан')
                    ->body('Аванс висит как «не зачтён» — зачтите его при записи полной выплаты.')
                    ->success()
                    ->send();
            });
    }

    private function toggleCloseAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('toggle_close')
            ->label(fn (Model $r): string => $this->isPeriodClosed((int) $r->id)
                ? 'Открыть '.$this->periodLabel()
                : 'Закрыть '.$this->periodLabel())
            ->icon(fn (Model $r): string => $this->isPeriodClosed((int) $r->id)
                ? 'heroicon-o-lock-open'
                : 'heroicon-o-lock-closed')
            ->color(fn (Model $r): string => $this->isPeriodClosed((int) $r->id) ? 'gray' : 'danger')
            ->requiresConfirmation()
            ->modalHeading(fn (Model $r): string => ($this->isPeriodClosed((int) $r->id) ? 'Открыть месяц: ' : 'Закрыть месяц: ').$r->name)
            ->modalDescription(fn (Model $r): string => $this->isPeriodClosed((int) $r->id)
                ? 'Месяц снова станет открытым — отложенные начисления вернутся в него.'
                : 'Месяц будет закрыт: поздние оплаты/обещания/рассрочки за уже прошедшие блоки этого месяца будут переноситься в ближайший открытый месяц.')
            ->action(function (Model $r): void {
                $period = $this->resolvePeriod();
                $existing = SalaryClosedPeriod::query()
                    ->where('teacher_id', $r->id)
                    ->where('period_month', $period)
                    ->first();

                if ($existing) {
                    $existing->delete();
                    $title = 'Месяц открыт';
                } else {
                    SalaryClosedPeriod::create([
                        'teacher_id' => $r->id,
                        'period_month' => $period,
                        'closed_at' => now(),
                        'closed_by' => auth()->id(),
                    ]);
                    $title = 'Месяц закрыт';
                }

                $this->closedTeacherCache = [];
                $this->summaryCache = [];

                Notification::make()->title($title.' · '.$this->periodLabel())->success()->send();
            });
    }

    private function openCardAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('open_card')
            ->label('Карточка преподавателя')
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->url(fn (Model $r): string => TeacherResource::getUrl('edit', ['record' => $r->id]))
            ->openUrlInNewTab();
    }

    private function money(float $value): string
    {
        return number_format($value, 0, '.', ' ').' ₽';
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodBounds(string $period): array
    {
        // Всегда с днём 01: createFromFormat('Y-m') подставляет текущее число,
        // и 31-е переполняет короткий месяц (ноябрь → декабрь).
        $start = Carbon::parse($period.'-01')->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }
}
