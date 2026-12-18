<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductBulkDeactivateTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_staff_can_deactivate_multiple_selected_products(): void
    {
        $hub = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-BULK', 'status' => 'active', 'is_head_office' => true]);
        $first = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'BULK-1', 'name' => 'First Product', 'stock' => 10, 'status' => 'active']);
        $second = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'BULK-2', 'name' => 'Second Product', 'stock' => 10, 'status' => 'active']);
        $alreadyInactive = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'BULK-3', 'name' => 'Inactive Product', 'stock' => 10, 'status' => 'inactive']);
        $untouched = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'BULK-4', 'name' => 'Untouched Product', 'stock' => 10, 'status' => 'active']);
        $staff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);

        $page = $this->actingAs($staff)->get(route('products.index', ['hub_id' => $hub->id]));
        $page->assertOk()
            ->assertSee('Select Rows Mode')
            ->assertSee('id="bulkStatusBtn"', false)
            ->assertSee('Change Status')
            ->assertDontSee('id="bulkActivateBtn"', false)
            ->assertDontSee('id="bulkDeactivateBtn"', false)
            ->assertDontSee('id="bulkDeleteBtn"', false);

        $this->post(route('products.bulk-deactivate'), [
            'product_ids' => [$first->id, $second->id, $alreadyInactive->id],
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('inactive', $first->fresh()->status);
        $this->assertSame('inactive', $second->fresh()->status);
        $this->assertSame('inactive', $alreadyInactive->fresh()->status);
        $this->assertSame('active', $untouched->fresh()->status);
    }

    public function test_inventory_staff_can_activate_multiple_selected_products(): void
    {
        $hub = StoreHub::create(['name' => 'Activation Office', 'code' => 'HO-ACTIVATE', 'status' => 'active', 'is_head_office' => true]);
        $first = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'ACTIVATE-1', 'name' => 'First Inactive Product', 'stock' => 10, 'status' => 'inactive']);
        $second = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'ACTIVATE-2', 'name' => 'Second Inactive Product', 'stock' => 10, 'status' => 'inactive']);
        $alreadyActive = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'ACTIVATE-3', 'name' => 'Active Product', 'stock' => 10, 'status' => 'active']);
        $untouched = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'ACTIVATE-4', 'name' => 'Untouched Inactive Product', 'stock' => 10, 'status' => 'inactive']);
        $staff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);

        $this->actingAs($staff)
            ->post(route('products.bulk-activate'), [
                'product_ids' => [$first->id, $second->id, $alreadyActive->id],
            ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('active', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertSame('active', $alreadyActive->fresh()->status);
        $this->assertSame('inactive', $untouched->fresh()->status);
    }

    public function test_sales_staff_cannot_bulk_deactivate_products(): void
    {
        $hub = StoreHub::create(['name' => 'Branch', 'code' => 'BR-BULK', 'status' => 'active']);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'BULK-DENIED', 'name' => 'Protected Product', 'stock' => 10, 'status' => 'active']);
        $salesStaff = User::factory()->create(['role' => 'sales_associate', 'hub_id' => $hub->id]);

        $this->actingAs($salesStaff)
            ->post(route('products.bulk-deactivate'), ['product_ids' => [$product->id]])
            ->assertForbidden();

        $this->actingAs($salesStaff)
            ->post(route('products.bulk-activate'), ['product_ids' => [$product->id]])
            ->assertForbidden();

        $this->assertSame('active', $product->fresh()->status);
    }
}
