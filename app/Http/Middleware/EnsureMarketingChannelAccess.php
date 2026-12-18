<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMarketingChannelAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user?->role === 'sales_marketing_staff', 403);
        abort_if(collect($user->sales_channels ?? [])->filter()->isEmpty(), 403, 'No sales channel is assigned to this account.');

        return $next($request);
    }
}
