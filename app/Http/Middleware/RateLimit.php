<?php

namespace Strimoid\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class RateLimit
{
    public function __construct(protected RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        if ($this->isEnabledFor($request)) {
            $limit = 25; // request limit
            $time = 10 * 60; // ban time in seconds
            $key = 'rate-limit:' . sha1($request->ip() . '|' . $request->path());

            if ($this->limiter->tooManyAttempts($key, $limit)) {
                throw new TooManyRequestsHttpException($time, 'Rate limit exceed.');
            }

            $this->limiter->hit($key, $time);
        }

        return $next($request);
    }

    protected function isEnabledFor(Request $request): bool
    {
        // Limit only POST requests
        if ($request->getMethod() !== 'POST') {
            return false;
        }

        // Disable throttle limit for voting
        if ($request->is('ajax/vote/')) {
            return false;
        }

        return true;
    }
}
