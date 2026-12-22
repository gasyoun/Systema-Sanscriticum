<?php

declare(strict_types=1);

return [
    // Both operator steps are default-off and never enable student visibility or write READY.
    'xxxi_staging' => env('BUHLER_XXXI_CONDITIONS_ADMIN_STAGING', false),
    'xxxii_staging' => env('BUHLER_XXXII_CONDITIONS_ADMIN_STAGING', false),
    'xxxi_prepare' => env('BUHLER_XXXI_CONDITIONS_ADMIN_PREPARE', false),
    'xxxii_prepare' => env('BUHLER_XXXII_CONDITIONS_ADMIN_PREPARE', false),
];
