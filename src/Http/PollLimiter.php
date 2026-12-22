<?php

namespace Tey\Docket\Http;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;

/**
 * Throttles polls on `docket.limiter_store` when one is set, else on the app's default limiter (the default cache store).
 *
 * @internal
 */
final class PollLimiter
{
    /** Refuses with 429 and Retry-After once `$attempts` polls fell inside the window, then counts this one. */
    public static function hit(string $key, int $attempts, int $seconds): void
    {
        $store = config('docket.limiter_store');
        $limiter = is_string($store) && $store !== '' ? new RateLimiter(Cache::store($store)) : app(RateLimiter::class);

        abort_if($limiter->tooManyAttempts($key, $attempts), 429, '', ['Retry-After' => (string) $limiter->availableIn($key)]);
        $limiter->increment($key, $seconds);
    }
}
