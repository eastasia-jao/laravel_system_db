<?php

namespace App\Http\Controllers;

use App\Models\TrustedDevice;
use App\Support\ActiveUserSession;
use App\Support\TrustedDeviceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class TrustedDeviceController extends Controller
{
    public function pending(Request $request): View|RedirectResponse
    {
        if ($request->user()->isAdmin()) {
            $request->session()->forget(['trusted_device_id', 'requires_device_approval']);

            return redirect()->route('dashboard');
        }

        $device = TrustedDevice::find($request->session()->get('trusted_device_id'));
        if ($device && (int) $device->requested_by !== (int) $request->user()->id) {
            return $this->endUnauthorizedSession($request);
        }

        if ($device?->isApproved()) {
            TrustedDeviceAccess::markSessionApproved($request, $device);
            TrustedDeviceAccess::markUsed($device, $request);

            return redirect()->route('dashboard')->with('success', 'This device has been approved.');
        }

        if (! $device || $device->status !== TrustedDevice::STATUS_PENDING) {
            return $this->endUnauthorizedSession($request);
        }

        ActiveUserSession::refresh(
            (int) $request->user()->id,
            (string) $request->session()->get('active_user_session_token')
        );

        return view('auth.device-approval-pending', compact('device'));
    }

    public function updateName(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);
        $device = TrustedDevice::findOrFail($request->session()->get('trusted_device_id'));
        abort_unless($device->status === TrustedDevice::STATUS_PENDING, 409);

        $device->update(['name' => trim($data['name'])]);

        return back()->with('success', 'Device name updated.');
    }

    public function index(): View
    {
        $devices = TrustedDevice::query()
            ->with(['requester:id,name,employee_id', 'approver:id,name'])
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 WHEN 'revoked' THEN 2 ELSE 3 END")
            ->latest('updated_at')
            ->paginate(10)
            ->withQueryString();

        return view('trusted-devices.index', compact('devices'));
    }

    public function approve(Request $request, TrustedDevice $trustedDevice): RedirectResponse
    {
        abort_unless($trustedDevice->status === TrustedDevice::STATUS_PENDING, 409, 'Only pending devices can be approved.');

        $trustedDevice->forceFill([
            'status' => TrustedDevice::STATUS_APPROVED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'rejected_at' => null,
            'revoked_at' => null,
        ])->save();

        TrustedDeviceAccess::log(
            $request->user(),
            'trusted_device_approved',
            "Approved trusted device: {$trustedDevice->name}.",
            $trustedDevice,
            $request
        );

        return back()->with('success', 'Device approved successfully.');
    }

    public function reject(Request $request, TrustedDevice $trustedDevice): RedirectResponse
    {
        abort_unless($trustedDevice->status === TrustedDevice::STATUS_PENDING, 409, 'Only pending devices can be rejected.');

        $trustedDevice->forceFill([
            'status' => TrustedDevice::STATUS_REJECTED,
            'approved_by' => $request->user()->id,
            'rejected_at' => now(),
        ])->save();

        TrustedDeviceAccess::log(
            $request->user(),
            'trusted_device_rejected',
            "Rejected device request: {$trustedDevice->name}.",
            $trustedDevice,
            $request
        );

        return back()->with('success', 'Device request rejected.');
    }

    public function revoke(Request $request, TrustedDevice $trustedDevice): RedirectResponse
    {
        abort_unless($trustedDevice->isApproved(), 409, 'Only approved devices can be revoked.');

        if ((int) $request->session()->get('trusted_device_id') === $trustedDevice->id) {
            return back()->with('error', 'You cannot revoke the device you are currently using. Use another approved device.');
        }

        $trustedDevice->forceFill([
            'status' => TrustedDevice::STATUS_REVOKED,
            'approved_by' => $request->user()->id,
            'revoked_at' => now(),
        ])->save();

        TrustedDeviceAccess::log(
            $request->user(),
            'trusted_device_revoked',
            "Revoked trusted device: {$trustedDevice->name}.",
            $trustedDevice,
            $request
        );

        return back()->with('success', 'Device access revoked.');
    }

    private function endUnauthorizedSession(Request $request): RedirectResponse
    {
        ActiveUserSession::release(
            (int) $request->user()->id,
            (string) $request->session()->get('active_user_session_token')
        );
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('warning', 'This device request was rejected or revoked. Please contact the administrator.')
            ->withoutCookie(TrustedDevice::COOKIE_NAME);
    }
}
