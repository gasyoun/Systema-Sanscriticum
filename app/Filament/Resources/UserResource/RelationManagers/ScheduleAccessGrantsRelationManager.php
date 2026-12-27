<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Models\Course;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Services\Access\GuestSeatAdminGranter;
use App\Support\RoleGate;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Гостевые места на ЖИВЫЕ занятия чужих курсов (01-12-2026).
 *
 * Зачем: студент может один раз бесплатно прийти на занятие курса, на котором не
 * учится. Своё право он реализует сам в кабинете («Бесплатное знакомство», флаг
 * курса «разовое бесплатное посещение»), а здесь менеджер выдаёт место вручную —
 * без привязки к флагу курса и без квоты (например, «второй раз, по договорённости»).
 *
 * Отличия от «Разовых доступов к урокам»:
 *  - выдаём место на конкретное ЗАНЯТИЕ по расписанию, а не доступ к записи урока;
 *  - причина обязательна (аудит: кто, кому, почему);
 *  - студенту НИЧЕГО не отправляем — решение владельца продукта: гостю только
 *    кабинет, без писем и телеграма. Поэтому и сервис отдельный
 *    (GuestSeatAdminGranter), а не ConditionalAccessGranter с его рассылкой.
 */
class ScheduleAccessGrantsRelationManager extends RelationManager
{
    protected static string $relationship = 'scheduleAccessGrants';

    protected static ?string $title = 'Гостевые места на занятия';

    protected static ?string $icon = 'heroicon-o-ticket';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->defaultSort('granted_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('course.title')
                    ->label('Курс')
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
                    ->date('d.m.Y')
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
                    ->date('d.m.Y')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                Tables\Actions\Action::make('grant_seat')
                    ->label('Выдать гостевое место')
                    ->icon('heroicon-o-ticket')
                    ->color('info')
                    ->visible(fn (): bool => RoleGate::canManageGuestSeats())
                    ->modalHeading('Гостевое место на живое занятие')
                    ->modalDescription('Откроет студенту вход в трансляцию одного занятия чужого курса. '
                        .'Причина обязательна — она попадёт в историю выдачи. Студенту ничего не отправляем: '
                        .'место появится у него в кабинете и в расписании.')
                    ->form([
                        Forms\Components\Select::make('course_id')
                            ->label('Курс')
                            ->options(fn () => Course::query()
                                ->where('is_active', true)
                                ->orderBy('title')
                                ->pluck('title', 'id'))
                            ->searchable()
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('schedule_id', null)),
                        Forms\Components\Select::make('schedule_id')
                            ->label('Занятие')
                            ->options(fn (Forms\Get $get) => $get('course_id')
                                ? Schedule::query()
                                    ->where('course_id', $get('course_id'))
                                    ->where(function ($q) {
                                        $q->where('end', '>=', now())
                                            ->orWhere(function ($q2) {
                                                $q2->whereNull('end')->where('start', '>=', now());
                                            });
                                    })
                                    ->orderBy('start')
                                    ->limit(100)
                                    ->get()
                                    ->mapWithKeys(fn (Schedule $s) => [
                                        $s->id => $s->start?->format('d.m.Y H:i').' · '.$s->title,
                                    ])
                                    ->all()
                                : [])
                            ->searchable()
                            ->required()
                            ->disabled(fn (Forms\Get $get) => empty($get('course_id')))
                            ->helperText('Только будущие занятия выбранного курса.'),
                        Forms\Components\Textarea::make('reason')
                            ->label('Причина (для аудита)')
                            ->rows(2)
                            ->required()
                            ->placeholder('Например: «куратор разрешил прийти на занятие чужой группы».'),
                    ])
                    ->action(function (array $data): void {
                        abort_unless(RoleGate::canManageGuestSeats(), 403);

                        $student = $this->getOwnerRecord();
                        $schedule = Schedule::query()->find($data['schedule_id'] ?? null);

                        if (! $student || ! $schedule || (int) $schedule->course_id !== (int) ($data['course_id'] ?? 0)) {
                            Notification::make()->title('Занятие не найдено или не принадлежит курсу')->danger()->send();

                            return;
                        }

                        app(GuestSeatAdminGranter::class)->grant(
                            $student,
                            $schedule,
                            auth()->user(),
                            (string) ($data['reason'] ?? ''),
                        );

                        Notification::make()
                            ->title('Гостевое место выдано')
                            ->body('Студент увидит занятие в кабинете. Уведомления не отправлялись.')
                            ->success()
                            ->send();
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('revoke_seat')
                    ->label('Отозвать')
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->visible(fn (ScheduleAccessGrant $r): bool => RoleGate::canManageGuestSeats() && $r->isActive())
                    ->requiresConfirmation()
                    ->modalDescription('Вход на это занятие будет закрыт. Студенту ничего не отправляем.')
                    ->action(function (ScheduleAccessGrant $r): void {
                        abort_unless(RoleGate::canManageGuestSeats(), 403);

                        app(GuestSeatAdminGranter::class)->revoke($r, auth()->user());
                        Notification::make()->title('Гостевое место отозвано')->warning()->send();
                    }),
            ])
            ->emptyStateHeading('Гостевых мест не выдавалось')
            ->emptyStateDescription('Нажмите «Выдать гостевое место», чтобы открыть студенту вход на одно живое занятие чужого курса.');
    }
}
