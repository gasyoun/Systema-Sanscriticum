<?php

declare(strict_types=1);

namespace App\Support\MiniApp;

/**
 * Контекст текущего запуска из мессенджера. Создаётся middleware'ом
 * ResolveMiniPlatform из сессии; null вне мини-приложения.
 */
final readonly class MiniContext
{
    public function __construct(public Platform $platform) {}
}
