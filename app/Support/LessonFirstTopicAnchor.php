<?php

declare(strict_types=1);

namespace App\Support;

final class LessonFirstTopicAnchor
{
    public static function id(string $lesson, string $key): string
    {
        // Keep the exact key, including non-Latin characters, in a fragment-safe token.
        return 'lesson-topic-'.bin2hex($lesson).'-'.bin2hex($key);
    }
}
