<?php

declare(strict_types=1);

return [
    // Independent of staging, PREPARE and membership: deploying code never releases assets.
    'runtime_enabled' => env('BUHLER_PUPIL_SUPPLEMENTS_ENABLED', false),
];
