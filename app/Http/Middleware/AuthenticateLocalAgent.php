<?php

namespace App\Http\Middleware;

use App\Services\Workspace;
use Closure;
use Illuminate\Http\Request;

class AuthenticateLocalAgent
{
    public function handle(Request $request, Closure $next)
    {
        $hash = Workspace::preference('local_agent_token_hash', '');
        if ($request->hasHeader('Origin')) {
            return response()->json(['code' => 'AGENT_BROWSER_DENIED', 'message' => 'Agent callbacks are not a browser API.'], 403);
        }
        if (! $hash || ! $request->bearerToken() || ! hash_equals($hash, hash('sha256', $request->bearerToken()))) {
            return response()->json(['code' => 'AGENT_AUTH_REQUIRED', 'message' => 'A paired local companion is required.'], 401);
        }

        return $next($request);
    }
}
