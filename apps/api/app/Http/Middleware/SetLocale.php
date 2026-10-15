<?php

namespace App\Http\Middleware;

use Closure;

class SetLocale
{
    public function handle($request, Closure $next)
    {
        $acceptLanguage = $request->header('Accept-Language', 'en');
        $locale = substr($acceptLanguage, 0, 2);

        $supportedLocales = ['fr', 'en', 'pt'];
        if (in_array($locale, $supportedLocales)) {
            app()->setLocale($locale);
        } else {
            app()->setLocale('en');
        }

        return $next($request);
    }
}