<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\ScheduleAccessGrantResource\Pages;
use App\Models\ScheduleAccessGrant;
use App\Services\Access\GuestSeatAdminGranter;
use App\Support\RoleGate;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Сводная лента «Пробные занятия (гостевые)» — гостевые места на живые занятия
 * чужих курсов (`schedule_access_grants`, 01-12-2026).
 *
 * Read-only лента + ручная выдача/отзыв. В отличие от вкладки в карточке
 * студента (ScheduleAccessGrantsRelationManager) здесь видно ВСЕ места по всем
 * студентам сразу — кто, на какое занятие, когда и по какой причине.
 *
 * Это НЕ платное «пробное занятие» с витрины (тариф `trial`, CRM-сделки Deal):
 * тот контур живёт в DealKanbanBoard / Customer360 / ManagerSalesReport.
 */
class ScheduleAccessGrantResource extends Resource
{
    protected static ?string $model = ScheduleAccessGrant::class;

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    protected static ?string $navigationGroup = 'Обучение';

    protected static ?int $navigationSort = 88;

    protected static ?string $navigationLabel = 'Пробные занятия (гостевые)';

    protected static ?string $pluralModelLabel = 'Пробные занятия (гостевые)';

    protected static ?string $modelLabel = 'гостевое место';

    /** Выдаёт менеджер (куратор) и admin; super_admin через any(). */
    public static function canViewAny(): bool
    {
        return RoleGate::canManageGuestSeats();
    }

    public static function canView($record): bool
    {
        return RoleGate::canManageGuestSeats();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** Бейдж в меню = сколько активных гостевых мест сейчас. */
    public static function getNavigationBadge(): ?string
    {
        $count = ScheduleAccessGrant::query()->active()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user', 'course', 'schedule', 'grantedBy']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Студент')
                    ->searchable()
                    ->url(fn (ScheduleAccessGrant $r): ?string => $r->user_id
                        ? UserResource::getUrl('edit', ['record' => $r->user_id])
                        : null)
                    ->openUrlInNewTab(),

                Tables\Columns\TextColumn::make('course.title')
                    ->label('Курс')
                    ->searchable()
                    ->wrap(),

                Tables\Columns\TextColumn::make('schedule.title')
                    ->label('Занятие')
                    ->placeholder('занятие удалено')
                    ->description(fn (ScheduleAccessGrant $r): ?string => $r->schedule?->start?->format('d.m.Y H:i'))
                    ->wrap(),

                Tables\Columns\TextColumn::make('source')
                    ->label('Источник')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        ScheduleAccessGrant::SOURCE_SELF => 'сам в кабинете',
                        ScheduleAccessGrant::SOURCE_ADMIN => 'выдал менеджер',
                        default => $state,
                    })
                    ->color(fn (string $state): string => $state === ScheduleAccessGrant::SOURCE_SELF ? 'info' : 'gray'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->state(fn (ScheduleAccessGrant $r): string => match (true) {
                        $r->revoked_at !== null => 'revoked',
                        $r->expires_at !== null && $r->expires_at->isPast() => 'expired',
                        default => 'active',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => 'активно',
                        'revoked' => 'отозвано',
                        'expired' => 'истекло',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'revoked' => 'gray',
                        'expired' => 'warning',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('granted_at')
                    ->label('Выдано')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),

                Tables\Columns\TextColumn::make('grantedBy.name')
                    ->label('Кто выдал')
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('reason')
                    ->label('Причина')
                    ->wrap()
                    ->limit(60)
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('revoked_at')
                    ->label('Отозвано')
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('granted_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('source')
                    ->label('Источник')
                    ->options([
                        ScheduleAccessGrant::SOURCE_SELF => 'сам в кабинете',
                        ScheduleAccessGrant::SOURCE_ADMIN => 'выдал менеджер',
                    ]),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Статус')
                    ->options([
                        'active' => 'активно',
                        'revoked' => 'отозвано',
                        'expired' => 'истекло',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? null;

                        return $query
                            ->when($status === 'active', fn (Builder $q) => $q->active())
                            ->when($status === 'revoked', fn (Builder $q) => $q->whereNotNull('revoked_at'))
                            ->when($status === 'expired', fn (Builder $q) => $q
                                ->whereNull('revoked_at')
                                ->whereNotNull('expires_at')
                                ->where('expires_at', '<', now()));
                    }),

                Tables\Filters\SelectFilter::make('course_id')
                    ->label('Курс')
                    ->relationship('course', 'title')
                    ->searchable()
                    ->preload(),

                Tables\Filters\Filter::make('granted_at')
                    ->label('Период')
                    ->form([
                        Forms\Components\DatePicker::make('from')
                            ->label('С даты')
                            ->native(false)
                            ->displayFormat('d.m.Y'),
                        Forms\Components\DatePicker::make('until')
                            ->label('По дату')
                            ->native(false)
                            ->displayFormat('d.m.Y'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('granted_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('granted_at', '<=', $date));
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('revoke_seat')
                    ->label('Отозвать')
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->visible(fn (ScheduleAccessGrant $r): bool => $r->isActive())
                    ->requiresConfirmation()
                    ->modalHeading('Отозвать гостевое место?')
                    ->modalDescription('Вход на это занятие будет закрыт. Студенту ничего не отправляем.')
                    ->action(function (ScheduleAccessGrant $r): void {
                        app(GuestSeatAdminGranter::class)->revoke($r, auth()->user());
                        Notification::make()->title('Гостевое место отозвано')->warning()->send();
                    }),
            ])
            ->bulkActions([])
            ->striped()
            ->emptyStateHeading('Гостевых мест не выдавалось')
            ->emptyStateDescription('Когда студент займёт место в кабинете («Бесплатное знакомство») или менеджер выдаст его вручную, оно появится здесь.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListScheduleAccessGrants::route('/'),
        ];
    }
}
