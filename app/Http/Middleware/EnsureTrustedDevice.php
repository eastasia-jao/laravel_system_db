<?php

namespace App\Http\Middleware;

use App\Models\TrustedDevice;
use App\Support\ActiveUserSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureTrustedDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isAdmin()) {
            $request->session()->forget(['trusted_device_id', 'requires_device_approval']);

            return $next($request);
        }

        // Sessions that existed before this feature was deployed remain valid until
        // their normal logout/idle timeout. Every subsequent login is enrolled.
        if (! $request->session()->has('trusted_device_id')) {
            return $next($request);
        }

        $device = TrustedDevice::find($request->session()->get('trusted_device_id'));
        if ($device && (int) $device->requested_by !== (int) $request->user()?->id) {
            $device = null;
        }
        if ($device?->isApproved()) {
            $request->session()->put('requires_device_approval', false);

            return $next($request);
        }

        if ($device && $device->status === TrustedDevice::STATUS_PENDING) {
            $request->session()->put('requires_device_approval', true);

            return redirect()->route('device-approval.pending');
        }

        if ($request->user()) {
            ActiveUserSession::release(
                (int) $request->user()->id,
                (string) $request->session()->get('active_user_session_token')
            );
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('warning', 'This device is no longer authorized. Please contact the administrator.')
            ->withoutCookie(TrustedDevice::COOKIE_NAME);
    }
}
