<?php

namespace App\Support;

use App\Models\Lesson;
use App\Models\Schedule;
use Illuminate\Support\Carbon;

class BeginnerPilotOffer
{
    public static function forView(): array
    {
        $lesson = Lesson::query()->whereKey(config('beginner_pilot.preview_lesson_id'))
            ->where('is_free', true)->where('is_published', true)->first();
        $previewUrl = null;
        if ($lesson) {
            foreach ([$lesson->rutube_url, $lesson->youtube_url] as $candidate) {
                $host = parse_url((string) $candidate, PHP_URL_HOST);
                $shortYoutube = $host === 'youtu.be'
                    && preg_match('~^/[A-Za-z0-9_-]{11}$~D', (string) parse_url((string) $candidate, PHP_URL_PATH));
                if (parse_url((string) $candidate, PHP_URL_SCHEME) === 'https'
                    && (in_array($host, ['rutube.ru', 'www.youtube.com', 'youtube.com'], true) || $shortYoutube)) {
                    if ($watchUrl = self::recordingWatchUrl($candidate)) {
                        $previewUrl = $watchUrl;
                        break;
                    }
                }
            }
        }

        $videoId = (string) config('beginner_pilot.preview_youtube_id');
        $clipUrl = $lesson && preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId)
            && self::matchesPinnedYoutube($lesson->youtube_url, $videoId)
            ? 'https://www.youtube-nocookie.com/embed/'.$videoId.'?start='.(int) config('beginner_pilot.preview_start_seconds').'&end='.(int) config('beginner_pilot.preview_end_seconds').'&rel=0'
            : null;

        $available = self::registrationAvailable();
        $sessionScheduled = self::supportAvailable();

        $schedule = $sessionScheduled ? Schedule::find(config('marathon.schedule_id')) : null;

        return [
            'previewUrl' => $previewUrl,
            'previewPlatform' => $previewUrl ? (parse_url($previewUrl, PHP_URL_HOST) === 'rutube.ru' ? 'RuTube' : 'YouTube') : null,
            'clipUrl' => $clipUrl,
            'clipWatchUrl' => $clipUrl ? 'https://www.youtube.com/watch?v='.$videoId.'&t='.(int) config('beginner_pilot.preview_start_seconds').'s' : null,
            'previewTitle' => $previewUrl ? $lesson->title : null,
            'price' => (int) config('marathon.paid_track_price'),
            'supportAvailable' => $available,
            'sessionScheduled' => $sessionScheduled,
            'scheduleLabel' => $sessionScheduled
                ? $schedule->start->timezone('Europe/Moscow')->format('d.m.Y H:i')
                    .'–'.$schedule->end->timezone('Europe/Moscow')->format('H:i').' мск'
                : null,
        ];
    }

    private static function recordingWatchUrl(?string $url): ?string
    {
        $parts = parse_url((string) $url);

        // After the existing scheme/host check, identify the individual video.
        // A homepage or a playlist
        // is not a full recording of this lesson just because its host matches.
        $embed = VideoEmbed::embed($url);
        if ($embed === null) {
            return null;
        }
        $videoId = basename((string) parse_url($embed, PHP_URL_PATH));
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '';
        $embedHost = parse_url($embed, PHP_URL_HOST);

        if ($host === 'rutube.ru' && $embedHost === 'rutube.ru') {
            return in_array(rtrim($path, '/'), ['/video/'.$videoId, '/shorts/'.$videoId, '/play/embed/'.$videoId], true)
                ? $url : null;
        }
        if ($embedHost !== 'www.youtube-nocookie.com') {
            return null;
        }
        if ($host === 'youtu.be') {
            return $path === '/'.$videoId ? $url : null;
        }

        parse_str($parts['query'] ?? '', $query);
        if ($path === '/watch') {
            return ($query['v'] ?? null) === $videoId ? $url : null;
        }
        if (in_array(rtrim($path, '/'), ['/live/'.$videoId, '/shorts/'.$videoId], true)) {
            return $url;
        }
        if (! in_array(rtrim($path, '/'), ['/embed/'.$videoId, '/v/'.$videoId, '/e/'.$videoId], true)) {
            return null;
        }

        // The full recording opens on its normal watch page, not another iframe.
        $watchQuery = ['v' => $videoId];
        $offset = $query['start'] ?? $query['t'] ?? null;
        if (is_string($offset) && $offset !== '') {
            $watchQuery['t'] = ctype_digit($offset) ? $offset.'s' : $offset;
        }

        return 'https://www.youtube.com/watch?'.http_build_query($watchQuery, '', '&', PHP_QUERY_RFC3986);
    }

    private static function matchesPinnedYoutube(?string $url, string $videoId): bool
    {
        if ($url === 'https://www.youtube.com/embed/'.$videoId) {
            return true;
        }

        $parts = parse_url((string) $url);
        if (($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'youtu.be') {
            return ($parts['path'] ?? null) === '/'.$videoId;
        }
        if (($parts['scheme'] ?? null) !== 'https'
            || ! in_array($parts['host'] ?? null, ['www.youtube.com', 'youtube.com'], true)
            || ($parts['path'] ?? null) !== '/watch') {
            return false;
        }

        parse_str($parts['query'] ?? '', $query);

        return ($query['v'] ?? null) === $videoId;
    }

    public static function supportAvailable(): bool
    {
        $schedule = Schedule::find(config('marathon.schedule_id'));

        return (bool) ($schedule && $schedule->start?->isFuture()
            && $schedule->end && $schedule->end->gt($schedule->start)
            && str_starts_with((string) $schedule->link, 'https://')
            && (int) config('beginner_pilot.staffed_schedule_id') === $schedule->id
            && filled(config('beginner_pilot.staffing_confirmed_at'))
            && config('beginner_pilot.staffed_schedule_start') === $schedule->start->toIso8601String()
            && config('beginner_pilot.staffed_schedule_end') === $schedule->end->toIso8601String());
    }

    public static function registrationCutoff(): ?Carbon
    {
        $schedule = Schedule::find(config('marathon.schedule_id'));

        return $schedule?->start?->copy()->timezone('Europe/Moscow')->startOfDay()->subDays(2);
    }

    public static function registrationAvailable(): bool
    {
        return self::supportAvailable()
            && now()->diffInMinutes(self::registrationCutoff(), false) >= 1;
    }
}
