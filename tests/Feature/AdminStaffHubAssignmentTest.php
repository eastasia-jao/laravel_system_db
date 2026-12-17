<?php

namespace Tests\Feature;

use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminStaffHubAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_staff_account_is_created_without_a_store_branch(): void
    {
        $systemAdmin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($systemAdmin)->post(route('users.store'), [
            'employee_id' => 'ACADMIN2',
            'first_name' => 'Second',
            'last_name' => 'Admin',
            'mobile_number' => '09171234567',
            'password' => 'StrongPass1!',
            'password_confirmation' => 'StrongPass1!',
            'role' => 'admin',
        ]);

        $response->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'New staff account created successfully.');

        $createdAdmin = User::where('employee_id', 'ACADMIN2')->firstOrFail();
        $this->assertSame('admin', $createdAdmin->role);
        $this->assertNull($createdAdmin->hub_id);
    }

    public function test_changing_staff_to_admin_clears_the_existing_store_branch(): void
    {
        $systemAdmin = User::factory()->create(['role' => 'admin']);
        $hub = StoreHub::create([
            'name' => 'BGC Branch',
            'code' => 'BGC-ADMIN-TEST',
            'status' => 'active',
            'is_head_office' => false,
        ]);
        $staff = User::factory()->create([
            'name' => 'Branch Staff',
            'employee_id' => 'ACSTAFF1',
            'username' => 'ACSTAFF1',
            'mobile_number' => '09170000000',
            'role' => 'inventory_staff',
            'hub_id' => $hub->id,
        ]);

        $response = $this->actingAs($systemAdmin)->putJson(route('users.update', $staff), [
            'employee_id' => 'ACSTAFF1',
            'first_name' => 'Branch',
            'last_name' => 'Staff',
            'mobile_number' => '09170000000',
            'role' => 'admin',
        ]);

        $response->assertOk()
            ->assertJson(['success' => 'Staff account updated successfully.']);

        $staff->refresh();
        $this->assertSame('admin', $staff->role);
        $this->assertNull($staff->hub_id);
        $this->assertSame([], $staff->sales_channels ?? []);
        $this->assertCount(0, $staff->assignedStoreHubs);
    }

    public function test_admin_role_rejects_a_submitted_store_branch(): void
    {
        $systemAdmin = User::factory()->create(['role' => 'admin']);
        $hub = StoreHub::create([
            'name' => 'MOA Branch',
            'code' => 'MOA-ADMIN-TEST',
            'status' => 'active',
            'is_head_office' => false,
        ]);

        $response = $this->actingAs($systemAdmin)
            ->from(route('users.index'))
            ->post(route('users.store'), [
                'employee_id' => 'ACADMIN3',
                'first_name' => 'Invalid',
                'last_name' => 'Admin',
                'mobile_number' => '09171234568',
                'password' => 'StrongPass1!',
                'password_confirmation' => 'StrongPass1!',
                'role' => 'admin',
                'hub_id' => $hub->id,
            ]);

        $response->assertRedirect(route('users.index'))
            ->assertSessionHasErrors('hub_id');
        $this->assertDatabaseMissing('users', ['employee_id' => 'ACADMIN3']);
    }
}
