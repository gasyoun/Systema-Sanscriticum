<?php

declare(strict_types=1);

namespace App\Filament\Resources\ScheduleAccessGrantResource\Pages;

use App\Filament\Resources\ScheduleAccessGrantResource;
use App\Models\Course;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Access\GuestSeatAdminGranter;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListScheduleAccessGrants extends ListRecords
{
    protected static string $resource = ScheduleAccessGrantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('grant_seat')
                ->label('Выдать гостевое место')
                ->icon('heroicon-o-ticket')
                ->color('info')
                ->modalHeading('Гостевое место на живое занятие')
                ->modalDescription('Откроет студенту вход в трансляцию одного занятия чужого курса. Причина обязательна — она попадёт в историю выдачи. Студенту ничего не отправляем: место появится у него в кабинете.')
                ->form([
                    Forms\Components\Select::make('user_id')
                        ->label('Студент')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search) => User::query()
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orderBy('name')
                            ->limit(50)
                            ->pluck('name', 'id'))
                        ->getOptionLabelUsing(fn ($value): ?string => User::query()->whereKey($value)->value('name'))
                        ->required(),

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
                    $student = User::query()->find($data['user_id'] ?? null);
                    $schedule = Schedule::query()->find($data['schedule_id'] ?? null);

                    if (! $student || ! $schedule || (int) $schedule->course_id !== (int) ($data['course_id'] ?? 0)) {
                        Notification::make()
                            ->title('Занятие не найдено или не принадлежит курсу')
                            ->danger()
                            ->send();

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
        ];
    }
}
