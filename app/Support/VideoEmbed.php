<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Парсер ссылок на видео в embed-URL и постеры.
 * Используется в карусели «Открытые занятия» на главной и в блоке cta_banner_block.
 * Поддерживает YouTube, RuTube, VK Video, Vimeo, Kinescope (H1451).
 *
 * Kinescope-пилот в плеере урока scoped отдельно: flag + course id
 * (см. KinescopePilot / config/video.php). Сам парсер URL всегда
 * распознаёт Kinescope-ссылки.
 */
final class VideoEmbed
{
    /**
     * Превращает «человеческую» ссылку в URL для iframe-плеера.
     * Возвращает null, если ссылка не распознана.
     */
    public static function embed(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        if ($id = self::youtubeId($url)) {
            return "https://www.youtube-nocookie.com/embed/{$id}?autoplay=1";
        }

        if ($id = self::rutubeId($url)) {
            // Сохраняем токен доступа ?p=... — без него непубличные ролики
            // вернут 403 в iframe.
            $access = '';
            if (preg_match('/[?&]p=([A-Za-z0-9_-]+)/i', $url, $pm)) {
                $access = '?p='.$pm[1];
            }

            return "https://rutube.ru/play/embed/{$id}{$access}";
        }

        if ($vk = self::vkVideoIds($url)) {
            [$oid, $vid] = $vk;

            return "https://vk.com/video_ext.php?oid={$oid}&id={$vid}&hd=2&autoplay=1";
        }

        if ($id = self::vimeoId($url)) {
            return "https://player.vimeo.com/video/{$id}?autoplay=1";
        }

        if ($id = self::kinescopeId($url)) {
            return "https://kinescope.io/embed/{$id}";
        }

        return null;
    }

    /** True when the URL is a recognised Kinescope watch/embed link. */
    public static function isKinescope(?string $url): bool
    {
        return self::kinescopeId($url) !== null;
    }

    /**
     * Постер для превью карточки. Возвращает URL картинки или null —
     * шаблон сам подставит fallback (обложку курса / placeholder).
     */
    public static function poster(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        if ($id = self::youtubeId($url)) {
            // 152-ФЗ: превью через свой сервер (VideoThumbController) — без IP посетителя в Google.
            return "/video-thumb/{$id}.jpg"; // маршрут video.thumb; без route() — класс чистый (unit-тесты без приложения)
        }

        // Для RuTube / VK / Vimeo постер достать без API-запроса нельзя.
        // Возвращаем null — карусель покажет fallback.
        return null;
    }

    private static function youtubeId(string $url): ?string
    {
        if (preg_match('/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?|shorts)\/|.*[?&]v=)|youtu\.be\/)([A-Za-z0-9_-]{11})(?=["&?\/\s#]|$)/i', $url, $m)) {
            // The legacy regexp also matches provider text embedded in a foreign URL.
            // Keep historical bare/protocol-relative YouTube links, but check their actual host.
            $legacyUrl = trim($url);
            $host = parse_url($legacyUrl, PHP_URL_HOST);
            if (! is_string($host) && ! str_contains($legacyUrl, '://')) {
                $host = parse_url('https://'.$legacyUrl, PHP_URL_HOST);
            }
            $host = strtolower((string) $host);
            if ($host === 'youtube.com' || str_ends_with($host, '.youtube.com')
                || $host === 'youtu.be' || str_ends_with($host, '.youtu.be')) {
                return $m[1];
            }
        }

        if (preg_match('~^https?://(?:www\.)?youtube-nocookie\.com/embed/([A-Za-z0-9_-]{11})/?(?:[?#].*)?$~iD', $url, $m)) {
            return $m[1];
        }

        // /live/{id} links to one broadcast; /@channel/live does not.
        if (preg_match('~^https?://(?:(?:www|m)\.)?youtube\.com/live/([a-z0-9_-]{11})/?(?:[?#].*)?$~iD', $url, $m)) {
            return $m[1];
        }

        return null;
    }

    private static function rutubeId(string $url): ?string
    {
        // Поддерживаем форматы ссылок:
        // - https://rutube.ru/video/{id}/
        // - https://rutube.ru/shorts/{id}/
        // - https://rutube.ru/play/embed/{id}/?p=...
        // A private watch URL uses a reserved segment before the actual video hash.
        if (preg_match('~rutube\.ru/(?:video|play/embed)/private(?:[/?#]|$)~i', $url)) {
            return preg_match('~rutube\.ru/(?:video|play/embed)/private/([a-f0-9]{32})(?=[/?#]|$)~i', $url, $m) ? $m[1] : null;
        }

        if (preg_match('/rutube\.ru\/(?:video|shorts|play\/embed)\/([a-zA-Z0-9_-]+)/i', $url, $m)) {
            return $m[1];
        }

        return null;
    }

    /** @return array{0:string,1:string}|null */
    private static function vkVideoIds(string $url): ?array
    {
        if (preg_match('/vk\.com\/(?:clip|video)(-?\d+)_(\d+)/i', $url, $m)) {
            return [$m[1], $m[2]];
        }

        return null;
    }

    private static function vimeoId(string $url): ?string
    {
        // Public player URLs generated by embed() must be accepted as
        // input too. Do not discard private or unrecognized query tokens.
        if (preg_match('~^https?://player\.vimeo\.com/video/([0-9]+)/?(?:\?autoplay=1)?$~iD', $url, $m)) {
            return $m[1];
        }

        if (preg_match('/vimeo\.com\/(\d+)/i', $url, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Kinescope video id from common URL shapes:
     * - https://kinescope.io/{id}
     * - https://kinescope.io/embed/{id}
     * - https://kinescope.io/video/{id}
     *
     * Rejects reserved first path segments (login, settings, …) so a mis-pasted
     * marketing URL never becomes a fake video id (H1451 true-redo harden).
     */
    public static function kinescopeId(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        // Delimiter ~ so # is free inside the char class (query/fragment boundary).
        if (! preg_match(
            '~kinescope\.io/(?:embed/|video/)?([A-Za-z0-9_-]{6,})(?:[/?#]|$)~i',
            $url,
            $m
        )) {
            return null;
        }

        $id = $m[1];
        $reserved = [
            'embed', 'video', 'login', 'signup', 'settings', 'dashboard',
            'account', 'pricing', 'docs', 'help', 'api', 'admin', 'app',
        ];
        if (in_array(strtolower($id), $reserved, true)) {
            return null;
        }

        return $id;
    }
}
