<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketingDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketing_dashboard_is_scoped_to_the_selected_assigned_channel_without_money_values(): void
    {
        $hub = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-MKT', 'status' => 'active', 'is_head_office' => true]);
        $shopeeProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'SHP-1', 'name' => 'Shopee Product', 'description' => 'Shopee Product Description', 'retail_department' => 'Paint', 'stock' => 50, 'status' => 'active']);
        $lazadaProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'LZD-1', 'name' => 'Lazada Product', 'description' => 'Lazada Product Description', 'retail_department' => 'Brush', 'stock' => 40, 'status' => 'active']);
        ProductStockAllocation::create(['product_id' => $shopeeProduct->id, 'shopee' => 12, 'lazada' => 0]);
        ProductStockAllocation::create(['product_id' => $lazadaProduct->id, 'shopee' => 0, 'lazada' => 35]);
        $marketing = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $hub->id, 'sales_channels' => ['shopee', 'lazada']]);

        $shopeeSale = SalesTransaction::create(['user_id' => $marketing->id, 'store_hub_id' => $hub->id, 'channel_type' => 'shopee', 'order_date' => '2026-12-10', 'order_number' => 'SHP-ORDER', 'customer_name' => 'Customer', 'status' => 'confirmed', 'total_amount' => 99999]);
        TransactionItem::create(['transaction_id' => $shopeeSale->id, 'product_id' => $shopeeProduct->id, 'quantity' => 4, 'returned_quantity' => 1, 'return_status' => 'received', 'unit_price' => 24999, 'line_total' => 99996]);
        $lazadaSale = SalesTransaction::create(['user_id' => $marketing->id, 'store_hub_id' => $hub->id, 'channel_type' => 'lazada', 'order_date' => '2026-12-10', 'order_number' => 'LZD-ORDER', 'customer_name' => 'Customer', 'status' => 'confirmed']);
        TransactionItem::create(['transaction_id' => $lazadaSale->id, 'product_id' => $lazadaProduct->id, 'quantity' => 8, 'unit_price' => 500, 'line_total' => 4000]);

        $response = $this->actingAs($marketing)->get(route('marketing.dashboard', ['channel' => 'shopee', 'from' => '2026-12-01', 'to' => '2026-12-18']));

        $response->assertOk()
            ->assertSee('Marketing Dashboard – Shopee')
            ->assertSee('Shopee Product Description')
            ->assertSee('Products in Channel')
            ->assertSee('Ready to Promote')
            ->assertDontSee('Quantity Sold')
            ->assertDontSee('Units Sold')
            ->assertDontSee('Top 10 Sold Items')
            ->assertDontSee('Lazada Product Description')
            ->assertDontSee('Sales amount')
            ->assertDontSee('Revenue')
            ->assertDontSee('Profit')
            ->assertDontSee('99,999')
            ->assertDontSee('₱');
        $this->assertSame('shopee', $response->viewData('channel'));
        $this->assertArrayHasKey('products_in_channel', $response->viewData('summary'));
        $this->assertArrayNotHasKey('allocated_stock', $response->viewData('summary'));

        $this->get(route('marketing.dashboard', ['channel' => 'tiktok']))
            ->assertRedirect()
            ->assertSessionHasErrors('channel');
        $this->get(route('dashboard'))->assertRedirect(route('marketing.dashboard'));
        $this->get(route('hub.dashboard', $hub))->assertOk();
    }

    public function test_marketing_staff_sidebar_store_hub_link_targets_assigned_hub(): void
    {
        $hub = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-SIDEBAR', 'status' => 'active', 'is_head_office' => true]);
        $marketing = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['shopee'],
        ]);

        $this->actingAs($marketing)
            ->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee(route('hub.dashboard', $hub), false);
    }

    public function test_single_channel_hides_switcher_and_unassigned_or_other_roles_cannot_open_dashboard(): void
    {
        StoreHub::create(['name' => 'Head Office', 'code' => 'HO-ACCESS', 'status' => 'active', 'is_head_office' => true]);
        $single = User::factory()->create(['role' => 'sales_marketing_staff', 'sales_channels' => ['tiktok']]);
        $this->actingAs($single)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertDontSee('name="channel" class="form-select"', false);
        $this->get(route('stock-allocation.index'))->assertForbidden();
        $this->get(route('products.create.hub', ['hub_id' => StoreHub::query()->value('id')]))->assertForbidden();

        $unassigned = User::factory()->create(['role' => 'sales_marketing_staff', 'sales_channels' => []]);
        $this->actingAs($unassigned)->get(route('marketing.dashboard'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'inventory_staff']))
            ->get(route('marketing.dashboard'))->assertForbidden();
    }

    public function test_marketing_dashboard_has_no_export_control_and_defaults_to_sku_order(): void
    {
        $hub = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-EXPORT', 'status' => 'active', 'is_head_office' => true]);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'CSV-1', 'name' => 'CSV Product', 'stock' => 9, 'status' => 'active']);
        ProductStockAllocation::create(['product_id' => $product->id, 'shopee' => 7]);
        $marketing = User::factory()->create(['role' => 'sales_marketing_staff', 'sales_channels' => ['shopee']]);

        $response = $this->actingAs($marketing)->get(route('marketing.dashboard'));

        $response->assertOk()
            ->assertDontSee('Export CSV');
        $this->assertSame('CSV-1', $response->viewData('productRecords')->first()['sku']);
    }
}
