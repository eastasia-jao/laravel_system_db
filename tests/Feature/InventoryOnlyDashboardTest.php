<?php

namespace Tests\Feature;

use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryOnlyDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_inventory_metrics_and_empty_report_panels(): void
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
            ->assertSee('<title>Dashboard | Art Caravan Inventory</title>', false)
            ->assertSee('rel="manifest"', false)
            ->assertSee('Inventory Dashboard')
            ->assertSee('Good stock')
            ->assertSee('Allocated stock')
            ->assertSee('Unallocated stock')
            ->assertSee('Damaged stock')
            ->assertSee('Top 10 Sold Items')
            ->assertSee('Slow-Moving Items')
            ->assertSee('Total sold')
            ->assertSee('Sold (90d)')
            ->assertDontSee('Top 10 Products')
            ->assertDontSee('Daily Sales')
            ->assertDontSee('Weekly Sales')
            ->assertDontSee('Monthly Sales')
            ->assertDontSee('Quarterly Sales')
            ->assertDontSee('Yearly Sales')
            ->assertDontSee('Sales Channels');

        $this->assertSame(80, $response->viewData('inventoryOverview')['good_stock']);
        $this->assertSame(15, $response->viewData('inventoryOverview')['allocated_stock']);
        $this->assertSame(65, $response->viewData('inventoryOverview')['unallocated_stock']);
        $this->assertCount(0, $response->viewData('topSoldProducts'));
        $this->assertSame(0, $response->viewData('slowReportSummary')['slow']);
    }

    public function test_dashboard_ranks_sold_products_and_classifies_slow_stock_by_last_sale(): void
    {
        $hub = StoreHub::create([
            'name' => 'Movement Reports',
            'code' => 'MOVEMENT-REPORTS',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $products = [];
        foreach ([
            ['BEST-001', 'Best Seller Paint', 40, 10, '2026-12-16'],
            ['RUNNER-001', 'Runner-up Brush', 30, 20, '2026-12-16'],
            ['RETURNED-001', 'Returned Seller', 10, 10, '2026-12-16'],
            ['SLOW-001', 'Slow Item', 5, 12, '2026-09-07'],
            ['NONMOVING-001', 'Non-moving Item', 3, 20, '2026-05-30'],
            ['DEAD-001', 'Dead Stock Item', 2, 30, '2025-11-11'],
            ['RECENT-001', 'Recently Sold Item', 6, 8, '2026-11-16'],
            ['NEVER-001', 'Never Sold Item', 1, 40, '2025-11-11'],
        ] as [$itemId, $name, $stock, $cost, $createdAt]) {
            $products[$itemId] = Product::create([
                'store_hub_id' => $hub->id,
                'item_id' => $itemId,
                'name' => $name,
                'stock' => $stock,
                'cost_price' => $cost,
                'status' => 'active',
            ]);
            if ($createdAt) {
                $products[$itemId]->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
            }
        }

        $this->createSale($admin, $hub, $products['BEST-001'], 8, '2026-12-01', 100);
        $this->createSale($admin, $hub, $products['RUNNER-001'], 4, '2026-12-02', 150);
        $returnedSale = SalesTransaction::create([
            'user_id' => $admin->id,
            'store_hub_id' => $hub->id,
            'customer_name' => 'Returned Dashboard Customer',
            'channel_type' => 'walk_in',
            'order_number' => 'REPORT-RETURNED-001',
            'order_date' => '2026-12-03',
            'grand_total' => 500,
            'status' => 'completed',
        ]);
        $returnedItem = $returnedSale->items()->create([
            'product_id' => $products['RETURNED-001']->id,
            'quantity' => 5,
            'unit_price' => 100,
            'line_total' => 500,
        ]);
        InventoryTransaction::create([
            'type' => 'return',
            'reference' => $returnedSale->order_number,
            'store_hub_id' => $hub->id,
            'product_id' => $products['RETURNED-001']->id,
            'sales_transaction_id' => $returnedSale->id,
            'transaction_item_id' => $returnedItem->id,
            'channel' => 'walk_in',
            'condition' => 'good',
            'quantity' => 2,
            'occurred_on' => '2026-12-05',
            'created_by' => $admin->id,
        ]);
        $this->createSale($admin, $hub, $products['SLOW-001'], 1, '2026-09-07', 12);
        $this->createSale($admin, $hub, $products['NONMOVING-001'], 1, '2026-05-30', 20);
        $this->createSale($admin, $hub, $products['DEAD-001'], 1, '2025-11-11', 30);
        $this->createSale($admin, $hub, $products['RECENT-001'], 3, '2026-11-16', 8);

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-11-17',
            'to' => '2026-12-16',
        ]))->assertOk();

        $topProducts = $response->viewData('topSoldProducts');
        $this->assertSame('Best Seller Paint', $topProducts[0]['name']);
        $this->assertSame(8, $topProducts[0]['qty_sold']);
        $this->assertSame(800.0, $topProducts[0]['sales_amount']);
        $this->assertSame('Runner-up Brush', $topProducts[1]['name']);
        $this->assertSame('Returned Seller', $topProducts[2]['name']);
        $this->assertSame(3, $topProducts[2]['qty_sold']);
        $this->assertSame(300.0, $topProducts[2]['sales_amount']);
        $this->assertSame([
            'slow' => 1,
            'non_moving' => 1,
            'dead' => 2,
            'tied_up_value' => 220.0,
        ], $response->viewData('slowReportSummary'));

        $slowRows = collect($response->viewData('slowReportItems')->items())->keyBy('item_id');
        $this->assertSame(100, $slowRows['SLOW-001']['days_idle']);
        $this->assertSame(200, $slowRows['NONMOVING-001']['days_idle']);
        $this->assertSame(400, $slowRows['DEAD-001']['days_idle']);
        $this->assertNull($slowRows['NEVER-001']['last_sale_on']);
        $this->assertSame('dead', $slowRows['NEVER-001']['status']);
        $this->assertArrayNotHasKey('RECENT-001', $slowRows->all());
    }

    public function test_slow_item_filters_search_and_export_use_the_same_filtered_rows(): void
    {
        $hub = StoreHub::create([
            'name' => 'Slow Filter Reports',
            'code' => 'SLOW-FILTER',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'FILTER-DEAD',
            'name' => 'Searchable Dead Product',
            'stock' => 4,
            'cost_price' => 25,
            'status' => 'active',
            'created_at' => '2025-01-01',
            'updated_at' => '2025-01-01',
        ]);
        $this->createSale($admin, $hub, $product, 1, '2025-01-01', 25);

        $filtered = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-11-17',
            'to' => '2026-12-16',
            'slow_status' => 'dead',
            'slow_search' => 'Searchable',
        ]))->assertOk();
        $this->assertSame(['FILTER-DEAD'], $filtered->viewData('slowReportItems')->getCollection()->pluck('item_id')->all());

        $export = $this->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-11-17',
            'to' => '2026-12-16',
            'slow_status' => 'dead',
            'slow_search' => 'Searchable',
            'slow_export' => '1',
        ]));
        $export->assertOk()->assertDownload('slow-moving-items.csv');
        $this->assertStringContainsString('Searchable Dead Product', $export->streamedContent());
        $this->assertStringContainsString('Product,"In stock","Sold (90d)"', $export->streamedContent());
    }

    public function test_top_sold_items_rank_products_by_total_with_channel_columns_and_actual_sales_amounts(): void
    {
        $hub = StoreHub::create([
            'name' => 'Channel Ranking Reports',
            'code' => 'CHANNEL-RANKING',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'CHANNEL-PRICE-001',
            'name' => 'Multi-channel Canvas',
            'stock' => 100,
            'status' => 'active',
        ]);
        ProductStockAllocation::create([
            'product_id' => $product->id,
            'online' => 12,
            'online_store' => 7,
        ]);

        $this->createSale($admin, $hub, $product, 5, '2026-12-14', 200, 'online');
        $this->createSale($admin, $hub, $product, 4, '2026-12-14', 150, 'online_store');
        $this->createSale($admin, $hub, $product, 3, '2026-12-15', 125, 'walk_in');

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-12-01',
            'to' => '2026-12-16',
        ]))->assertOk()
            ->assertSee('Total sold')
            ->assertSee('Physical stock')
            ->assertSee('Online Orders')
            ->assertSee('Online Store')
            ->assertSee('Walk-In');

        $ranked = $response->viewData('topSoldProducts');
        $this->assertCount(1, $ranked);
        $this->assertSame(5, $ranked[0]['channel_sales']['online']);
        $this->assertSame(4, $ranked[0]['channel_sales']['online_store']);
        $this->assertSame(3, $ranked[0]['channel_sales']['walk_in']);
        $this->assertSame(12, $ranked[0]['qty_sold']);
        $this->assertSame(1975.0, $ranked[0]['sales_amount']);
        $this->assertSame(100, $ranked[0]['stock']);
    }

    public function test_national_inventory_hides_sales_and_slow_moving_reports(): void
    {
        $hub = StoreHub::create([
            'name' => 'National Inventory',
            'code' => 'NATIONAL-REPORTS',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'inventory_scope' => 'national',
        ]))->assertOk()
            ->assertDontSee('Top 10 Products')
            ->assertDontSee('Top 10 Sold Items')
            ->assertDontSee('Slow-Moving Items')
            ->assertDontSee('Tied-up value');
    }

    public function test_sales_marketing_staff_are_redirected_to_their_channel_scoped_dashboard(): void
    {
        $hub = StoreHub::create([
            'name' => 'Channel Scoped Reports',
            'code' => 'CHANNEL-REPORTS',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['walk_in'],
        ]);
        $assignedProduct = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'ASSIGNED-CHANNEL',
            'name' => 'Assigned Channel Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $unassignedProduct = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'UNASSIGNED-CHANNEL',
            'name' => 'Unassigned Channel Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $this->createSale($staff, $hub, $assignedProduct, 2, '2026-12-01', 10);
        $this->createSale($staff, $hub, $unassignedProduct, 8, '2026-12-01', 10, 'online');

        $this->actingAs($staff)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-11-17',
            'to' => '2026-12-31',
        ]))->assertRedirect(route('marketing.dashboard', [
            'from' => '2026-11-17',
            'to' => '2026-12-31',
        ]));

        $response = $this->get(route('marketing.dashboard', [
            'from' => '2026-11-17',
            'to' => '2026-12-31',
        ]))->assertOk();

        $this->assertSame(
            ['Assigned Channel Product'],
            $response->viewData('topProducts')->pluck('name')->all()
        );
    }

    private function createSale(
        User $user,
        StoreHub $hub,
        Product $product,
        int $quantity,
        string $date,
        float $unitPrice,
        string $channel = 'walk_in'
    ): void {
        $sale = SalesTransaction::create([
            'user_id' => $user->id,
            'store_hub_id' => $hub->id,
            'customer_name' => 'Dashboard Report Customer',
            'channel_type' => $channel,
            'order_number' => 'REPORT-'.$product->item_id.'-'.$date,
            'order_date' => $date,
            'grand_total' => $quantity * $unitPrice,
            'status' => 'completed',
        ]);
        $sale->items()->create([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => $quantity * $unitPrice,
        ]);
    }
}
