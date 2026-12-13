<?php

declare(strict_types=1);

namespace App\Support\MiniApp;

/**
 * Проверенные данные запуска. Появляются ТОЛЬКО из верификаторов —
 * конструировать руками в бизнес-коде нельзя.
 */
final readonly class LaunchData
{
    public function __construct(
        public Platform $platform,
        public string $externalId,
        public ?int $authDate,
        public ?string $queryId,
        public ?string $startParam,
    ) {}
}
