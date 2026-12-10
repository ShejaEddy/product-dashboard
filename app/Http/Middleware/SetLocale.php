<?php

namespace App\Http\Middleware;

use App\Services\Workspace;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale', Workspace::preference('locale', 'en'));
        app()->setLocale(in_array($locale, ['en', 'de'], true) ? $locale : 'en');
        Carbon::setLocale(app()->getLocale());

        return $next($request);
    }
}
