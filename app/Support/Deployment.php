<?php

namespace App\Support;

/**
 * Whether this install is reachable by others, as opposed to a laptop demo.
 *
 * An https:// APP_URL counts even when APP_ENV was left at the docker-compose
 * default of "local".
 */
final class Deployment
{
    public static function isPublic(): bool
    {
        return app()->environment('production')
            || str_starts_with((string) config('app.url'), 'https://');
    }
}
