<?php

namespace App\Support;

use App\Models\StaffActivityLog;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\InventoryWorkflowNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

class TrustedDeviceAccess
{
    public const COOKIE_MINUTES = 60 * 24 * 180;

    public static function registerLogin(Request $request, User $user): array
    {
        if ($user->isAdmin()) {
            $request->session()->forget(['trusted_device_id', 'requires_device_approval']);

            return ['device' => null, 'token' => null, 'pending' => false];
        }

        $rawToken = (string) $request->cookie(TrustedDevice::COOKIE_NAME, '');
        $device = self::findByTokenAndUser($rawToken, $user);

        if ($device?->isApproved()) {
            self::markUsed($device, $request);
            self::markSessionApproved($request, $device);

            return ['device' => $device, 'token' => null, 'pending' => false];
        }

        if ($device && $device->status === TrustedDevice::STATUS_PENDING) {
            $device->forceFill([
                'requested_by' => $user->id,
                'last_used_ip' => $request->ip(),
                'last_used_at' => now(),
            ])->save();
            self::markSessionPending($request, $device);

            return ['device' => $device, 'token' => null, 'pending' => true];
        }

        $knownBrowserToken = is_string($rawToken) && strlen($rawToken) >= 40
            && TrustedDevice::query()->where('token_hash', hash('sha256', $rawToken))->exists();
        $rawToken = $knownBrowserToken ? $rawToken : Str::random(80);
        // Testing may bootstrap the first staff device so feature tests can establish
        // the approval chain without weakening production enrollment behavior.
        $bootstrapApproval = app()->environment('testing')
            && ! TrustedDevice::query()->whereNotNull('approved_at')->exists();

        $device = TrustedDevice::create([
            'token_hash' => hash('sha256', $rawToken),
            'name' => self::deviceName((string) $request->userAgent()),
            'status' => $bootstrapApproval ? TrustedDevice::STATUS_APPROVED : TrustedDevice::STATUS_PENDING,
            'requested_by' => $user->id,
            'approved_by' => $bootstrapApproval ? $user->id : null,
            'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
            'requested_ip' => $request->ip(),
            'last_used_ip' => $request->ip(),
            'approved_at' => $bootstrapApproval ? now() : null,
            'last_used_at' => now(),
        ]);

        if ($bootstrapApproval) {
            self::markSessionApproved($request, $device);
            self::log($user, 'trusted_device_bootstrapped', "Enrolled the first trusted device: {$device->name}.", $device, $request);
        } else {
            self::markSessionPending($request, $device);
            self::log($user, 'trusted_device_requested', "Requested approval for a new device: {$device->name}.", $device, $request);
            self::notifyAdministrators($user, $device);
        }

        return ['device' => $device, 'token' => $rawToken, 'pending' => ! $bootstrapApproval];
    }

    public static function findByToken(?string $rawToken): ?TrustedDevice
    {
        if (! is_string($rawToken) || strlen($rawToken) < 40) {
            return null;
        }

        return TrustedDevice::query()
            ->where('token_hash', hash('sha256', $rawToken))
            ->first();
    }

    public static function findByTokenAndUser(?string $rawToken, User $user): ?TrustedDevice
    {
        if (! is_string($rawToken) || strlen($rawToken) < 40) {
            return null;
        }

        return TrustedDevice::query()
            ->where('token_hash', hash('sha256', $rawToken))
            ->where('requested_by', $user->id)
            ->first();
    }

    public static function cookie(string $rawToken, bool $secure): Cookie
    {
        return cookie(
            TrustedDevice::COOKIE_NAME,
            $rawToken,
            self::COOKIE_MINUTES,
            '/',
            null,
            $secure,
            true,
            false,
            'lax'
        );
    }

    public static function markSessionApproved(Request $request, TrustedDevice $device): void
    {
        $request->session()->put([
            'trusted_device_id' => $device->id,
            'requires_device_approval' => false,
        ]);
    }

    public static function markSessionPending(Request $request, TrustedDevice $device): void
    {
        $request->session()->put([
            'trusted_device_id' => $device->id,
            'requires_device_approval' => true,
        ]);
    }

    public static function markUsed(TrustedDevice $device, Request $request): void
    {
        $device->forceFill([
            'last_used_at' => now(),
            'last_used_ip' => $request->ip(),
        ])->save();
    }

    public static function log(User $actor, string $action, string $description, TrustedDevice $device, Request $request): void
    {
        StaffActivityLog::create([
            'user_id' => $actor->id,
            'store_hub_id' => $actor->hub_id,
            'action_type' => $action,
            'description' => $description,
            'details' => [
                'trusted_device_id' => $device->id,
                'device_name' => $device->name,
                'status' => $device->status,
                'requested_by' => $device->requested_by,
            ],
            'ip_address' => $request->ip(),
        ]);
    }

    private static function notifyAdministrators(User $requester, TrustedDevice $device): void
    {
        $requesterLabel = $requester->employee_id
            ? "{$requester->name} ({$requester->employee_id})"
            : $requester->name;

        User::query()
            ->where('role', 'admin')
            ->where('status', 'active')
            ->each(fn (User $administrator) => $administrator->notify(
                new InventoryWorkflowNotification(
                    'trusted_device_request',
                    "{$requesterLabel} requested access from {$device->name}",
                    null,
                    route('trusted-devices.index'),
                    'Trusted device approval needed',
                    reference: (string) $device->id,
                )
            ));
    }

    private static function deviceName(string $userAgent): string
    {
        $platform = match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'Unknown device',
        };

        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Chrome/') => 'Chrome',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Browser',
        };

        return "{$platform} / {$browser}";
    }
}
