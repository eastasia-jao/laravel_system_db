<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\NationalProduct;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_main_dashboard_displays_the_selected_store_sold_item_count(): void
    {
        $headOffice = StoreHub::create(['name' => 'Main Office', 'code' => 'MAIN-SOLD', 'status' => 'active', 'is_head_office' => true]);
        $branch = StoreHub::create(['name' => 'Branch Office', 'code' => 'BRANCH-SOLD', 'status' => 'active', 'is_head_office' => false]);
        $admin = User::factory()->create(['role' => 'admin']);
        $headOfficeProduct = Product::create(['store_hub_id' => $headOffice->id, 'item_id' => 'HO-SOLD', 'name' => 'Head Office Sold Product', 'stock' => 10, 'status' => 'active']);
        $branchProduct = Product::create(['store_hub_id' => $branch->id, 'item_id' => 'BR-SOLD', 'name' => 'Branch Sold Product', 'stock' => 10, 'status' => 'active']);

        foreach ([[$headOffice, $headOfficeProduct, 3, 'HO-SOLD-001'], [$branch, $branchProduct, 5, 'BR-SOLD-001']] as [$hub, $product, $quantity, $orderNumber]) {
            $sale = SalesTransaction::create([
                'user_id' => $admin->id, 'store_hub_id' => $hub->id, 'channel_type' => 'walk_in',
                'customer_name' => $hub->name.' Customer', 'order_number' => $orderNumber, 'order_date' => '2026-10-02',
                'grand_total' => $quantity * 100, 'status' => 'completed',
            ]);
            $sale->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 100, 'line_total' => $quantity * 100]);
        }
        foreach ([['2026-01-12', 2, 'HO-YTD-001'], ['2025-12-31', 4, 'HO-OLD-001']] as [$orderDate, $quantity, $orderNumber]) {
            $sale = SalesTransaction::create([
                'user_id' => $admin->id, 'store_hub_id' => $headOffice->id, 'channel_type' => 'walk_in',
                'customer_name' => 'Earlier Head Office Customer', 'order_number' => $orderNumber, 'order_date' => $orderDate,
                'grand_total' => $quantity * 100, 'status' => 'completed',
            ]);
            $sale->items()->create(['product_id' => $headOfficeProduct->id, 'quantity' => $quantity, 'unit_price' => 100, 'line_total' => $quantity * 100]);
        }

        $headOfficeResponse = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $headOffice->id,
            'from' => '2026-10-02',
            'to' => '2026-10-02',
        ]));
        $headOfficeResponse->assertOk()->assertSee('Total sold items');
        $this->assertSame(5, $headOfficeResponse->viewData('soldItemCount'));
        $this->assertSame($headOffice->name, $headOfficeResponse->viewData('scopeName'));

        $branchResponse = $this->get(route('dashboard', [
            'hub_id' => $branch->id,
            'from' => '2026-10-02',
            'to' => '2026-10-02',
        ]));
        $branchResponse->assertOk()->assertSee('Total sold items');
        $this->assertSame(5, $branchResponse->viewData('soldItemCount'));
        $this->assertSame($branch->name, $branchResponse->viewData('scopeName'));
    }

    public function test_dashboard_excludes_shopee_lazada_and_tiktok_sales(): void
    {
        $hub = StoreHub::create(['name' => 'Marketplace Dashboard', 'code' => 'MKT-D', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $hub->id, 'sales_channels' => ['shopee', 'lazada', 'tiktok']]);
        $marketplaceProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'MKT-D', 'name' => 'Marketplace Dashboard Product', 'stock' => 10, 'status' => 'active']);
        $onlineProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'ON-D', 'name' => 'Online Dashboard Product', 'stock' => 10, 'status' => 'active']);

        foreach ([
            ['shopee', 'SPAYLATER', 120, $marketplaceProduct],
            ['lazada', 'PAYLATER', 230, $marketplaceProduct],
            ['tiktok', 'GCASH', 340, $marketplaceProduct],
            ['online', 'GCASH', 450, $onlineProduct],
        ] as [$channel, $mop, $total, $product]) {
            $sale = SalesTransaction::create([
                'user_id' => $admin->id, 'store_hub_id' => $hub->id, 'customer_name' => ucfirst($channel).' Customer',
                'contact_number' => '09170000002',
                'channel_type' => $channel, 'order_number' => strtoupper($channel).'-DASH', 'order_date' => '2026-09-28',
                'grand_total' => $total, 'status' => 'completed', 'mode_of_payment' => $mop,
            ]);
            $sale->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => $total, 'line_total' => $total]);
        }

        $adminDashboard = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'date' => '2026-09-28',
        ]));
        $adminDashboard->assertOk()
            ->assertDontSee('Shopee Payment Overview')
            ->assertDontSee('Lazada Payment Overview')
            ->assertDontSee('TikTok Settlement Overview')
            ->assertDontSee('Shopee &amp; Lazada Sales')
            ->assertDontSee('marketplace-dual-chart', false)
            ->assertDontSee('Sales Report')
            ->assertSee('<h3 class="mb-1">Sales Channels</h3>', false)
            ->assertSee('Daily Sales')
            ->assertSee('Weekly Sales')
            ->assertSee('Monthly Sales')
            ->assertSee('Quarterly Sales')
            ->assertSee('Yearly Sales');
        $this->assertEquals(450, $adminDashboard->viewData('salesTotals')['Daily']);
        $this->assertSame(['online', 'online_store', 'wholesale', 'walk_in'], $adminDashboard->viewData('channelSummaries')->pluck('key')->all());
        $this->assertSame(['Online Dashboard Product'], $adminDashboard->viewData('topProducts')->pluck('name')->all());

        $staffDashboard = $this->actingAs($staff)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'date' => '2026-09-28',
        ]));
        $staffDashboard->assertOk()
            ->assertSee('Sales channel')
            ->assertSee('value="shopee" selected', false)
            ->assertDontSee('Shopee Payment Overview')
            ->assertDontSee('<h3 class="mb-1">Sales Channels</h3>', false)
            ->assertDontSee('Daily Sales')
            ->assertDontSee('Lazada Payment Overview')
            ->assertDontSee('TikTok Settlement Overview');
        $this->assertSame([], $staffDashboard->viewData('channelSummaries')->all());
        $this->assertSame(['shopee', 'lazada', 'tiktok'], $staffDashboard->viewData('dashboardChannelOptions')->all());
        $this->assertSame(['shopee'], $staffDashboard->viewData('marketplaceOverviews')->pluck('channel')->all());
        $this->assertFalse($staffDashboard->viewData('showSalesTotals'));
        $this->assertEquals(120, $staffDashboard->viewData('salesTotals')['Daily']);
        $this->assertSame(['Marketplace Dashboard Product'], $staffDashboard->viewData('topProducts')->pluck('name')->all());

        $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'date' => '2026-09-28',
            'channel' => 'shopee',
        ]))->assertSessionHasErrors('channel');
    }

    public function test_inventory_staff_sold_items_and_top_products_use_all_stock_allocation_channels(): void
    {
        $hub = StoreHub::create(['name' => 'Inventory Main Office', 'code' => 'INV-MAIN', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $onlineProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'INV-ONLINE', 'name' => 'Online Item', 'stock' => 10, 'status' => 'active']);
        $marketplaceProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'INV-MARKET', 'name' => 'Marketplace Item', 'stock' => 10, 'status' => 'active']);
        ProductStockAllocation::create(['product_id' => $onlineProduct->id, 'online' => 5]);
        ProductStockAllocation::create(['product_id' => $marketplaceProduct->id, 'tiktok' => 6, 'shopee' => 4]);

        foreach ([
            [$onlineProduct, 'online', 3, 'INV-ONLINE-1'],
            [$marketplaceProduct, 'tiktok', 6, 'INV-TIKTOK-1'],
            [$marketplaceProduct, 'shopee', 4, 'INV-SHOPEE-1'],
        ] as [$product, $channel, $quantity, $orderNumber]) {
            $sale = SalesTransaction::create([
                'user_id' => $admin->id,
                'store_hub_id' => $hub->id,
                'channel_type' => $channel,
                'customer_name' => 'Inventory Customer',
                'order_number' => $orderNumber,
                'order_date' => '2026-10-03',
                'grand_total' => $quantity * 100,
                'status' => 'completed',
            ]);
            $sale->items()->create([
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => 100,
                'line_total' => $quantity * 100,
            ]);
        }

        \App\Models\InventoryTransaction::create([
            'type' => 'return',
            'store_hub_id' => $hub->id,
            'product_id' => $marketplaceProduct->id,
            'channel' => 'tiktok',
            'quantity' => 1,
            'occurred_on' => '2026-10-04',
            'created_by' => $inventoryStaff->id,
        ]);

        $response = $this->actingAs($inventoryStaff)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-10-01',
            'to' => '2026-10-06',
        ]));

        $response->assertOk();
        $this->assertSame(12, $response->viewData('soldItemCount'));
        $this->assertSame([
            ['name' => 'Marketplace Item', 'units' => 9],
            ['name' => 'Online Item', 'units' => 3],
        ], $response->viewData('topProducts')->all());
    }

    public function test_slow_moving_items_show_the_same_sold_units_as_top_products(): void
    {
        $hub = StoreHub::create(['name' => 'Slow Sales Branch', 'code' => 'SLOW-SALES', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'SLOW-SALES-001',
            'name' => 'Slow Sales Product',
            'stock' => 25,
            'status' => 'active',
        ]);
        $sale = SalesTransaction::create([
            'user_id' => $admin->id,
            'store_hub_id' => $hub->id,
            'channel_type' => 'walk_in',
            'customer_name' => 'Slow Sales Customer',
            'order_number' => 'SLOW-SALES-001',
            'order_date' => '2026-10-05',
            'grand_total' => 400,
            'status' => 'completed',
        ]);
        $sale->items()->create([
            'product_id' => $product->id,
            'quantity' => 4,
            'unit_price' => 100,
            'line_total' => 400,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-10-01',
            'to' => '2026-10-07',
        ]))->assertOk();

        $this->assertSame([['name' => 'Slow Sales Product', 'units' => 4]], $response->viewData('topProducts')->all());
        $slowProduct = $response->viewData('slowProducts')->getCollection()->firstWhere('id', $product->id);
        $this->assertSame(4, $slowProduct['units']);
    }

    public function test_sales_channel_filter_is_locked_for_one_channel_and_selectable_for_multiple(): void
    {
        $hub = StoreHub::create([
            'name' => 'Single Channel Dashboard',
            'code' => 'SINGLE-CHANNEL',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['online'],
        ]);

        $singleChannelResponse = $this->actingAs($staff)->get(route('dashboard', ['hub_id' => $hub->id]));
        $singleChannelResponse->assertOk()
            ->assertDontSee('id="dashboardChannel"', false);
        $this->assertSame(['online'], $singleChannelResponse->viewData('dashboardChannelOptions')->all());

        $staff->sales_channels = ['online', 'wholesale', 'shopee', 'lazada', 'tiktok', 'fully_booked'];
        $staff->save();

        $multipleChannelResponse = $this->get(route('dashboard', ['hub_id' => $hub->id]));
        $multipleChannelResponse->assertOk()
            ->assertSee('id="dashboardChannel"', false)
            ->assertSee('value="online" selected', false)
            ->assertSee('value="wholesale"', false)
            ->assertSee('value="shopee"', false)
            ->assertSee('value="lazada"', false)
            ->assertSee('value="tiktok"', false)
            ->assertDontSee('value="fully_booked"', false)
            ->assertSee('onchange="submitDashboardFilters(this.form)"', false);
        $this->assertSame(['online', 'wholesale', 'shopee', 'lazada', 'tiktok'], $multipleChannelResponse->viewData('dashboardChannelOptions')->all());

        $selectedChannelResponse = $this->get(route('dashboard', [
            'hub_id' => $hub->id,
            'channel' => 'wholesale',
        ]));
        $selectedChannelResponse->assertOk()->assertSee('value="wholesale" selected', false);
        $this->assertSame('wholesale', $selectedChannelResponse->viewData('dashboardChannel'));
    }

    public function test_sales_marketing_dashboard_can_select_marketplace_channels_without_fully_booked(): void
    {
        $hub = StoreHub::create([
            'name' => 'Marketplace Channel Dashboard',
            'code' => 'MKT-CHANNEL',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['online', 'shopee', 'lazada', 'tiktok', 'fully_booked'],
        ]);
        $onlineProduct = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'ONLINE-CHANNEL',
            'name' => 'Online Channel Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $shopeeProduct = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'SHOPEE-CHANNEL',
            'name' => 'Shopee Channel Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        foreach ([[$onlineProduct, 'online', 70], [$shopeeProduct, 'shopee', 120]] as [$product, $channel, $amount]) {
            $sale = SalesTransaction::create([
                'user_id' => $staff->id,
                'store_hub_id' => $hub->id,
                'customer_name' => ucfirst($channel).' Dashboard Customer',
                'channel_type' => $channel,
                'order_number' => strtoupper($channel).'-CHANNEL',
                'order_date' => '2026-10-06',
                'grand_total' => $amount,
                'status' => 'completed',
                'mode_of_payment' => $channel === 'shopee' ? 'SPAYLATER' : 'GCASH',
            ]);
            $sale->items()->create([
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => $amount,
                'line_total' => $amount,
            ]);
        }

        $response = $this->actingAs($staff)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-10-06',
            'to' => '2026-10-06',
            'channel' => 'shopee',
        ]));

        $response->assertOk()
            ->assertSee('value="shopee" selected', false)
            ->assertDontSee('Shopee Payment Overview')
            ->assertDontSee('Lazada Payment Overview')
            ->assertSee('Shopee Channel Product')
            ->assertDontSee('Fully Booked');
        $this->assertSame(['online', 'shopee', 'lazada', 'tiktok'], $response->viewData('dashboardChannelOptions')->all());
        $this->assertSame('shopee', $response->viewData('dashboardChannel'));
        $this->assertEquals(120, $response->viewData('salesTotals')['Daily']);
        $this->assertSame([['name' => 'Shopee Channel Product', 'units' => 1]], $response->viewData('topProducts')->all());
        $this->assertEquals(120, $response->viewData('marketplaceOverviews')->first()['total']);
        $this->assertFalse($response->viewData('showSalesTotals'));
        $response->assertDontSee('Daily Sales')
            ->assertDontSee('Weekly Sales')
            ->assertDontSee('Monthly Sales')
            ->assertDontSee('Quarterly Sales')
            ->assertDontSee('Yearly Sales');

        $lazadaResponse = $this->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-10-06',
            'to' => '2026-10-06',
            'channel' => 'lazada',
        ]));
        $lazadaResponse->assertOk()
            ->assertDontSee('Daily Sales')
            ->assertDontSee('Weekly Sales')
            ->assertDontSee('Monthly Sales')
            ->assertDontSee('Quarterly Sales')
            ->assertDontSee('Yearly Sales');
        $this->assertFalse($lazadaResponse->viewData('showSalesTotals'));
    }

    public function test_marketing_staff_with_no_assigned_channels_cannot_view_any_channel_data(): void
    {
        $hub = StoreHub::create([
            'name' => 'Unassigned Channel Dashboard',
            'code' => 'NO-CHANNELS',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => [],
        ]);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'NO-CHANNELS-PRODUCT',
            'name' => 'Restricted Channel Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        foreach (['shopee', 'tiktok'] as $channel) {
            $sale = SalesTransaction::create([
                'user_id' => $staff->id,
                'store_hub_id' => $hub->id,
                'customer_name' => 'Restricted Customer',
                'channel_type' => $channel,
                'order_number' => strtoupper($channel).'-RESTRICTED',
                'order_date' => '2026-09-28',
                'grand_total' => 250,
                'status' => 'completed',
            ]);
            $sale->items()->create([
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 250,
                'line_total' => 250,
            ]);
        }

        $response = $this->actingAs($staff)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'date' => '2026-09-28',
        ]));

        $response->assertOk()
            ->assertDontSee('<h3 class="mb-1">Sales Channels</h3>', false)
            ->assertDontSee('Shopee Payment Overview')
            ->assertDontSee('TikTok Settlement Overview');
        $this->assertSame([], $response->viewData('channelSummaries')->all());
        $this->assertSame([], $response->viewData('marketplaceOverviews')->all());
        $this->assertEquals(0, $response->viewData('salesTotals')['Daily']);
        $this->assertSame([], $response->viewData('topProducts')->all());

        $this->get(route('dashboard', [
            'hub_id' => $hub->id,
            'date' => '2026-09-28',
            'channel' => 'shopee',
        ]))->assertSessionHasErrors('channel');
    }

    public function test_online_and_walk_in_sales_channels_compare_last_year_with_this_year(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office Channel Comparison',
            'code' => 'HO-COMPARE',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        foreach ([
            ['online', 'Online', 2025, 100],
            ['online', 'Online', 2026, 250],
            ['walk_in', 'Walk-In', 2025, 150],
            ['walk_in', 'Walk-In', 2026, 350],
        ] as [$channel, $label, $year, $amount]) {
            SalesTransaction::create([
                'user_id' => $admin->id,
                'store_hub_id' => $hub->id,
                'customer_name' => $label.' Customer '.$year,
                'channel_type' => $channel,
                'order_number' => strtoupper($channel).'-'.$year,
                'order_date' => $year.'-09-10',
                'grand_total' => $amount,
                'status' => 'completed',
                'mode_of_payment' => 'GCASH',
            ]);
        }

        foreach ([
            'online' => ['Online', 100.0, 250.0],
            'walk_in' => ['Walk-In', 150.0, 350.0],
        ] as $channel => [$label, $lastYear, $thisYear]) {
            $response = $this->actingAs($admin)->get(route('dashboard', [
                'hub_id' => $hub->id,
                'channel' => $channel,
                'from' => '2026-09-01',
                'to' => '2026-09-30',
            ]));

            $response->assertOk()
                ->assertSee($label)
                ->assertSee('Sales · selected range')
                ->assertSee('Last Yr<br>(2025)', false)
                ->assertSee('This Yr<br>(2026)', false)
                ->assertSee($label.' Sales Overview')
                ->assertSee('Total collected')
                ->assertSee('GCash')
                ->assertDontSee('Branch Transaction Matrix')
                ->assertSee('row g-4 align-items-stretch mb-4', false)
                ->assertSee('col-xl-6', false);
            $this->assertSame($lastYear, $response->viewData('marketplaceSalesComparison')[$channel]['last_year']);
            $this->assertSame($thisYear, $response->viewData('marketplaceSalesComparison')[$channel]['this_year']);
            $this->assertSame($thisYear, $response->viewData('channelPaymentOverview')['total']);
            $this->assertSame(1, $response->viewData('channelPaymentOverview')['counts']['GCash']);
        }
    }

    public function test_non_head_office_dashboard_uses_branch_sales_snapshot_and_payment_cards(): void
    {
        $branch = StoreHub::create(['name' => 'North Branch', 'code' => 'NORTH', 'status' => 'active', 'is_head_office' => false]);
        $otherBranch = StoreHub::create(['name' => 'South Branch', 'code' => 'SOUTH', 'status' => 'active', 'is_head_office' => false]);
        $branchProduct = Product::create(['store_hub_id' => $branch->id, 'item_id' => 'NORTH-LOW', 'name' => 'North Low Stock', 'stock' => 8, 'status' => 'active']);
        ProductStockAllocation::create(['product_id' => $branchProduct->id, 'shopee' => 8]);
        Product::create(['store_hub_id' => $otherBranch->id, 'item_id' => 'SOUTH-LOW', 'name' => 'South Low Stock', 'stock' => 4, 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);
        SalesTransaction::create([
            'user_id' => $admin->id,
            'store_hub_id' => $branch->id,
            'channel_type' => 'walk_in',
            'customer_name' => 'Branch Customer',
            'contact_number' => '09170000111',
            'order_number' => 'NORTH-001',
            'order_date' => '2026-09-28',
            'grand_total' => 450,
            'status' => 'completed',
            'mode_of_payment' => 'GCASH',
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $branch->id,
            'date' => '2026-09-28',
        ]));

        $response->assertOk()
            ->assertSee('Branch Sales Snapshot')
            ->assertSee('Walk-In sales in selected range')
            ->assertSee('Payment Methods')
            ->assertSee('Inventory Health')
            ->assertDontSee('North Low Stock')
            ->assertDontSee('South Low Stock')
            ->assertSee('NORTH BRANCH')
            ->assertSee('GCash')
            ->assertSee('PayMaya')
            ->assertSee('QRPH')
            ->assertSee('Metrobank')
            ->assertDontSee('Dated Check')
            ->assertDontSee('Post-Dated Check')
            ->assertDontSee('Branch Transaction Matrix')
            ->assertDontSee('Sales Channels');
        $this->assertTrue($response->viewData('isBranchDashboard'));
        $this->assertSame(450.0, $response->viewData('channelSummaries')->first()['total']);
    }

    public function test_non_head_office_dashboard_shows_inventory_alerts_to_branch_staff(): void
    {
        $branch = StoreHub::create(['name' => 'Staff Branch', 'code' => 'STAFF-BR', 'status' => 'active', 'is_head_office' => false]);
        $staff = User::factory()->create(['role' => 'sales_associate', 'hub_id' => $branch->id]);
        Product::create(['store_hub_id' => $branch->id, 'item_id' => 'STAFF-LOW', 'name' => 'Staff Low Stock', 'stock' => 5, 'status' => 'active']);

        $response = $this->actingAs($staff)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Inventory Health')
            ->assertSee('Critical stock')
            ->assertDontSee('Staff Low Stock')
            ->assertDontSee('Most urgent');
        $this->assertFalse($response->viewData('canViewNationalInventory'));
    }

    public function test_inventory_health_omits_urgent_preview_and_links_to_the_filtered_alert_page(): void
    {
        $hub = StoreHub::create(['name' => 'Alerts Hub', 'code' => 'ALERTS-HUB', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (range(0, 11) as $stock) {
            Product::create([
                'store_hub_id' => $hub->id,
                'item_id' => 'ALERT-'.str_pad((string) $stock, 2, '0', STR_PAD_LEFT),
                'name' => 'Alert Product '.$stock,
                'stock' => $stock,
                'status' => 'active',
            ]);
        }

        $pageOne = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'date' => '2026-09-28',
        ]))->assertOk()
            ->assertSee('Inventory Health')
            ->assertSee('Out of stock')
            ->assertSee('Critical stock')
            ->assertSee('Low stock')
            ->assertSee('Healthy')
            ->assertDontSee('View all alerts')
            ->assertSee(route('dashboard.inventory-alerts', ['hub_id' => $hub->id]), false)
            ->assertDontSee('Most urgent')
            ->assertDontSee('Alert Product 0')
            ->assertDontSee('aria-label="Live inventory alert pages"', false);

        $this->assertSame([
            'out_of_stock' => 1,
            'critical' => 10,
            'low' => 1,
            'healthy' => 0,
        ], $pageOne->viewData('inventoryHealth'));
        $lowStockPage = $this->get(route('dashboard.inventory-alerts', [
            'hub_id' => $hub->id,
            'severity' => 'low',
        ]))->assertOk()
            ->assertSee('Alert Product 11')
            ->assertDontSee('Alert Product 10')
            ->assertSee('1 product');

        $this->assertSame(1, $lowStockPage->viewData('products')->total());
    }

    public function test_admin_can_toggle_inventory_health_to_national_stock(): void
    {
        $headOffice = StoreHub::create([
            'name' => 'National Health Head Office', 'code' => 'NATIONAL-HEALTH', 'status' => 'active', 'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'STORE-ONLY-OUT',
            'name' => 'Store-only out of stock product',
            'stock' => 0,
            'status' => 'active',
        ]);
        foreach ([
            ['NAT-0', 0, 'Out of stock National Product'],
            ['NAT-1', 1, 'Critical National Product One'],
            ['NAT-10', 10, 'Critical National Product Ten'],
            ['NAT-11', 11, 'Low National Product Eleven'],
            ['NAT-30', 30, 'Low National Product Thirty'],
            ['NAT-31', 31, 'Healthy National Product'],
            ['NAT-INACTIVE', 0, 'Inactive National Product', 'inactive'],
        ] as $productData) {
            NationalProduct::create([
                'item_id' => $productData[0],
                'stock' => $productData[1],
                'name' => $productData[2],
                'status' => $productData[3] ?? 'active',
            ]);
        }

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $headOffice->id,
            'inventory_scope' => 'national',
            'date' => '2026-10-28',
        ]))->assertOk()
            ->assertSee('National Inventory · Good stock only; damaged stock is excluded')
            ->assertSee('dashboard/inventory-alerts?hub_id='.$headOffice->id.'&amp;inventory_scope=national', false)
            ->assertSee('inventory_scope=national', false)
            ->assertSee('inventory_scope=store', false)
            ->assertDontSee('Most urgent');

        $this->assertTrue($response->viewData('isNationalInventoryDashboard'));
        $this->assertSame([
            'out_of_stock' => 1,
            'critical' => 2,
            'low' => 2,
            'healthy' => 1,
        ], $response->viewData('inventoryHealth'));

        $nationalAlerts = $this->get(route('dashboard.inventory-alerts', [
            'hub_id' => $headOffice->id,
            'inventory_scope' => 'national',
            'severity' => 'critical',
        ]))->assertOk()
            ->assertSee('National Inventory')
            ->assertSee('Good stock')
            ->assertSee('National Inventory</td>', false)
            ->assertSee('Critical National Product One')
            ->assertSee('Critical National Product Ten')
            ->assertDontSee('Store-only out of stock product')
            ->assertDontSee('Inactive National Product')
            ->assertSee('name="inventory_scope" value="national"', false);
        $this->assertSame(2, $nationalAlerts->viewData('products')->total());
        $this->assertSame('national', $nationalAlerts->viewData('inventoryScope'));

        $staff = User::factory()->create(['role' => 'sales_associate', 'hub_id' => $headOffice->id]);
        $this->actingAs($staff)->get(route('dashboard', ['inventory_scope' => 'national']))->assertForbidden();
        $this->get(route('dashboard.inventory-alerts', ['inventory_scope' => 'national']))->assertForbidden();
    }

    public function test_inventory_alerts_show_thirty_products_per_scrollable_page(): void
    {
        $hub = StoreHub::create(['name' => 'Scrollable Alerts Hub', 'code' => 'SCROLL-ALERTS', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (range(1, 35) as $index) {
            Product::create([
                'store_hub_id' => $hub->id,
                'item_id' => 'SCROLL-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'name' => 'Scrollable Alert Product '.$index,
                'stock' => 0,
                'status' => 'active',
            ]);
        }

        $firstPage = $this->actingAs($admin)->get(route('dashboard.inventory-alerts', [
            'hub_id' => $hub->id,
            'severity' => 'out_of_stock',
        ]))->assertOk()
            ->assertSee('inventory-alert-table-scroll')
            ->assertSee('max-height: 60vh; overflow: auto;', false)
            ->assertSee('position: sticky; top: 0;', false);
        $this->assertSame(30, $firstPage->viewData('products')->perPage());
        $this->assertCount(30, $firstPage->viewData('products'));
        $this->assertSame(35, $firstPage->viewData('products')->total());

        $secondPage = $this->get(route('dashboard.inventory-alerts', [
            'hub_id' => $hub->id,
            'severity' => 'out_of_stock',
            'page' => 2,
        ]))->assertOk();
        $this->assertCount(5, $secondPage->viewData('products'));
        $this->assertSame(2, $secondPage->viewData('products')->currentPage());
        $this->assertSame(35, $secondPage->viewData('products')->total());
    }

    public function test_dashboard_hides_store_selector_when_only_one_branch_is_accessible(): void
    {
        $branch = StoreHub::create(['name' => 'Only Branch', 'code' => 'ONLY-BRANCH', 'status' => 'active']);
        $staff = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $branch->id]);

        $response = $this->actingAs($staff)->get(route('dashboard'));

        $response->assertOk()
            ->assertDontSee('id="dashboardHub"', false)
            ->assertSee('ONLY BRANCH')
            ->assertSee('name="hub_id" value="'.$branch->id.'"', false);
    }

    public function test_dashboard_defaults_to_designated_store_and_store_changes_submit_automatically(): void
    {
        $designatedHub = StoreHub::create(['name' => 'Designated Branch', 'code' => 'DESIGNATED', 'status' => 'active']);
        $assignedHub = StoreHub::create(['name' => 'Assigned Branch', 'code' => 'ASSIGNED', 'status' => 'active']);
        $staff = User::factory()->create(['role' => 'sales_associate', 'hub_id' => $designatedHub->id]);
        $staff->assignedStoreHubs()->attach($assignedHub);

        $response = $this->actingAs($staff)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('id="dashboardHub" class="form-select" onchange="submitDashboardFilters(this.form)"', false)
            ->assertSee('<option value="'.$designatedHub->id.'" selected>DESIGNATED BRANCH</option>', false)
            ->assertSee('<input type="date" id="dashboardFrom"', false)
            ->assertSee('<input type="date" id="dashboardTo"', false)
            ->assertSee('<button class="btn btn-primary px-3">', false);
        $this->assertSame($designatedHub->id, $response->viewData('hubId'));
    }

    public function test_dashboard_applies_from_and_to_dates_to_sales_widgets(): void
    {
        $hub = StoreHub::create(['name' => 'Date Range Branch', 'code' => 'DATE-RANGE', 'status' => 'active']);
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'RANGE-1', 'name' => 'Date Range Product', 'stock' => 20, 'status' => 'active']);

        foreach ([
            ['2026-09-07', 50],
            ['2026-09-08', 100],
            ['2026-09-09', 200],
            ['2026-09-10', 400],
        ] as [$date, $amount]) {
            $sale = SalesTransaction::create([
                'user_id' => $user->id,
                'store_hub_id' => $hub->id,
                'customer_name' => 'Range Customer',
                'channel_type' => 'walk_in',
                'order_number' => 'RANGE-'.$date,
                'order_date' => $date,
                'grand_total' => $amount,
                'status' => 'completed',
                'mode_of_payment' => 'GCASH',
            ]);
            $sale->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => $amount, 'line_total' => $amount]);
        }

        $response = $this->actingAs($user)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-09-08',
            'to' => '2026-09-09',
        ]));

        $response->assertOk()->assertSee('Sep 08, 2026 – Sep 09, 2026');
        $this->assertSame('2026-09-08', $response->viewData('fromDate')->toDateString());
        $this->assertSame('2026-09-09', $response->viewData('asOf')->toDateString());
        $this->assertSame(200.0, $response->viewData('salesTotals')['Daily']);
        $this->assertSame(300.0, $response->viewData('salesTotals')['Weekly']);
        $this->assertSame(300.0, $response->viewData('channelSummaries')->first()['total']);
        $this->assertSame(2, $response->viewData('topProducts')->first()['units']);

        $this->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-09-10',
            'to' => '2026-09-09',
        ]))->assertSessionHasErrors('to');
    }

    public function test_dashboard_product_rankings_exclude_returned_units_across_channels(): void
    {
        $hub = StoreHub::create(['name' => 'Returned Units Dashboard', 'code' => 'RETURNED-DASH', 'status' => 'active', 'is_head_office' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $netProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'NET-SELLER', 'name' => 'Net Seller', 'stock' => 10, 'status' => 'active']);
        $returnedProduct = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'FULLY-RETURNED', 'name' => 'Fully Returned Product', 'stock' => 10, 'status' => 'active']);

        foreach (['online', 'wholesale', 'walk_in'] as $channel) {
            $sale = SalesTransaction::create([
                'user_id' => $user->id,
                'store_hub_id' => $hub->id,
                'customer_name' => 'Return-aware Customer',
                'channel_type' => $channel,
                'order_number' => 'NET-'.$channel,
                'order_date' => '2026-10-05',
                'grand_total' => 200,
                'status' => 'confirmed',
                'payment_status' => 'paid',
            ]);
            $item = $sale->items()->create(['product_id' => $netProduct->id, 'quantity' => 2, 'unit_price' => 100, 'line_total' => 200]);
            \App\Models\InventoryTransaction::create([
                'type' => 'return',
                'reference' => $sale->order_number,
                'store_hub_id' => $hub->id,
                'product_id' => $netProduct->id,
                'sales_transaction_id' => $sale->id,
                'transaction_item_id' => $item->id,
                'channel' => $channel,
                'condition' => 'good',
                'quantity' => 1,
                'occurred_on' => '2026-10-06',
                'created_by' => $user->id,
            ]);
        }

        $fullyReturnedSale = SalesTransaction::create([
            'user_id' => $user->id,
            'store_hub_id' => $hub->id,
            'customer_name' => 'Fully Returned Customer',
            'channel_type' => 'online',
            'order_number' => 'FULLY-RETURNED-ORDER',
            'order_date' => '2026-10-05',
            'grand_total' => 100,
            'status' => 'confirmed',
        ]);
        $fullyReturnedItem = $fullyReturnedSale->items()->create([
            'product_id' => $returnedProduct->id,
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
        ]);
        \App\Models\InventoryTransaction::create([
            'type' => 'return',
            'reference' => $fullyReturnedSale->order_number,
            'store_hub_id' => $hub->id,
            'product_id' => $returnedProduct->id,
            'sales_transaction_id' => $fullyReturnedSale->id,
            'transaction_item_id' => $fullyReturnedItem->id,
            'channel' => 'online',
            'condition' => 'good',
            'quantity' => 1,
            'occurred_on' => '2026-10-06',
            'created_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-10-01',
            'to' => '2026-10-07',
        ]))->assertOk();

        $this->assertSame([['name' => 'Net Seller', 'units' => 3]], $response->viewData('topProducts')->all());
        $slowItems = $response->viewData('slowProducts')->getCollection();
        $this->assertNull($slowItems->firstWhere('id', $returnedProduct->id));
        $this->assertSame(3, $slowItems->firstWhere('id', $netProduct->id)['units']);
        $this->assertSame(3, $response->viewData('soldItemCount'));
    }

    public function test_dashboard_does_not_count_replacement_units_as_additional_sold_items(): void
    {
        $hub = StoreHub::create(['name' => 'Replacement Count Hub', 'code' => 'REPLACE-COUNT', 'status' => 'active', 'is_head_office' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $original = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'ORIGINAL-COUNT', 'name' => 'Original Count Product', 'stock' => 10, 'status' => 'active']);
        $replacement = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'REPLACEMENT-COUNT', 'name' => 'Replacement Count Product', 'stock' => 10, 'status' => 'active']);
        $sale = SalesTransaction::create([
            'user_id' => $user->id, 'store_hub_id' => $hub->id, 'customer_name' => 'Replacement Customer',
            'channel_type' => 'online', 'order_number' => 'REPLACE-COUNT-001', 'order_date' => '2026-10-05',
            'grand_total' => 1000, 'status' => 'confirmed',
        ]);
        $item = $sale->items()->create(['product_id' => $original->id, 'quantity' => 10, 'unit_price' => 100, 'line_total' => 1000]);
        \App\Models\InventoryTransaction::create([
            'type' => 'return', 'reference' => $sale->order_number, 'store_hub_id' => $hub->id,
            'product_id' => $original->id, 'sales_transaction_id' => $sale->id, 'transaction_item_id' => $item->id,
            'channel' => 'online', 'condition' => 'good', 'quantity' => 4, 'occurred_on' => '2026-10-06', 'created_by' => $user->id,
        ]);
        \App\Models\ProductReplacement::create([
            'transaction_id' => $sale->id, 'transaction_item_id' => $item->id,
            'original_product_id' => $original->id, 'replacement_product_id' => $replacement->id,
            'quantity' => 4, 'replacement_quantity' => 4, 'status' => 'approved',
        ]);

        $response = $this->actingAs($user)->get(route('dashboard', [
            'hub_id' => $hub->id, 'from' => '2026-10-01', 'to' => '2026-10-07', 'channel' => 'online',
        ]))->assertOk();

        $this->assertSame(6, $response->viewData('soldItemCount'));
        $this->assertSame([['name' => 'Original Count Product', 'units' => 6]], $response->viewData('topProducts')->all());
    }

    public function test_slow_moving_items_only_include_in_stock_products_and_paginate_ten_per_page(): void
    {
        $hub = StoreHub::create(['name' => 'Slow Items Branch', 'code' => 'SLOW-ITEMS', 'status' => 'active']);
        $user = User::factory()->create(['role' => 'admin']);
        foreach (range(1, 12) as $number) {
            $product = Product::create([
                'store_hub_id' => $hub->id,
                'item_id' => sprintf('SLOW-%02d', $number),
                'name' => sprintf('Stocked slow item %02d', $number),
                'stock' => 5,
                'status' => 'active',
            ]);
            $sale = SalesTransaction::create([
                'user_id' => $user->id,
                'store_hub_id' => $hub->id,
                'customer_name' => 'Slow Items Customer',
                'channel_type' => 'walk_in',
                'order_number' => sprintf('SLOW-SALE-%02d', $number),
                'order_date' => '2026-09-15',
                'grand_total' => 10,
                'status' => 'completed',
            ]);
            $sale->items()->create([
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10,
                'line_total' => 10,
            ]);
        }
        Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'UNSOLD-IN-STOCK',
            'name' => 'Unsold but stocked item',
            'stock' => 5,
            'status' => 'active',
        ]);
        Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'OUT-OF-STOCK',
            'name' => 'Out of stock slow item',
            'stock' => 0,
            'status' => 'active',
        ]);

        $firstPage = $this->actingAs($user)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-09-01',
            'to' => '2026-09-30',
        ]));

        $firstPage->assertOk()
            ->assertSee('Stocked slow item 01')
            ->assertSee('Stocked slow item 10')
            ->assertDontSee('Unsold but stocked item')
            ->assertSee('slow_page=2', false)
            ->assertSee('id="slowProductsResults"', false)
            ->assertSee('w-100 pagination-summary', false)
            ->assertSee('event.preventDefault()', false);
        $this->assertSame(10, $firstPage->viewData('slowProducts')->count());
        $this->assertSame(12, $firstPage->viewData('slowProducts')->total());
        $this->assertSame(
            range(1, 10),
            $firstPage->viewData('slowProducts')->getCollection()->map(fn ($product) => (int) substr($product['name'], -2))->all()
        );

        $secondPage = $this->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-09-01',
            'to' => '2026-09-30',
            'slow_page' => 2,
        ]));
        $secondPage->assertOk()
            ->assertSee('Stocked slow item 11')
            ->assertSee('Stocked slow item 12');
        $this->assertSame(2, $secondPage->viewData('slowProducts')->count());
        $this->assertSame(
            [11, 12],
            $secondPage->viewData('slowProducts')->getCollection()->map(fn ($product) => (int) substr($product['name'], -2))->all()
        );
    }

    public function test_dashboard_and_reports_exclude_returned_units_and_show_refund_cost(): void
    {
        $hub = StoreHub::create(['name' => 'Returned Orders Hub', 'code' => 'RET-D', 'status' => 'active', 'is_head_office' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'RET-ITEM', 'name' => 'Returned Dashboard Item', 'stock' => 10, 'status' => 'active']);
        $sale = SalesTransaction::create([
            'user_id' => $user->id, 'store_hub_id' => $hub->id, 'customer_name' => 'Return Customer',
            'contact_number' => '09170000003', 'channel_type' => 'online', 'order_number' => 'RET-ORDER',
            'order_date' => '2026-09-28', 'date_of_arrangement' => '2026-09-28',
            'grand_total' => 270, 'sub_total' => 270,
            'status' => 'completed', 'mode_of_payment' => 'GCASH',
        ]);
        $item = $sale->items()->create([
            'product_id' => $product->id, 'quantity' => 3, 'returned_quantity' => 1,
            'return_status' => 'received', 'unit_price' => 100, 'discount_percentage' => 10, 'line_total' => 270,
        ]);
        \App\Models\InventoryTransaction::create([
            'type' => 'return', 'store_hub_id' => $hub->id, 'product_id' => $product->id,
            'sales_transaction_id' => $sale->id, 'transaction_item_id' => $item->id, 'channel' => 'online',
            'quantity' => 1, 'refund_amount' => 90, 'occurred_on' => '2026-09-28', 'created_by' => $user->id,
        ]);

        $dashboard = $this->actingAs($user)->get(route('dashboard', ['hub_id' => $hub->id, 'date' => '2026-09-28', 'channel' => 'online']));
        $dashboard->assertOk()->assertSee('Refund cost');
        $this->assertEquals(270, $dashboard->viewData('salesTotals')['Daily']);
        $this->assertEquals(270, $dashboard->viewData('channelSummaries')->first()['total']);
        $this->assertEquals(90, $dashboard->viewData('channelSummaries')->first()['refund_total']);

        $report = $this->get(route('hub.report', ['hub' => $hub->id, 'channel' => 'online']));
        $report->assertOk()
            ->assertSee('Total Refund Cost')
            ->assertSee('New Customers')
            ->assertSee('Save as PNG')
            ->assertSee('180.00');
        $this->assertEquals(200, $report->viewData('metrics')['gross_sales']);
        $this->assertEquals(180, $report->viewData('metrics')['total_sales']);
        $this->assertEquals(90, $report->viewData('metrics')['refund_total']);
        $this->assertSame(['total' => 1, 'new' => 1], $report->viewData('customerMetrics'));
    }

    public function test_dashboard_filters_real_sales_products_and_inventory(): void
    {
        $hub = StoreHub::create(['name' => 'Dashboard Branch', 'code' => 'DB', 'status' => 'active']);
        $other = StoreHub::create(['name' => 'Other Branch', 'code' => 'OTH', 'status' => 'active']);
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'DASH-1', 'name' => 'Real Bestseller', 'stock' => 3, 'status' => 'active']);
        foreach ([['2026-09-08', 100, 'completed', $hub->id], ['2026-09-07', 50, 'completed', $hub->id], ['2026-09-09', 900, 'completed', $hub->id], ['2026-09-08', 800, 'pending', $hub->id], ['2026-09-08', 700, 'completed', $other->id]] as [$date, $total, $status, $store]) {
            $sale = SalesTransaction::create(['user_id' => $user->id, 'store_hub_id' => $store, 'customer_name' => 'Dashboard Customer', 'channel_type' => 'walk_in', 'order_number' => uniqid(), 'order_date' => $date, 'grand_total' => $total, 'status' => $status, 'mode_of_payment' => 'GCASH']);
            $sale->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => $total, 'line_total' => $total]);
        }
        $response = $this->actingAs($user)->get(route('dashboard', ['hub_id' => $hub->id, 'date' => '2026-09-08']));
        $response->assertOk()
            ->assertSee('Real Bestseller')
            ->assertSee('top-products-list', false)
            ->assertSee('Critical stock');
        $this->assertEquals(100, $response->viewData('salesTotals')['Daily']);
        $this->assertEquals(150, $response->viewData('salesTotals')['Weekly']);
        $this->assertEquals(150, $response->viewData('matrix')->first()['amounts']['GCash']);
        $this->assertEquals(2, $response->viewData('topProducts')->first()['units']);
        $this->assertSame(1, $response->viewData('inventoryHealth')['critical']);

        $staff = User::factory()->create(['role' => 'sales_associate', 'hub_id' => $hub->id]);
        $this->actingAs($staff)->get(route('dashboard', ['hub_id' => $other->id]))->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertViewHas('dashboardHubs', fn ($hubs) => $hubs->modelKeys() === [$hub->id]);
    }

    public function test_admin_all_stores_dashboard_compares_head_office_and_branch_sales(): void
    {
        $headOffice = StoreHub::create([
            'name' => 'Central Head Office',
            'code' => 'CENTRAL-HO',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $branch = StoreHub::create([
            'name' => 'North Branch Store',
            'code' => 'NORTH-BR',
            'status' => 'active',
            'is_head_office' => false,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        SalesTransaction::create([
            'user_id' => $admin->id,
            'store_hub_id' => $headOffice->id,
            'channel_type' => 'walk_in',
            'order_number' => 'ALL-STORE-HO-001',
            'customer_name' => 'Head Office Customer',
            'order_date' => '2026-09-28',
            'grand_total' => 300,
            'status' => 'completed',
        ]);
        SalesTransaction::create([
            'user_id' => $admin->id,
            'store_hub_id' => $branch->id,
            'channel_type' => 'walk_in',
            'order_number' => 'ALL-STORE-BR-001',
            'customer_name' => 'Branch Customer',
            'order_date' => '2026-09-29',
            'grand_total' => 175,
            'status' => 'completed',
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'from' => '2026-09-01',
            'to' => '2026-09-30',
        ]));

        $response->assertOk()
            ->assertSee('All accessible stores')
            ->assertSee('<h3 class="mb-1">Sales Channels</h3>', false)
            ->assertSee('all-store-channel-section', false)
            ->assertSee('all-store-channel-grid', false)
            ->assertSee('row-cols-lg-3', false)
            ->assertSee('Combined channel performance across all accessible stores')
            ->assertSee('All-Store Performance')
            ->assertSee('Sales by store')
            ->assertSee('Vertical bar chart comparing net sales', false)
            ->assertSee('store-sales-chart-grid', false)
            ->assertSee('CENTRAL HEAD OFFICE')
            ->assertSee('NORTH BRANCH STORE')
            ->assertSee('Head Office')
            ->assertSee('Branch');

        $this->assertTrue($response->viewData('isAllStoresAdminDashboard'));
        $this->assertSame(
            ['CENTRAL HEAD OFFICE', 'NORTH BRANCH STORE'],
            $response->viewData('storeSalesOverview')->pluck('name')->all()
        );
        $this->assertSame([300.0, 175.0], $response->viewData('storeSalesOverview')->pluck('total')->all());
        $this->assertSame(
            ['online', 'online_store', 'wholesale', 'walk_in'],
            $response->viewData('channelSummaries')->pluck('key')->all()
        );
        $this->assertEquals(475, $response->viewData('salesTotals')['Monthly']);
        $this->assertEquals(475, $response->viewData('channelSummaries')->firstWhere('key', 'walk_in')['total']);
    }

    public function test_admin_head_office_dashboard_uses_a_three_column_sales_channel_layout(): void
    {
        $headOffice = StoreHub::create([
            'name' => 'Selected Head Office',
            'code' => 'SELECTED-HO',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $branch = StoreHub::create([
            'name' => 'Selected Branch',
            'code' => 'SELECTED-BR',
            'status' => 'active',
            'is_head_office' => false,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $headOfficeResponse = $this->actingAs($admin)->get(route('dashboard', ['hub_id' => $headOffice->id]));
        $headOfficeResponse->assertOk()
            ->assertSee('panel head-office-channel-section p-3 p-lg-4 mb-4', false)
            ->assertSee('head-office-channel-grid', false)
            ->assertSee('row-cols-lg-3', false);

        $branchResponse = $this->get(route('dashboard', ['hub_id' => $branch->id]));
        $branchResponse->assertOk()
            ->assertDontSee('panel head-office-channel-section', false)
            ->assertDontSee('head-office-channel-grid', false);
    }

    public function test_dashboard_hides_shopee_and_lazada_sales_chart_for_all_roles(): void
    {
        $hub = StoreHub::create([
            'name' => 'Admin Marketplace Dashboard',
            'code' => 'ADMIN-MARKETPLACE',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['shopee', 'lazada'] as $channel) {
            SalesTransaction::create([
                'user_id' => $admin->id,
                'store_hub_id' => $hub->id,
                'channel_type' => $channel,
                'order_number' => strtoupper($channel).'-ADMIN',
                'customer_name' => ucfirst($channel).' Admin Customer',
                'order_date' => '2026-09-28',
                'grand_total' => 100,
                'status' => 'completed',
            ]);
        }

        $response = $this->actingAs($admin)->get(route('dashboard', [
            'hub_id' => $hub->id,
            'from' => '2026-09-01',
            'to' => '2026-09-30',
        ]));

        $response->assertOk()
            ->assertDontSee('Shopee &amp; Lazada Sales')
            ->assertDontSee('role="img" aria-label="Shopee and Lazada sales comparison', false)
            ->assertDontSee('marketplace-dual-chart', false);
    }

    public function test_dashboard_excludes_unpaid_wholesale_and_counts_partial_collection_only(): void
    {
        $hub = StoreHub::create(['name' => 'Wholesale Dashboard', 'code' => 'WDB', 'status' => 'active', 'is_head_office' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'WHOLE-1', 'name' => 'Wholesale Product', 'stock' => 10, 'status' => 'active']);

        foreach ([
            ['UNPAID-1', 500, 'unpaid', 0, 'pending'],
            ['PARTIAL-1', 600, 'partial', 150, 'shipped'],
            ['PAID-1', 700, 'paid', 700, 'picked_up'],
        ] as [$number, $total, $paymentStatus, $amountPaid, $deliveryStatus]) {
            $sale = SalesTransaction::create([
                'user_id' => $user->id, 'store_hub_id' => $hub->id, 'customer_name' => 'Wholesale Customer',
                'channel_type' => 'wholesale', 'order_number' => $number, 'order_date' => '2026-09-18',
                'grand_total' => $total, 'status' => 'confirmed', 'payment_status' => $paymentStatus,
                'amount_paid' => $amountPaid, 'mode_of_payment' => 'Cash',
                'delivery_status' => $deliveryStatus,
            ]);
            $sale->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => $total, 'line_total' => $total]);
        }

        $response = $this->actingAs($user)->get(route('dashboard', ['hub_id' => $hub->id, 'date' => '2026-09-18']));
        $response->assertOk();
        $this->assertEquals(1300, $response->viewData('salesTotals')['Daily']);
        $this->assertEquals(850, $response->viewData('matrix')->first()['amounts']['Cash']);
        $wholesale = $response->viewData('channelSummaries')->firstWhere('key', 'wholesale');
        $this->assertSame(2, (int) $wholesale['transactions']);
        $this->assertSame(1, (int) $wholesale['completed_transactions']);
        $this->assertSame(1, (int) $wholesale['partial_transactions']);
        $this->assertEquals(1300, $wholesale['total']);
        $this->assertSame(2, $response->viewData('topProducts')->first()['units']);

        $wholesaleStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['wholesale'],
        ]);
        $wholesaleDashboard = $this->actingAs($wholesaleStaff)
            ->get(route('dashboard', ['hub_id' => $hub->id, 'date' => '2026-09-18']))
            ->assertOk()
            ->assertSee('<h3 class="mb-1">Sales Channels</h3>', false)
            ->assertSee('Wholesale Sales Overview')
            ->assertSee('Subtotal')
            ->assertSee('Total collected')
            ->assertSee('850.00')
            ->assertDontSee('Branch Transaction Matrix')
            ->assertDontSee('TikTok Settlement Overview');
        $this->assertEquals(1300, $wholesaleDashboard->viewData('channelSummaries')->firstWhere('key', 'wholesale')['total']);
        $this->assertEquals(850, $wholesaleDashboard->viewData('channelPaymentOverview')['total']);

        $report = $this->get(route('hub.report', ['hub' => $hub->id, 'channel' => 'wholesale']))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($report->getContent());
        $xpath = new \DOMXPath($document);
        $reportCollected = collect($xpath->query('//tr[@data-wholesale-order-row]'))
            ->sum(fn (\DOMElement $row) => (float) $row->getAttribute('data-collected'));
        $this->assertEquals($reportCollected, $wholesaleDashboard->viewData('channelPaymentOverview')['total']);
    }

    public function test_dashboard_excludes_tiktok_sales_from_totals_and_widgets(): void
    {
        $hub = StoreHub::create(['name' => 'TikTok Dashboard', 'code' => 'TTD', 'status' => 'active', 'is_head_office' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create(['store_hub_id' => $hub->id, 'item_id' => 'TT-1', 'name' => 'TikTok Product', 'stock' => 10, 'status' => 'active']);

        foreach ([
            ['TT-NORMAL', 100, 1, 0],
            ['TT-PARTIAL', 90, 2, 1],
            ['TT-RETURNED', 80, 1, 1],
            ['TT-AWAITING-PAYOUT', null, 3, 0],
        ] as [$number, $payout, $quantity, $returned]) {
            $sale = SalesTransaction::create([
                'user_id' => $user->id, 'store_hub_id' => $hub->id, 'customer_name' => 'TikTok Customer',
                'channel_type' => 'tiktok', 'order_number' => $number, 'order_date' => '2026-09-28',
                'grand_total' => 999, 'status' => 'confirmed', 'mode_of_payment' => 'GCASH',
                'sales_after_transaction_fee' => $payout,
            ]);
            $sale->items()->create([
                'product_id' => $product->id, 'quantity' => $quantity, 'returned_quantity' => $returned,
                'unit_price' => 100, 'line_total' => 100 * $quantity,
            ]);
        }

        $response = $this->actingAs($user)->get(route('dashboard', ['hub_id' => $hub->id, 'date' => '2026-09-28']));
        $response->assertOk()
            ->assertDontSee('TikTok Settlement Overview');

        foreach (['Daily', 'Weekly', 'Monthly', 'Quarterly', 'Yearly'] as $period) {
            $this->assertEquals(0, $response->viewData('salesTotals')[$period]);
        }
        $this->assertSame(['online', 'online_store', 'wholesale', 'walk_in'], $response->viewData('channelSummaries')->pluck('key')->all());
        $this->assertNull($response->viewData('channelSummaries')->firstWhere('key', 'tiktok'));
        $this->assertSame(0, $response->viewData('tiktokOverview')['orders']);
        $this->assertSame([], $response->viewData('topProducts')->all());
        $this->assertSame(0, $response->viewData('soldItemCount'));

        $tiktokStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['tiktok'],
        ]);
        $tiktokDashboard = $this->actingAs($tiktokStaff)
            ->get(route('dashboard', ['hub_id' => $hub->id, 'date' => '2026-09-28']))
            ->assertOk()
            ->assertDontSee('TikTok Settlement Overview')
            ->assertDontSee('<h3 class="mb-1">Sales Channels</h3>', false);
        $this->assertSame(['tiktok'], $tiktokDashboard->viewData('dashboardChannelOptions')->all());
        $this->assertSame([], $tiktokDashboard->viewData('channelSummaries')->all());
        $this->assertSame([['name' => 'TikTok Product', 'units' => 5]], $tiktokDashboard->viewData('topProducts')->all());
        $this->assertSame(5, $tiktokDashboard->viewData('soldItemCount'));
        $this->assertSame(4, $tiktokDashboard->viewData('tiktokOverview')['orders']);
        $this->assertSame(1, $tiktokDashboard->viewData('tiktokOverview')['awaiting']);
        $this->assertFalse($tiktokDashboard->viewData('showSalesTotals'));
        $this->assertEquals(190, $tiktokDashboard->viewData('salesTotals')['Daily']);
        $tiktokDashboard->assertDontSee('Daily Sales')
            ->assertDontSee('Weekly Sales')
            ->assertDontSee('Monthly Sales')
            ->assertDontSee('Quarterly Sales')
            ->assertDontSee('Yearly Sales')
            ->assertDontSee('TikTok Settlement Overview');
    }
}
