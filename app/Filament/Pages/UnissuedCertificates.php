<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Exports\UnissuedCertificatesExporter;
use App\Jobs\PrepareUnissuedCertificatesExport;
use App\Models\CertificateMilestone;
use App\Services\UnissuedCertificatesReport;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Pages\Page;
use Filament\Tables\Actions\ExportAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * H3914: Filament-отчёт «Невыданные дипломы и справки» — read-only список
 * (студент × веха × итерация), где документ положен, но ещё не выдан, плюс
 * CSV-выгрузка для куратора. Доступ — как у «Должников»
 * (RoleGate::any(Roles::ADMIN, Roles::MANAGER) — рулинг MG 07-09-2026: куратор
 * закрывает категорию F «кому какие дипломы не выданы»). Выдача со страницы
 * НЕ делается сознательно: выдача документов — действие вех/карточки курса,
 * отчёт только показывает дыру (категория F).
 */
class UnissuedCertificates extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?string $navigationLabel = 'Невыданные дипломы';

    protected static ?string $navigationGroup = 'Пользователи';

    protected static ?string $title = 'Невыданные дипломы и справки';

    protected static ?string $slug = 'unissued-certificates';

    protected static string $view = 'filament.pages.unissued-certificates';

    /** @var Collection<int, array<string, mixed>>|null */
    private ?Collection $reportTuples = null;

    public static function canAccess(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::MANAGER);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::MANAGER);
    }

    public function table(Table $table): Table
    {
        $isNarrowed = fn (): bool => $this->hasTableSearch() || $table->isFiltered();

        return $table
            ->query(fn () => app(UnissuedCertificatesReport::class)->query($this->reportTuples()))
            ->columns([
                TextColumn::make('id')
                    ->label('ID студента')
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Имя')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('phone')
                    ->label('Телефон')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('telegram_id')
                    ->label('TG')
                    ->formatStateUsing(fn ($state) => $state ? 'да' : '')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vk_id')
                    ->label('VK')
                    ->formatStateUsing(fn ($state) => $state ? 'да' : '')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('course_title')
                    ->label('Курс'),
                TextColumn::make('document_type')
                    ->label('Документ')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => CertificateMilestone::DOCUMENT_TYPES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === CertificateMilestone::DOC_SPRAVKA ? 'info' : 'success'),
                TextColumn::make('milestone_title')
                    ->label('Веха'),
                TextColumn::make('group_name')
                    ->label('Группа')
                    ->placeholder('—'),
                TextColumn::make('trigger_date')
                    ->label('Триггер созрел')
                    ->formatStateUsing(fn (?string $state): ?string => $state
                        ? Carbon::parse($state)->format('d.m.Y')
                        : null),
                TextColumn::make('occurrence')
                    ->label('Итерация')
                    ->formatStateUsing(fn (int $state): string => $state > 1 ? '№'.$state : '—'),
            ])
            ->filters([
                SelectFilter::make('course')
                    ->label('Курс')
                    ->options(fn (): array => $this->courseTitles())
                    ->query(fn ($query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn ($q, $courseId) => $q->where('d.course_id', $courseId),
                    )),
                SelectFilter::make('document_type')
                    ->label('Тип документа')
                    ->options(CertificateMilestone::DOCUMENT_TYPES)
                    ->attribute('d.document_type'),
            ])
            ->headerActions([
                ExportAction::make()
                    ->job(PrepareUnissuedCertificatesExport::class)
                    ->exporter(UnissuedCertificatesExporter::class)
                    ->label('Скачать CSV'),
            ])
            ->defaultSort('users.name', 'asc')
            ->emptyStateHeading(fn (): string => $isNarrowed()
                ? 'По выбранным условиям ничего не найдено'
                : 'Невыданных документов нет')
            ->emptyStateDescription(fn (): string => $isNarrowed()
                ? 'Измените поисковый запрос или сбросьте фильтры.'
                : 'Либо все созревшие вехи закрыты документами, либо активных автовыдаваемых вех ещё нет.');
    }

    /** @return Collection<int, array<string, mixed>> */
    private function reportTuples(): Collection
    {
        return $this->reportTuples ??= app(UnissuedCertificatesReport::class)->tuples();
    }

    /** @return array<int, string> course_id => title */
    private function courseTitles(): array
    {
        return app(UnissuedCertificatesReport::class)->courseTitles($this->reportTuples());
    }
}
