<?php

namespace Strimoid\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

class VerifyCsrfToken extends PreventRequestForgery
{
    /** @var array */
    protected $except = ['oauth2/', 'api/', 'pusher/'];
}
