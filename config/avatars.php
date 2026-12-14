<?php

return [
    'enabled' => env('UNAVATAR_ENABLED', true),
    'key' => env('UNAVATAR_API_KEY'),
    'daily_limit' => (int) env('UNAVATAR_DAILY_LIMIT', 25),
    'disk' => env('AVATAR_DISK', env('FILESYSTEM_DISK', 'local')),
];
