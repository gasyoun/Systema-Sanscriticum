<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Support\VideoEmbed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * 152-ФЗ: превью YouTube со своего сервера. Раньше карточки ссылались прямо
 * на img.youtube.com — и Google получал IP каждого посетителя страницы.
 * Теперь картинку один раз скачивает сервер (его IP, не посетителя),
 * кладёт в storage/app/public/video-thumbs и дальше отдаёт из кэша.
 */
class VideoThumbController extends Controller
{
    private const DIR = 'video-thumbs';

    public function show(string $id): Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{11}$/', $id) === 1, 404);

        $disk = Storage::disk('public');
        $path = self::DIR.'/'.$id.'.jpg';

        $bytes = $disk->exists($path) ? $disk->get($path) : null;
        if (! is_string($bytes) || $bytes === '') {
            try {
                $res = Http::connectTimeout(2)->timeout(4)->get("https://img.youtube.com/vi/{$id}/hqdefault.jpg");
            } catch (ConnectionException) {
                $res = null;
            }

            $bytes = $res?->ok() && str_starts_with((string) $res->header('Content-Type'), 'image/jpeg')
                ? $res->body() : '';
            if ($res === null || $res->serverError() || in_array($res->status(), [403, 429], true)) {
                $bytes = $this->mirrorPoster($id);
            }
            abort_unless(is_string($bytes) && $bytes !== '', 404);
            $disk->put($path, $bytes);
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=2592000, immutable',
        ]);
    }

    /** Only use the matching public lesson's mirror, never a visitor-supplied URL. */
    private function mirrorPoster(string $id): ?string
    {
        $poster = "/video-thumb/{$id}.jpg";
        $lesson = Lesson::shownOnMain()->whereNotNull('rutube_url')
            ->get(['youtube_url', 'video_url', 'rutube_url'])
            ->first(fn (Lesson $lesson) => (VideoEmbed::poster($lesson->youtube_url) ?? VideoEmbed::poster($lesson->video_url)) === $poster);
        if (! preg_match('~^https://rutube\.ru/(?:video|play/embed|shorts)/([a-f0-9]{32})/?(?:\?[^#]*)?$~iD', (string) $lesson?->rutube_url, $match)) {
            return null;
        }

        try {
            $meta = Http::withoutRedirecting()->timeout(3)->get("https://rutube.ru/api/video/{$match[1]}/thumbnail/");
            $url = $meta->ok() ? $meta->json('url') : null;
            if (! is_string($url) || ! preg_match('~^https://pic\.rtbcdn\.ru/video/[a-zA-Z0-9/_-]+\.jpg$~D', $url)) {
                return null;
            }
            $image = Http::withoutRedirecting()->timeout(4)->get($url);

            return $image->ok() && str_starts_with($image->body(), "\xff\xd8\xff") ? $image->body() : null;
        } catch (ConnectionException) {
            return null;
        }
    }
}
