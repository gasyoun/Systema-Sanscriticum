<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Course;
use App\Models\Lesson;
use App\Support\BuhlerLessonPages;
use Illuminate\Database\Seeder;

/**
 * Русские страницы занятий курса Бюлера в кабинете (Урок XXX, Урок XXXI).
 *
 * Курс уже существует в продакшене со своей группой, тарифами и продающей
 * страницей — сидер его НЕ создаёт и НЕ трогает. Он только добавляет (или
 * обновляет) уроки с богатым телом `content_html`, которые открываются в
 * кабинете по обычному маршруту `/c/{slug}/u/{lessonId}`.
 *
 * Если курса нет (свежая база, тесты), сидер тихо выходит: создавать
 * флагманский курс из сидера — не его дело, у него есть своя витрина.
 *
 * Идемпотентен: ключ — (`course_id`, `title`). Повторный запуск обновляет
 * тело и не плодит дубли.
 *
 * `textbook_lesson` намеренно не заполняется: это номер занятия Кочергиной
 * (1–40) для автооткрытия ДЗ, к Бюлеру он не относится.
 */
class BuhlerLessonPagesSeeder extends Seeder
{
    public function run(): void
    {
        $course = Course::where('slug', BuhlerLessonPages::COURSE_SLUG)->first();

        if ($course === null) {
            $this->command?->warn(
                'BuhlerLessonPagesSeeder: курс '.BuhlerLessonPages::COURSE_SLUG.' не найден — пропускаю. '
                .'Сидер не создаёт флагманский курс.'
            );

            return;
        }

        // lesson_date в схеме NOT NULL, но на странице урока не печатается —
        // это артефакт расписания, а не дата занятия. Берём дату первого
        // занятия курса (или дату начала курса), чтобы не изобретать «дату
        // урока», которая потом всплывёт в календаре как настоящее занятие.
        $anchorDate = Lesson::where('course_id', $course->id)
            ->whereNotNull('lesson_date')
            ->min('lesson_date');

        $lessonDate = $anchorDate ?? $course->created_at?->toDateString() ?? now()->toDateString();

        foreach (BuhlerLessonPages::pages() as $page) {
            Lesson::updateOrCreate(
                ['course_id' => $course->id, 'title' => $page['title']],
                [
                    'topic' => $page['topic'],
                    'content_html' => $page['html'],
                    'lesson_date' => $lessonDate,
                    'block_number' => $page['block'],
                    'is_published' => true,
                    // Материал занятия доступен только записавшимся на курс:
                    // это не бесплатный пример урока и не витрина.
                    'is_free' => false,
                    'is_preview' => false,
                    'show_on_main' => false,
                    'recording_kind' => 'course_lesson',
                    'homework_enabled' => false,
                ],
            );
        }
    }
}
