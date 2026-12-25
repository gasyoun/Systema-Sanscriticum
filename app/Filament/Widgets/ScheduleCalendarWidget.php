<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ScheduleResource;
use App\Models\Schedule;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Forms\Form;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Saade\FilamentFullCalendar\Actions;
use Saade\FilamentFullCalendar\Data\EventData;
use Saade\FilamentFullCalendar\Widgets\FullCalendarWidget;

/**
 * Календарь расписания (Google-Calendar-like) поверх модели Schedule.
 *
 * Календарь показывает те же назначенные курсы, что и список расписания.
 * Совместные курсы ведут в существующий список, не расширяя доступ к модалкам.
 */
class ScheduleCalendarWidget extends FullCalendarWidget
{
    public Model|string|null $model = Schedule::class;

    // Не выводить на Dashboard при авто-обнаружении (discoverWidgets). Виджет
    // рендерится ЯВНО на CalendarPage. ВАЖНО: убирать с дашборда именно этим
    // флагом, а НЕ canView()=false — базовый Widget через CanAuthorizeAccess
    // на КАЖДОЙ гидрации делает abort_unless(canView(), 403), поэтому canView()=false
    // отдавал 403 на первом же AJAX FullCalendar (fetchEvents): страница
    // грузилась, а календарь падал 403 поверх неё.
    protected static bool $isDiscovered = false;

    // Гидрация Livewire-компонента авторизуется через canView() — зеркалим гейт
    // CalendarPage (иначе abort 403). Заодно защищает от прямого вызова минуя страницу.
    public static function canView(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::TEACHER);
    }

    /** Область существующих действий календаря; совместные занятия добавлены только для чтения. */
    protected function getEloquentQuery(): Builder
    {
        $query = Schedule::query();

        $user = auth()->user();
        if ($user && $user->isTeacher()) {
            if (! $user->teacher_id) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHas('course', function (Builder $q) use ($user): void {
                    $q->where('teacher_id', $user->teacher_id);
                });
            }
        }

        return $query;
    }

    public function fetchEvents(array $info): array
    {
        $timezone = config('app.timezone');
        $from = Carbon::parse($info['start'], $timezone)->setTimezone($timezone);
        $until = Carbon::parse($info['end'], $timezone)->setTimezone($timezone);

        $user = auth()->user();
        $teacherId = $user?->isTeacher() ? $user->teacher_id : null;

        // FullCalendar's range end is exclusive. Events with no end are selected by start.
        return ScheduleResource::getEloquentQuery()
            ->when($teacherId !== null, fn (Builder $q) => $q->withExists([
                'course as primary_for_calendar' => fn (Builder $courses) => $courses->where('teacher_id', $teacherId),
            ]))
            ->where('start', '<', $until)
            ->where(function (Builder $query) use ($from): void {
                $query->where('start', '>=', $from)->orWhere('end', '>', $from);
            })
            ->get()
            ->map(function (Schedule $s) use ($teacherId): array {
                $event = EventData::make()
                    ->id($s->id)
                    ->title(blank($s->title) ? 'Событие' : $s->title)
                    ->start($s->start)
                    ->end($s->end)
                    ->backgroundColor($s->color ?: '#3788d8')
                    ->borderColor($s->color ?: '#3788d8');

                if ($teacherId !== null && ! $s->primary_for_calendar) {
                    $event->extraProperties(['editable' => false])
                        ->url(ScheduleResource::getUrl('index', ['tableFilters' => [
                            'course_id' => ['value' => $s->course_id],
                            'time_range' => ['value' => ''],
                        ]]));
                }

                return $event->toArray();
            })
            ->all();
    }

    public function getFormSchema(): array
    {
        return ScheduleResource::formSchema();
    }

    protected function headerActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Новое событие'),
        ];
    }

    protected function modalActions(): array
    {
        return [
            Actions\EditAction::make()
                // При drag&drop / resize FullCalendar присылает новые даты в arguments.event —
                // подставляем их в форму поверх данных записи, чтобы модалка открылась уже с
                // обновлённым временем (пользователь подтверждает сохранение).
                ->mountUsing(function (Schedule $record, Form $form, array $arguments): void {
                    $event = $arguments['event'] ?? [];

                    $form->fill([
                        ...$record->attributesToArray(),
                        'start' => $event['start'] ?? $record->start,
                        'end' => $event['end'] ?? $record->end,
                    ]);
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
