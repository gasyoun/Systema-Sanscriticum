<?php

declare(strict_types=1);

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Jobs\NotifyTestimonialSubmittedJob;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/**
 * Студент сам пишет отзыв: GET/POST /dvaram/otzyv (флаг features.student_testimonials).
 *
 * Отзыв создаётся СКРЫТЫМ (is_visible=false — у колонки DEFAULT true, поэтому
 * явно) и в статусе pending; в пул (вход, /otzyvy) его переводит модератор
 * кнопкой «Одобрить». Галочка согласия на публикацию обязательна и
 * сохраняется моментом — сама таблица отзывов согласием не является.
 * Один ожидающий отзыв на студента: пока первый не разобран, второй не принимаем.
 */
class TestimonialSubmissionController extends Controller
{
    public const AVATAR_MAX_KB = 5120;

    public const VIDEO_MAX_KB = 102400;

    public function create(Request $request): View|RedirectResponse
    {
        abort_unless(config('features.student_testimonials'), 404);

        /** @var User $user */
        $user = $request->user();
        if ($user->is_admin) {
            return redirect('/admin');
        }

        return view('student.testimonial-form', [
            'pending' => $this->pendingOf($user),
            'defaultName' => (string) $user->name,
            'defaultCity' => (string) ($user->city ?? ''),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(config('features.student_testimonials'), 404);

        /** @var User $user */
        $user = $request->user();
        if ($user->is_admin) {
            return redirect('/admin');
        }

        if ($this->pendingOf($user) !== null) {
            return redirect()->route('student.testimonial.create');
        }

        // Validate the same plain text that will be stored and moderated.
        foreach (['author_name', 'city', 'body'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $request->merge([$field => trim(strip_tags($value))]);
            }
        }

        $data = $request->validate([
            'author_name' => ['required', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:80'],
            'body' => ['required', 'string', 'min:30', 'max:2000'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            // Фото и видео — по желанию. Лимит видео = лимит PHP-FPM на проде (100 МБ);
            // nginx samskrte.ru пропускает 200 МБ.
            'avatar' => ['bail', 'nullable', 'file', 'max:'.self::AVATAR_MAX_KB, 'image', 'mimes:jpg,jpeg,png,webp'],
            'video' => ['bail', 'nullable', 'file', 'max:'.self::VIDEO_MAX_KB, 'mimetypes:video/mp4,video/quicktime,video/webm'],
            'media_url' => ['nullable', 'url:https', 'max:1024'],
            'consent' => ['accepted'],
        ], [
            'author_name.required' => 'Напишите, как вас подписать.',
            'body.required' => 'Напишите сам отзыв.',
            'body.min' => 'Отзыв слишком короткий — хотя бы пара предложений (от 30 знаков).',
            'body.max' => 'Отзыв длиннее 2000 знаков — сократите, пожалуйста.',
            'avatar.image' => 'Фото должно быть картинкой: JPG, PNG или WebP.',
            'avatar.mimes' => 'Фото должно быть картинкой: JPG, PNG или WebP.',
            'avatar.max' => 'Фото больше 5 МБ — уменьшите, пожалуйста.',
            'avatar.uploaded' => 'Фото не загрузилось — попробуйте файл поменьше.',
            'video.mimetypes' => 'Видео — в формате MP4, MOV или WebM.',
            'video.max' => 'Видео больше 100 МБ — снимите покороче или пришлите ссылку на ролик.',
            'video.uploaded' => 'Видео не загрузилось — возможно, файл слишком большой. Пришлите ссылку на ролик.',
            'media_url.url' => 'Ссылка на видео должна начинаться с https://',
            'consent.accepted' => 'Без согласия на публикацию мы не сможем показать отзыв на сайте.',
        ]);

        // Файлы — на диск public (там же фото отзывов из админки). Если запись отзыва
        // не удалась — убираем уже сохранённые файлы, чтобы не копить сирот.
        $disk = Storage::disk('public');
        $paths = [];
        try {
            foreach (['avatar' => 'testimonials', 'video' => 'testimonials/videos'] as $field => $directory) {
                $file = $request->file($field);
                if ($file === null) {
                    continue;
                }
                $path = $file->store($directory, 'public');
                if (! $path) {
                    throw ValidationException::withMessages([
                        $field => 'Не удалось сохранить файл. Прикрепите его и попробуйте ещё раз.',
                    ]);
                }
                $paths[$field] = $path;
            }

            // Serialize submissions per student only after file I/O. Lock
            // the existing user row even if there is no pending review yet.
            $testimonial = DB::transaction(function () use ($user, $data, $paths): ?Testimonial {
                User::query()->lockForUpdate()->findOrFail($user->id);
                if ($this->pendingOf($user) !== null) {
                    return null;
                }

                $now = now();
                $testimonial = new Testimonial;
                $testimonial->forceFill([
                    'user_id' => $user->id,
                    'author_name' => $data['author_name'],
                    'city' => filled($data['city'] ?? null) ? $data['city'] : null,
                    'body' => $data['body'],
                    'rating' => $data['rating'] ?? null,
                    'avatar_path' => $paths['avatar'] ?? null,
                    'video_path' => $paths['video'] ?? null,
                    'media_url' => $data['media_url'] ?? null,
                    'is_visible' => false,
                    'is_featured' => false,
                    'show_on_login' => false,
                    'moderation_status' => Testimonial::STATUS_PENDING,
                    'publish_consent_at' => $now,
                    'submitted_at' => $now,
                ]);
                if (! $testimonial->save()) {
                    throw new RuntimeException('Testimonial save cancelled');
                }

                return $testimonial;
            });
        } catch (Throwable $e) {
            $disk->delete(array_values($paths));
            throw $e;
        }

        if ($testimonial === null) {
            $disk->delete(array_values($paths));

            return redirect()->route('student.testimonial.create');
        }

        // Уведомление — побочный эффект: его сбой не должен терять отзыв
        // (на драйвере sync джоба исполняется прямо здесь).
        try {
            NotifyTestimonialSubmittedJob::dispatch($testimonial->id);
        } catch (Throwable $e) {
            report($e);
            Log::warning('Отзыв студента сохранён, но уведомление админам не ушло', [
                'testimonial_id' => $testimonial->id,
            ]);
        }

        return redirect()->route('student.testimonial.create')
            ->with('status', 'Спасибо! Мы опубликуем отзыв после проверки.');
    }

    private function pendingOf(User $user): ?Testimonial
    {
        return Testimonial::query()
            ->where('user_id', $user->id)
            ->pending()
            ->latest('id')
            ->first();
    }
}
