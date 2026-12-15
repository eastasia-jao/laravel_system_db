<?php

namespace Tests\Feature;

use App\Models\StaffActivityLog;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\TrustedDeviceAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrustedDeviceApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_trusted_device_tokens_are_unique_per_account_instead_of_globally(): void
    {
        $uniqueIndexes = collect(Schema::getIndexes('trusted_devices'))
            ->filter(fn (array $index): bool => $index['unique'])
            ->pluck('columns');

        $this->assertTrue($uniqueIndexes->contains(['requested_by', 'token_hash']));
        $this->assertFalse($uniqueIndexes->contains(['token_hash']));
    }

    public function test_administrator_login_bypasses_device_approval(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->post('/login', [
            'username' => $admin->username,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false))
            ->assertCookieMissing(TrustedDevice::COOKIE_NAME);

        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertDatabaseMissing('staff_activity_logs', [
            'user_id' => $admin->id,
            'action_type' => 'trusted_device_requested',
        ]);

        $this->get(route('trusted-devices.index'))
            ->assertOk()
            ->assertSee('Trusted Devices');

        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('Device approval')
            ->assertSee('one-way hash');
    }

    public function test_administrator_already_waiting_for_approval_is_released_to_dashboard(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $device = TrustedDevice::create([
            'token_hash' => hash('sha256', 'legacy-pending-admin-device-token-that-is-long-enough'),
            'name' => 'Windows / Edge',
            'status' => TrustedDevice::STATUS_PENDING,
            'requested_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->withSession([
                'trusted_device_id' => $device->id,
                'requires_device_approval' => true,
            ])
            ->get(route('device-approval.pending'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('trusted_device_id')
            ->assertSessionMissing('requires_device_approval');

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_new_device_is_blocked_until_an_administrator_approves_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $secondAdmin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $inactiveAdmin = User::factory()->create(['role' => 'admin', 'status' => 'inactive']);
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $otherStaff = User::factory()->create(['role' => 'inventory_staff']);
        $adminDevice = $this->approvedDevice($admin, 'Admin PC');

        $this->post('/login', [
            'username' => $staff->username,
            'password' => 'password',
        ])->assertRedirect(route('device-approval.pending'))
            ->assertCookie(TrustedDevice::COOKIE_NAME);

        $pendingDevice = TrustedDevice::query()->where('status', TrustedDevice::STATUS_PENDING)->sole();
        foreach ([$admin, $secondAdmin] as $recipient) {
            $notification = $recipient->notifications()
                ->where('data->event', 'trusted_device_request')
                ->sole();
            $this->assertSame('Trusted device approval needed', $notification->data['title']);
            $this->assertSame(route('trusted-devices.index'), $notification->data['url']);
            $this->assertStringContainsString($staff->name, $notification->data['message']);
            $this->assertStringContainsString($pendingDevice->name, $notification->data['message']);
        }
        $this->assertSame(0, $inactiveAdmin->notifications()->count());
        $this->assertSame(0, $staff->notifications()->count());
        $this->assertSame(0, $otherStaff->notifications()->count());

        $adminFeed = $this->actingAs($admin)
            ->withSession(['trusted_device_id' => $adminDevice->id])
            ->getJson(route('notifications.feed'))
            ->assertOk();
        $this->assertStringContainsString('Trusted device approval needed', $adminFeed->json('html'));
        $this->assertStringContainsString('fa-shield-halved', $adminFeed->json('html'));

        $adminNotification = $admin->notifications()->where('data->event', 'trusted_device_request')->sole();
        $this->actingAs($admin)
            ->withSession(['trusted_device_id' => $adminDevice->id])
            ->get(route('notifications.read', $adminNotification))
            ->assertRedirect(route('trusted-devices.index'));
        $this->assertNotNull($adminNotification->fresh()->read_at);

        $this->get(route('trusted-devices.index'))
            ->assertOk()
            ->assertSee('id="trustedDeviceConfirmModal"', false)
            ->assertSee('modal-dialog modal-dialog-centered', false)
            ->assertSee('data-device-confirm', false)
            ->assertSee("tone === 'approve' ? 'fa-check'", false)
            ->assertSee('pendingForm.requestSubmit();', false)
            ->assertDontSee('fa-shield-circle-check', false)
            ->assertDontSee("confirm('Approve this device?')", false)
            ->assertDontSee("confirm('Reject this device request?')", false);

        $this->actingAs($staff)
            ->withSession(['trusted_device_id' => $pendingDevice->id, 'requires_device_approval' => true]);
        $this->get(route('dashboard'))->assertRedirect(route('device-approval.pending'));
        $this->get(route('device-approval.pending'))
            ->assertOk()
            ->assertSee('Waiting for administrator approval')
            ->assertSee('Device request #'.$pendingDevice->id);

        $this->actingAs($admin)
            ->withSession([
                'trusted_device_id' => $adminDevice->id,
                'requires_device_approval' => false,
            ])
            ->patch(route('trusted-devices.approve', $pendingDevice))
            ->assertRedirect();

        $this->assertSame(TrustedDevice::STATUS_APPROVED, $pendingDevice->fresh()->status);
        $this->assertSame($admin->id, $pendingDevice->fresh()->approved_by);
        $this->assertDatabaseHas('staff_activity_logs', [
            'user_id' => $admin->id,
            'action_type' => 'trusted_device_approved',
        ]);

        $this->actingAs($staff)
            ->withSession(['trusted_device_id' => $pendingDevice->id, 'requires_device_approval' => true])
            ->get(route('device-approval.pending'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_same_browser_requires_separate_approval_for_a_new_user(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $rawToken = 'same-browser-token-that-is-long-enough-for-trusted-device-registration';

        TrustedDevice::create([
            'token_hash' => hash('sha256', $rawToken),
            'name' => 'Shared Chrome Browser',
            'status' => TrustedDevice::STATUS_APPROVED,
            'requested_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        $cookies = [TrustedDevice::COOKIE_NAME => $rawToken];
        $this->withCookie(TrustedDevice::COOKIE_NAME, $rawToken)
            ->post('/login', [
                'username' => $staff->username,
                'password' => 'password',
            ])
            ->assertRedirect(route('device-approval.pending'))
            ->assertCookie(TrustedDevice::COOKIE_NAME);

        $pending = TrustedDevice::query()
            ->where('status', TrustedDevice::STATUS_PENDING)
            ->where('requested_by', $staff->id)
            ->sole();
        $this->assertNotSame((int) $admin->id, (int) $pending->requested_by);
    }

    public function test_switching_users_does_not_reapprove_an_already_approved_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $rawToken = 'shared-browser-token-for-account-switching-tests';

        TrustedDevice::create([
            'token_hash' => hash('sha256', $rawToken),
            'name' => 'Shared Chrome Browser',
            'status' => TrustedDevice::STATUS_APPROVED,
            'requested_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        $staffEnrollment = TrustedDeviceAccess::registerLogin(
            $this->trustedDeviceRequest($staff, $rawToken),
            $staff
        );
        $this->assertTrue($staffEnrollment['pending']);

        $staffEnrollment['device']->forceFill([
            'status' => TrustedDevice::STATUS_APPROVED,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ])->save();

        $staffRetry = TrustedDeviceAccess::registerLogin(
            $this->trustedDeviceRequest($staff, $rawToken),
            $staff
        );
        $adminRetry = TrustedDeviceAccess::registerLogin(
            $this->trustedDeviceRequest($admin, $rawToken),
            $admin
        );

        $this->assertFalse($staffRetry['pending']);
        $this->assertFalse($adminRetry['pending']);
        $this->assertNull($staffRetry['token']);
        $this->assertNull($adminRetry['token']);
    }

    public function test_retrying_the_same_pending_browser_does_not_duplicate_admin_notifications(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $this->approvedDevice($admin, 'Existing Admin PC');

        $firstRequest = $this->trustedDeviceRequest($staff);
        $firstEnrollment = TrustedDeviceAccess::registerLogin($firstRequest, $staff);

        $this->assertTrue($firstEnrollment['pending']);
        $this->assertNotNull($firstEnrollment['token']);
        $this->assertSame(1, $admin->notifications()->where('data->event', 'trusted_device_request')->count());

        $retryRequest = $this->trustedDeviceRequest($staff, $firstEnrollment['token']);
        $retryEnrollment = TrustedDeviceAccess::registerLogin($retryRequest, $staff);

        $this->assertTrue($retryEnrollment['pending']);
        $this->assertNull($retryEnrollment['token']);
        $this->assertSame($firstEnrollment['device']->id, $retryEnrollment['device']->id);
        $this->assertSame(1, $admin->notifications()->where('data->event', 'trusted_device_request')->count());
    }

    public function test_trusted_device_workspace_is_wide_scrollable_and_paginates_ten_devices(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $adminDevice = $this->approvedDevice($admin, 'Admin PC');

        foreach (range(1, 11) as $number) {
            TrustedDevice::create([
                'token_hash' => hash('sha256', 'pagination-device-'.$number),
                'name' => 'Warehouse Device '.$number,
                'status' => TrustedDevice::STATUS_PENDING,
                'requested_by' => $admin->id,
            ]);
        }

        $response = $this->actingAs($admin)
            ->withSession(['trusted_device_id' => $adminDevice->id])
            ->get(route('trusted-devices.index'));

        $response->assertOk()
            ->assertSee('trusted-devices-page', false)
            ->assertSee('max-width: 1650px !important; margin-inline: auto;', false)
            ->assertSee('trusted-devices-table-scroll', false)
            ->assertSee('trusted-devices-pagination', false)
            ->assertSee('Showing 1 to 10 of 12 devices')
            ->assertSee('Page 1 of 2')
            ->assertSee('Next');

        $devices = $response->viewData('devices');
        $this->assertSame(10, $devices->perPage());
        $this->assertSame(2, $devices->lastPage());
    }

    public function test_only_administrators_can_manage_device_requests(): void
    {
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $staffDevice = $this->approvedDevice($staff, 'Staff PC');
        $pending = TrustedDevice::create([
            'token_hash' => hash('sha256', 'pending-device-token-that-is-long-enough-for-testing'),
            'name' => 'Pending PC',
            'status' => TrustedDevice::STATUS_PENDING,
            'requested_by' => $staff->id,
        ]);

        $this->actingAs($staff)
            ->withSession(['trusted_device_id' => $staffDevice->id])
            ->get(route('trusted-devices.index'))
            ->assertForbidden();

        $this->actingAs($staff)
            ->withSession(['trusted_device_id' => $staffDevice->id])
            ->patch(route('trusted-devices.approve', $pending))
            ->assertForbidden();
    }

    public function test_revoked_device_is_signed_out_on_its_next_request(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $adminDevice = $this->approvedDevice($admin, 'Admin PC');
        $staffDevice = $this->approvedDevice($staff, 'Warehouse PC');

        $this->actingAs($admin)
            ->withSession(['trusted_device_id' => $adminDevice->id])
            ->patch(route('trusted-devices.revoke', $staffDevice))
            ->assertRedirect();

        $this->assertSame(TrustedDevice::STATUS_REVOKED, $staffDevice->fresh()->status);
        $this->assertTrue(StaffActivityLog::where('action_type', 'trusted_device_revoked')->exists());

        $this->actingAs($staff)
            ->withSession(['trusted_device_id' => $staffDevice->id])
            ->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('warning', 'This device is no longer authorized. Please contact the administrator.')
            ->assertCookieExpired(TrustedDevice::COOKIE_NAME);

        $this->assertGuest();
    }

    public function test_administrator_can_revoke_a_legacy_admin_device_record(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $device = $this->approvedDevice($admin, 'Legacy Admin PC');

        $this->actingAs($admin)
            ->withSession(['trusted_device_id' => $device->id])
            ->patch(route('trusted-devices.revoke', $device))
            ->assertRedirect()
            ->assertSessionHas('success', 'Device access revoked.');

        $this->assertSame(TrustedDevice::STATUS_REVOKED, $device->fresh()->status);
    }

    public function test_pending_user_can_give_the_device_a_recognizable_name(): void
    {
        $staff = User::factory()->create(['role' => 'inventory_staff']);
        $device = TrustedDevice::create([
            'token_hash' => hash('sha256', 'pending-device-name-token-that-is-long-enough'),
            'name' => 'Windows / Chrome',
            'status' => TrustedDevice::STATUS_PENDING,
            'requested_by' => $staff->id,
        ]);

        $this->actingAs($staff)
            ->withSession(['trusted_device_id' => $device->id, 'requires_device_approval' => true])
            ->patch(route('device-approval.name'), ['name' => 'Main Warehouse Computer'])
            ->assertRedirect();

        $this->assertSame('Main Warehouse Computer', $device->fresh()->name);
    }

    private function approvedDevice(User $user, string $name): TrustedDevice
    {
        return TrustedDevice::create([
            'token_hash' => hash('sha256', $name.'-approved-device-token-that-is-long-enough'),
            'name' => $name,
            'status' => TrustedDevice::STATUS_APPROVED,
            'requested_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);
    }

    private function trustedDeviceRequest(User $user, ?string $token = null): Request
    {
        $cookies = $token ? [TrustedDevice::COOKIE_NAME => $token] : [];
        $request = Request::create('/login', 'POST', [], $cookies, [], [
            'REMOTE_ADDR' => '10.20.30.40',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0',
        ]);
        $session = app('session')->driver();
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
