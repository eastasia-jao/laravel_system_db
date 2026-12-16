<?php

namespace Tests\Feature;

use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryOnlyDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_inventory_metrics_and_no_sales_sections(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office',
            'code' => 'INV-DASH',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $highStock = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'TOP-001',
            'name' => 'High Stock Paint',
            'stock' => 60,
            'damaged_stock' => 3,
            'status' => 'active',
        ]);
        $slowStock = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'SLOW-001',
            'name' => 'Slow Moving Brush',
            'stock' => 20,
            'damaged_stock' => 0,
            'status' => 'active',
        ]);
        ProductStockAllocation::create([
            'product_id' => $highStock->id,
            'online' => 10,
            'wholesale' => 5,
        ]);
        InventoryTransaction::create([
            'type' => 'restock',
            'store_hub_id' => $hub->id,
            'product_id' => $highStock->id,
            'quantity' => 12,
            'occurred_on' => '2026-12-10',
            'created_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-12-01',
            'to' => '2026-12-16',
        ]));

        $response->assertOk()
            ->assertSee('Inventory Dashboard')
            ->assertSee('Good stock')
            ->assertSee('Allocated stock')
            ->assertSee('Unallocated stock')
            ->assertSee('Damaged stock')
            ->assertSee('Top 10 Products')
            ->assertSee('Slow-Moving Items')
            ->assertSee('High Stock Paint')
            ->assertSee('Slow Moving Brush')
            ->assertDontSee('Daily Sales')
            ->assertDontSee('Weekly Sales')
            ->assertDontSee('Monthly Sales')
            ->assertDontSee('Quarterly Sales')
            ->assertDontSee('Yearly Sales')
            ->assertDontSee('Sales Channels');

        $this->assertSame(80, $response->viewData('inventoryOverview')['good_stock']);
        $this->assertSame(15, $response->viewData('inventoryOverview')['allocated_stock']);
        $this->assertSame(65, $response->viewData('inventoryOverview')['unallocated_stock']);
        $this->assertSame('High Stock Paint', $response->viewData('topInventoryProducts')->first()['name']);
        $this->assertSame('Slow Moving Brush', $response->viewData('slowInventoryItems')->items()[0]['name']);
    }
}
