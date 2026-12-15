<?php

namespace Tests\Feature;

use App\Models\FullyBookedOrder;
use App\Models\InventoryTransaction;
use App\Models\PendingSale;
use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use App\Models\TransactionItem;
use App\Models\User;
use App\Notifications\InventoryWorkflowNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FullyBookedOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_and_fully_booked_pages_use_fixed_activity_types_and_only_list_designated_staff(): void
    {
        config(['filesystems.attachment_disks.inventory' => 'inventory-attachments']);
        Storage::fake('inventory-attachments');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $designated = User::factory()->create([
            'name' => 'Designated Staff',
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $notDesignated = User::factory()->create([
            'name' => 'Other Staff',
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['online'],
        ]);
        $adminHub = StoreHub::create([
            'name' => 'Administrator Home Branch', 'code' => 'ADMIN-HOME', 'status' => 'active', 'is_head_office' => false,
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $adminHub->id]);

        $this->actingAs($admin)->get(route('inventory-transactions.sponsor.create', ['hub_id' => $hub->id]))
            ->assertOk()
            ->assertSee('<title>Event</title>', false)
            ->assertSee('<h1 class="topbar-title">Event</h1>', false)
            ->assertDontSee('Event / Fully Booked')
            ->assertSee('<h2 id="activityHeadingTitle" class="page-hero-title">Event</h2>', false)
            ->assertSee('type="hidden" id="activityType" name="activity_type" value="event"', false)
            ->assertDontSee('<select id="activityType"', false)
            ->assertSee('id="fullyBookedAttachment"', false)
            ->assertSee('data-can-submit-fully-booked="1"', false);

        $this->actingAs($designated)
            ->get(route('inventory-transactions.sponsor.create', ['hub_id' => $hub->id]))
            ->assertOk()
            ->assertSee('<title>Fully Booked</title>', false)
            ->assertSee('<h1 class="topbar-title">Fully Booked</h1>', false)
            ->assertDontSee('Event / Fully Booked')
            ->assertSee('<h2 id="activityHeadingTitle" class="page-hero-title">Fully Booked</h2>', false)
            ->assertSee('<div class="fully-booked-sales-workspace">', false)
            ->assertSee('New Fully Booked order request')
            ->assertSee('Order assignment')
            ->assertSee('Store contact details')
            ->assertSee('Attachments and instructions')
            ->assertSee('id="fullyBookedTrackingPanel"', false)
            ->assertSee('fully-booked-tracking-list', false)
            ->assertSee('No Fully Booked orders yet')
            ->assertSee('type="hidden" id="activityType" name="activity_type" value="fully_booked"', false)
            ->assertDontSee('<select id="activityType"', false)
            ->assertDontSee('value="event"', false)
            ->assertDontSee('id="sponsorItems"', false)
            ->assertSee('id="fullyBookedAttachment"', false)
            ->assertSee('id="fullyBookedStore"', false)
            ->assertSee('name="customer_name"', false)
            ->assertSee('name="contact_number"', false)
            ->assertSee('name="po_number"', false)
            ->assertSee('PO Number')
            ->assertSee('Store In-Charge')
            ->assertSee('Contact #')
            ->assertSee('Other')
            ->assertSee('value="Designated Staff — HEAD OFFICE"', false)
            ->assertDontSee('name="sales_staff_id"', false)
            ->assertSee("Enter the store's PO number. It will be used for tracking, inventory processing, and returns.", false)
            ->assertDontSee('Generated automatically when submitted')
            ->assertSee('href="'.route('hub.dashboard', $hub->id).'" class="btn btn-outline-secondary">Cancel</a>', false);
        $this->actingAs($admin)
            ->get(route('inventory-transactions.sponsor.create', [
                'hub_id' => $hub->id,
                'activity_type' => 'fully_booked',
            ]))
            ->assertOk()
            ->assertSee('id="fullyBookedAttachment"', false)
            ->assertSee('Send for Review')
            ->assertDontSee('<select id="activityType"', false)
            ->assertDontSee('id="fullyBookedPageCancel"', false);
        $this->post(route('fully-booked-orders.store'), [
            'inventory_hub_id' => $hub->id,
            'store_selection' => (string) $hub->id,
            'po_number' => 'PO-ADMIN-001',
            'attachment' => $this->fakePdf('admin-order.pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fully_booked_orders', [
            'store_hub_id' => $hub->id,
            'submitted_by' => $admin->id,
        ]);

        $this->actingAs($admin)->get(route('hub.dashboard', $hub->id))
            ->assertOk()
            ->assertSee('Fully Booked Order')
            ->assertSee('Fully Booked Returns')
            ->assertSee('Rejected Fully Booked');

        $this->actingAs($designated)->get(route('hub.dashboard', $hub->id))
            ->assertOk()
            ->assertSee('Fully Booked Order')
            ->assertSeeInOrder([
                '<span class="hub-action-label">Fully Booked Order</span>',
                '<span class="hub-action-label">Fully Booked Returns</span>',
                '<span class="hub-action-label">Rejected Fully Booked</span>',
            ], false)
            ->assertDontSee('<span class="hub-action-label">Inventory</span>', false)
            ->assertDontSee('My Fully Booked Orders')
            ->assertDontSee('Fully Booked Orders')
            ->assertDontSee(route('inventory-transactions.fully-booked.index'), false)
            ->assertDontSee('Transaction Logs');
        $this->get(route('inventory-transactions.index'))->assertForbidden();
        $this->get(route('inventory-transactions.fully-booked.index'))->assertForbidden();

        $this->actingAs($notDesignated)
            ->get(route('inventory-transactions.sponsor.create', ['hub_id' => $hub->id]))
            ->assertForbidden();
    }

    public function test_fully_booked_orders_are_accessed_from_transaction_logs_not_sidebar(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('inventory-transactions.index'))
            ->assertOk()
            ->assertDontSee('Review attachments')
            ->assertDontSee('href="'.route('inventory-transactions.fully-booked.index').'" class="card', false);
    }

    public function test_transaction_log_event_fully_booked_shortcut_counts_unprocessed_orders(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $hub->id]);

        foreach ([
            ['number' => 'FB-BADGE-REVIEWED', 'status' => 'reviewed', 'pulled_out_at' => null],
            ['number' => 'FB-BADGE-PENDING', 'status' => 'pending', 'pulled_out_at' => null],
            ['number' => 'FB-BADGE-COMPLETE', 'status' => 'reviewed', 'pulled_out_at' => now()],
        ] as $orderData) {
            FullyBookedOrder::create([
                'order_number' => $orderData['number'],
                'store_hub_id' => $hub->id,
                'sales_staff_id' => $staff->id,
                'submitted_by' => $staff->id,
                'attachment_path' => 'fully-booked-orders/order.pdf',
                'original_filename' => 'order.pdf',
                'mime_type' => 'application/pdf',
                'status' => $orderData['status'],
                'pulled_out_at' => $orderData['pulled_out_at'],
            ]);
        }

        $this->actingAs($admin)
            ->get(route('inventory-transactions.index', ['hub_id' => $hub->id]))
            ->assertOk()
            ->assertSee('2 Fully Booked orders not yet processed')
            ->assertViewHas('fullyBookedPulloutCount', 2);
    }

    public function test_fully_booked_badge_shows_on_transaction_logs_not_inventory_verification(): void
    {
        $headOffice = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $branch = StoreHub::create([
            'name' => 'Branch Store', 'code' => 'BRANCH', 'status' => 'active', 'is_head_office' => false,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $branch->id]);

        foreach ([
            [$headOffice, 'FB-HO-PENDING', 'pending', null],
            [$branch, 'FB-BRANCH-REVIEWED', 'reviewed', null],
            [$branch, 'FB-BRANCH-PENDING', 'pending', null],
            [$branch, 'FB-BRANCH-REJECTED', 'rejected', null],
            [$branch, 'FB-BRANCH-COMPLETE', 'reviewed', now()],
        ] as [$hub, $number, $status, $pulledOutAt]) {
            FullyBookedOrder::create([
                'order_number' => $number,
                'store_hub_id' => $hub->id,
                'sales_staff_id' => $staff->id,
                'submitted_by' => $staff->id,
                'attachment_path' => 'fully-booked-orders/order.pdf',
                'original_filename' => 'order.pdf',
                'mime_type' => 'application/pdf',
                'status' => $status,
                'pulled_out_at' => $pulledOutAt,
            ]);
        }

        $transactionLogsResponse = $this->actingAs($admin)
            ->get(route('inventory-transactions.index', ['hub_id' => $branch->id]))
            ->assertOk()
            ->assertSee('Transaction Logs')
            ->assertSee('aria-label="2 unprocessed Fully Booked order(s) in Transaction Logs"', false)
            ->assertDontSee('aria-label="Pending inventory verification"', false)
            ->assertSee('BRANCH STORE')
            ->getContent();
        preg_match('~<a href="[^"]*inventory-transactions[^"]*"[^>]*>(.*?)</a>~s', $transactionLogsResponse, $transactionLogsLink);
        $this->assertNotEmpty($transactionLogsLink);
        $this->assertStringContainsString('bg-danger', $transactionLogsLink[1]);
        $this->assertStringNotContainsString('inventory item(s) awaiting verification', $transactionLogsResponse);

        $this->get(route('hub.dashboard', $branch->id))
            ->assertOk()
            ->assertSee('Verify Sales')
            ->assertSee('aria-label="2 unprocessed Fully Booked order(s) in Transaction Logs"', false)
            ->assertDontSee('inventory item(s) awaiting verification')
            ->assertSee('BRANCH STORE');

        PendingSale::create([
            'store_hub_id' => $branch->id,
            'sales_channel' => 'online',
            'invoice_number' => 'VERIFY-BADGE-001',
            'customer_name' => 'Verification Customer',
            'placed_order_date' => '2026-10-16',
            'items' => [],
            'status' => 'pending',
            'submitted_by' => $admin->id,
        ]);

        $this->get(route('hub.dashboard', $branch->id))
            ->assertOk()
            ->assertSee('aria-label="1 inventory item(s) awaiting verification"', false)
            ->assertSee('aria-label="2 unprocessed Fully Booked order(s) in Transaction Logs"', false);
    }

    public function test_sales_staff_fully_booked_order_tracking_is_paginated_six_per_page(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);

        foreach (range(1, 7) as $number) {
            FullyBookedOrder::create([
                'order_number' => 'FB-PAGE-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT),
                'store_hub_id' => $hub->id,
                'sales_staff_id' => $staff->id,
                'submitted_by' => $staff->id,
                'attachment_path' => 'fully-booked-orders/order.pdf',
                'original_filename' => 'order.pdf',
                'mime_type' => 'application/pdf',
                'status' => 'pending',
            ]);
        }

        $firstPage = $this->actingAs($staff)
            ->get(route('inventory-transactions.sponsor.create', [
                'hub_id' => $hub->id,
                'activity_type' => 'fully_booked',
            ]))
            ->assertOk()
            ->assertViewHas('fullyBookedOrders', fn ($orders) => $orders->total() === 7 && $orders->perPage() === 6)
            ->assertSee('FB-PAGE-007')
            ->assertSee('FB-PAGE-002')
            ->assertDontSee('FB-PAGE-001')
            ->assertSee('page=2')
            ->assertSee('placeholder="Search PO #"', false)
            ->assertSee('Page 1 of 2');
        $firstPageText = preg_replace('/\s+/', ' ', strip_tags($firstPage->getContent()));
        $this->assertSame(1, substr_count($firstPageText, 'Showing 1 to 6 of 7 results'));

        $secondPage = $this->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
            'page' => 2,
        ]))
            ->assertOk()
            ->assertSee('FB-PAGE-001')
            ->assertDontSee('FB-PAGE-002');
        $secondPageText = preg_replace('/\s+/', ' ', strip_tags($secondPage->getContent()));
        $this->assertSame(1, substr_count($secondPageText, 'Showing 7 to 7 of 7 results'));

        $searchResults = $this->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
            'fully_booked_order_search' => 'PAGE-001',
        ]))
            ->assertOk()
            ->assertViewHas('fullyBookedOrders', fn ($orders) => $orders->total() === 1 && $orders->perPage() === 6)
            ->assertSee('FB-PAGE-001')
            ->assertDontSee('FB-PAGE-002')
            ->assertSee('value="PAGE-001"', false)
            ->assertSee('Page 1 of 1');
        $searchResultsText = preg_replace('/\s+/', ' ', strip_tags($searchResults->getContent()));
        $this->assertSame(1, substr_count($searchResultsText, 'Showing 1 to 1 of 1 results'));
    }

    public function test_inventory_staff_selecting_fully_booked_can_preview_and_download_pending_attachments(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'name' => 'Fully Booked Staff',
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $path = $this->fakePdf('order-attachment.pdf')->store('fully-booked-orders', 'local');
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-FORM-001',
            'store_hub_id' => $hub->id,
            'sales_staff_id' => $staff->id,
            'submitted_by' => $staff->id,
            'attachment_path' => $path,
            'original_filename' => 'order-attachment.pdf',
            'mime_type' => 'application/pdf',
            'remarks' => 'Please pull these items carefully.',
            'status' => 'pending',
        ]);
        $attachment = $order->attachments()->create([
            'path' => $path,
            'original_filename' => 'order-attachment.pdf',
            'mime_type' => 'application/pdf',
        ]);

        $this->actingAs($inventoryStaff)
            ->get(route('inventory-transactions.sponsor.create', [
                'hub_id' => $hub->id,
                'activity_type' => 'fully_booked',
            ]))
            ->assertOk()
            ->assertSee('<title>Fully Booked</title>', false)
            ->assertSee('<h1 class="topbar-title">Fully Booked</h1>', false)
            ->assertDontSee('Event / Fully Booked')
            ->assertSee('<h2 id="activityHeadingTitle" class="page-hero-title">Fully Booked</h2>', false)
            ->assertSee('type="hidden" id="activityType" name="activity_type" value="fully_booked"', false)
            ->assertDontSee('<select id="activityType"', false)
            ->assertSee('Type product name, item code, or barcode')
            ->assertSee('role="listbox"', false)
            ->assertDontSee('<datalist id="fullyBookedProducts', false)
            ->assertSee('<div class="alert alert-light border small mb-0 fully-booked-request-remarks">', false)
            ->assertSee('.fully-booked-pullout-rows', false)
            ->assertSee('Orders Awaiting Inventory Pull-Out')
            ->assertSee('Available stock is physical Good stock minus quantities allocated to other sales channels.')
            ->assertSee('FB-FORM-001')
            ->assertSee('Request remarks:')
            ->assertSee('Please pull these items carefully.')
            ->assertSee('data-fully-booked-preview', false)
            ->assertDontSee('Preview Attachment')
            ->assertSee('fullyBookedAttachmentViewer')
            ->assertSee('fully-booked-viewer-previous', false)
            ->assertSee('fully-booked-viewer-next', false)
            ->assertSee('Download')
            ->assertSee(route('inventory-transactions.fully-booked.attachment', [
                'fullyBookedOrder' => $order,
                'attachment_id' => $attachment->id,
            ]), false)
            ->assertSee(route('inventory-transactions.fully-booked.pull-out', $order), false)
            ->assertDontSee('id="fullyBookedPageCancel"', false)
            ->assertSee('id="fullyBookedPageBack"', false)
            ->assertSee('Back to Transaction Logs')
            ->assertSee(route('inventory-transactions.index', ['hub_id' => $hub->id]), false)
            ->assertSee('Complete Order & Update Stock', false)
            ->assertSee('Export Excel')
            ->assertSee(route('inventory-transactions.fully-booked.export-worksheet', $order), false)
            ->assertSee('.fully-booked-pullout-rows.is-scrollable', false)
            ->assertSee('name="items[0][product_id]"', false)
            ->assertSee('name="items[0][stock_condition]"', false)
            ->assertDontSee('id="fullyBookedAttachment"', false);

        $exportScript = file_get_contents(public_path('js/fully-booked-pullout.js'));
        $this->assertIsString($exportScript);
        $this->assertStringContainsString('exportFullyBookedExcel', $exportScript);
        $this->assertStringNotContainsString('exportFullyBookedCsv', $exportScript);
        $this->assertStringContainsString('selectedProductIds(row)', $exportScript);
        $this->assertStringContainsString('(available stock: ${availableStockFor(product)})', $exportScript);
        $this->assertStringContainsString("url.searchParams.set('stock_channel', 'walk_in')", $exportScript);
        $this->assertStringContainsString('quantity.max = String(availableStock)', $exportScript);
        $this->assertStringContainsString('allRows.length >= 5', $exportScript);
        $this->assertStringContainsString('method: \'GET\'', $exportScript);
        $this->assertStringContainsString('/js/fully-booked-pullout.js?v=', $this->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()->getContent());
    }

    public function test_fully_booked_product_search_returns_matching_active_store_products(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $matchingProduct = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'CAD-001',
            'name' => 'Cadmium Red',
            'barcode' => '123456789',
            'stock' => 40,
            'damaged_stock' => 6,
            'status' => 'active',
        ]);
        ProductStockAllocation::create([
            'product_id' => $matchingProduct->id,
            'online' => 11,
            'online_store' => 1,
            'wholesale' => 9,
            'shopee' => 7,
            'lazada' => 5,
            'tiktok' => 3,
        ]);
        Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'BLUE-001',
            'name' => 'Cobalt Blue',
            'stock' => 7,
            'status' => 'inactive',
        ]);

        $this->actingAs($staff)
            ->getJson(route('hub.products.search.ajax', [
                'hubId' => $hub->id,
                'q' => 'cadmium',
                'active_only' => 1,
                'sort' => 'item_id',
                'stock_channel' => 'walk_in',
            ]))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $matchingProduct->id)
            ->assertJsonPath('0.name', 'Cadmium Red')
            ->assertJsonPath('0.barcode', '123456789')
            ->assertJsonPath('0.stock', 40)
            ->assertJsonPath('0.channel_available_stock', 4);
    }

    public function test_pending_fully_booked_export_uses_the_national_pullout_excel_template(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $salesStaff = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $hub->id]);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'FB-EXPORT-1',
            'name' => 'Exported Fully Booked Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-EXPORT-001',
            'store_hub_id' => $hub->id,
            'sales_staff_id' => $salesStaff->id,
            'submitted_by' => $salesStaff->id,
            'attachment_path' => 'fully-booked-orders/order.pdf',
            'original_filename' => 'order.pdf',
            'mime_type' => 'application/pdf',
            'remarks' => 'Excel export test',
            'status' => 'pending',
        ]);

        $response = $this->actingAs($inventoryStaff)
            ->get(route('inventory-transactions.fully-booked.export-worksheet', [
                'fullyBookedOrder' => $order,
                'items' => [['product_id' => $product->id, 'quantity' => 3]],
            ]))
            ->assertOk();

        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->baseResponse->headers->get('Content-Type')
        );
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $workbook = new \PharData($path, 0, null, \Phar::ZIP);
            $sheet = $workbook['xl/worksheets/sheet1.xml']->getContent();
            $styles = $workbook['xl/styles.xml']->getContent();
            $this->assertStringContainsString('FULLY BOOKED', $sheet);
            $this->assertStringContainsString('P.O. #: FB-EXPORT-001', $sheet);
            $this->assertStringContainsString('<c r="B1" s="6"', $sheet);
            $this->assertStringContainsString('<c r="D1" s="6"', $sheet);
            $this->assertStringContainsString('<c r="E1" s="6"', $sheet);
            $this->assertStringContainsString('<alignment vertical="top" wrapText="1"/>', $styles);
            $this->assertStringContainsString('Item ID', $sheet);
            $this->assertStringContainsString('r="A2" s="2"', $sheet);
            $this->assertStringContainsString('FB-EXPORT-1</t>', $sheet);
            $this->assertStringContainsString('r="1" ht="45"', $sheet);
            $this->assertStringContainsString('r="2" ht="35"', $sheet);
            $this->assertStringContainsString('r="3" ht="25"', $sheet);
            $this->assertStringContainsString('Product Item Name', $sheet);
            $this->assertStringContainsString('Actual Pull-out', $sheet);
            $this->assertStringContainsString($product->name, $sheet);
            $this->assertStringContainsString('Fully Booked Pullout', $sheet);
            $this->assertStringContainsString('<v>3</v>', $sheet);
            $this->assertStringContainsString('<v>10</v>', $sheet);
            $this->assertStringContainsString('Excel export test', $sheet);
            $this->assertStringContainsString('orientation="portrait"', $sheet);
            $this->assertStringContainsString('left="0.6" right="0.6" top="0.6" bottom="0.6"', $sheet);
        } finally {
            unset($workbook);
            unlink($path);
        }
    }

    public function test_completed_fully_booked_export_uses_saved_pullout_quantities(): void
    {
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $salesStaff = User::factory()->create(['role' => 'sales_marketing_staff', 'hub_id' => $hub->id]);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'FB-COMPLETE-1',
            'name' => 'Completed Fully Booked Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-COMPLETE-001',
            'store_hub_id' => $hub->id,
            'sales_staff_id' => $salesStaff->id,
            'submitted_by' => $salesStaff->id,
            'attachment_path' => 'fully-booked-orders/order.pdf',
            'original_filename' => 'order.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'pending',
        ]);

        $this->actingAs($inventoryStaff)
            ->post(route('inventory-transactions.fully-booked.pull-out', $order), [
                'items' => [['product_id' => $product->id, 'quantity' => 4]],
            ])->assertRedirect();

        $response = $this->get(route('inventory-transactions.fully-booked.export-worksheet', $order))
            ->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $workbook = new \PharData($path, 0, null, \Phar::ZIP);
            $sheet = $workbook['xl/worksheets/sheet1.xml']->getContent();
            $this->assertStringContainsString($product->name, $sheet);
            $this->assertStringContainsString('Fully Booked Pullout', $sheet);
            $this->assertStringContainsString('<v>4</v>', $sheet);
            $this->assertStringContainsString('<v>10</v>', $sheet);
        } finally {
            unset($workbook);
            unlink($path);
        }
    }

    public function test_fully_booked_pull_out_reduces_physical_stock_without_affecting_online_allocation_or_sales(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'FB-ALLOC-1',
            'name' => 'Fully Booked Allocated Product',
            'stock' => 20,
            'status' => 'active',
        ]);
        ProductStockAllocation::create([
            'product_id' => $product->id,
            'online' => 8,
            'wholesale' => 2,
            'shopee' => 1,
            'lazada' => 1,
            'tiktok' => 1,
        ]);
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-ALLOC-001',
            'store_hub_id' => $hub->id,
            'store_name' => 'Head Office',
            'sales_staff_id' => $staff->id,
            'submitted_by' => $staff->id,
            'attachment_path' => 'fully-booked-orders/order.pdf',
            'original_filename' => 'order.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'pending',
        ]);

        $this->actingAs($inventoryStaff)->post(route('inventory-transactions.fully-booked.pull-out', $order), [
            'items' => [['product_id' => $product->id, 'quantity' => 8]],
        ])->assertSessionHasErrors([
            'items' => 'Not enough unallocated good stock for Fully Booked Allocated Product. Available: 7.',
        ]);

        $this->assertSame(20, (int) $product->fresh()->stock);
        $this->assertNull($order->fresh()->pulled_out_at);

        $this->actingAs($inventoryStaff)->post(route('inventory-transactions.fully-booked.pull-out', $order), [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertRedirect();

        $this->assertSame(17, (int) $product->fresh()->stock);
        $this->assertSame(8, (int) $product->stockAllocation()->value('online'));
        $listedProduct = $this->get(route('stock-allocation.index', ['hub_id' => $hub->id]))
            ->assertOk()
            ->viewData('products')
            ->getCollection()
            ->firstWhere('id', $product->id);
        $this->assertSame(17, $listedProduct->physical_stock_total);
        $this->assertSame(8, $listedProduct->allocation_values['online']);
        $this->assertSame(0, $listedProduct->sold_values->get('online', 0));
        $this->assertFalse($listedProduct->sold_values->has('fully_booked'));

        $damagedProduct = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'FB-DAMAGED-1',
            'name' => 'Fully Booked Damaged Product',
            'stock' => 0,
            'damaged_stock' => 2,
            'status' => 'active',
        ]);
        ProductStockAllocation::create(['product_id' => $damagedProduct->id, 'online' => 1]);
        $damagedOrder = FullyBookedOrder::create([
            'order_number' => 'FB-DAMAGED-001',
            'store_hub_id' => $hub->id,
            'store_name' => 'Head Office',
            'sales_staff_id' => $staff->id,
            'submitted_by' => $staff->id,
            'attachment_path' => 'fully-booked-orders/damaged.pdf',
            'original_filename' => 'damaged.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'pending',
        ]);

        $this->actingAs($inventoryStaff)->post(route('inventory-transactions.fully-booked.pull-out', $damagedOrder), [
            'items' => [[
                'product_id' => $damagedProduct->id,
                'quantity' => 1,
                'stock_condition' => 'damaged',
            ]],
        ])->assertSessionHasErrors('items.0.stock_condition');

        $this->assertSame(0, (int) $damagedProduct->fresh()->stock);
        $this->assertSame(2, (int) $damagedProduct->fresh()->damaged_stock);
        $this->assertSame(1, (int) $damagedProduct->stockAllocation()->value('online'));
        $this->assertDatabaseMissing('fully_booked_order_items', [
            'fully_booked_order_id' => $damagedOrder->id,
            'product_id' => $damagedProduct->id,
            'stock_condition' => 'damaged',
            'quantity' => 1,
        ]);
    }

    public function test_fully_booked_return_log_displays_its_source_attachment(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Fully Booked Return Hub',
            'code' => 'FB-RETURN',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $path = $this->fakePdf('fully-booked-return.pdf')->store('fully-booked-orders', 'local');
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-RETURN-001',
            'store_hub_id' => $hub->id,
            'sales_staff_id' => $staff->id,
            'submitted_by' => $staff->id,
            'attachment_path' => $path,
            'original_filename' => 'fully-booked-return.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'reviewed',
        ]);
        $sale = SalesTransaction::create([
            'store_hub_id' => $hub->id,
            'user_id' => $staff->id,
            'channel_type' => 'fully_booked',
            'status' => 'confirmed',
            'order_date' => '2026-09-30',
            'order_number' => $order->order_number,
            'customer_name' => 'Fully Booked Customer',
        ]);
        $product = Product::create([
            'name' => 'Returned Fully Booked Product',
            'item_id' => 'FB-RETURN-ITEM',
            'store_hub_id' => $hub->id,
            'stock' => 2,
            'status' => 'active',
        ]);
        InventoryTransaction::create([
            'reference' => $order->order_number,
            'type' => 'return',
            'store_hub_id' => $hub->id,
            'product_id' => $product->id,
            'channel' => 'fully_booked',
            'quantity' => 1,
            'condition' => 'good',
            'occurred_on' => '2026-10-01',
            'created_by' => $admin->id,
            'sales_transaction_id' => $sale->id,
        ]);

        $this->actingAs($admin)
            ->get(route('inventory-transactions.index', ['hub_id' => $hub->id, 'type' => 'return']))
            ->assertOk()
            ->assertSee('Return P.O. # '.$order->order_number)
            ->assertSee('Fully Booked attachment')
            ->assertSee(route('inventory-transactions.fully-booked.attachment', $order), false)
            ->assertSee('fully-booked-return.pdf')
            ->assertSee('class="fully-booked-pdf"', false);
    }

    public function test_fully_booked_returns_are_visible_to_designated_staff_and_return_notification_opens_them(): void
    {
        $hub = StoreHub::create([
            'name' => 'Fully Booked Returns Hub',
            'code' => 'FB-RETURNS',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff']);
        $otherStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['online'],
        ]);
        $sale = SalesTransaction::create([
            'store_hub_id' => $hub->id,
            'user_id' => $staff->id,
            'channel_type' => 'fully_booked',
            'status' => 'confirmed',
            'order_date' => '2026-10-01',
            'order_number' => 'FB-RETURN-VIEW-001',
            'customer_name' => 'Fully Booked Customer',
        ]);
        $product = Product::create([
            'name' => 'Returned Fully Booked Product',
            'item_id' => 'FB-RETURN-VIEW-ITEM',
            'store_hub_id' => $hub->id,
            'stock' => 4,
            'status' => 'active',
        ]);
        $item = TransactionItem::create([
            'transaction_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price' => 25,
            'discount_percentage' => 0,
            'line_total' => 50,
        ]);
        InventoryTransaction::create([
            'reference' => $sale->order_number,
            'type' => 'return',
            'store_hub_id' => $hub->id,
            'product_id' => $product->id,
            'transaction_item_id' => $item->id,
            'sales_transaction_id' => $sale->id,
            'channel' => 'fully_booked',
            'quantity' => 1,
            'condition' => 'good',
            'occurred_on' => '2026-10-02',
            'notes' => 'Keep packaging intact',
            'created_by' => $inventoryStaff->id,
        ]);

        $returnsUrl = route('hub.fully-booked-returns', ['hub' => $hub->id]);
        $this->actingAs($staff)
            ->get($returnsUrl)
            ->assertOk()
            ->assertSee('Fully Booked Returns')
            ->assertSee('FB-RETURN-VIEW-001')
            ->assertSee('Returned Fully Booked Product')
            ->assertSee('Good: 1')
            ->assertSee('Keep packaging intact')
            ->assertDontSee('>Clear</a>', false)
            ->assertSeeInOrder([
                '<th>Condition summary</th>',
                '<th>Notes</th>',
                '<th class="text-end pe-3">Action</th>',
            ], false)
            ->assertViewHas('transactions', fn ($transactions) => $transactions->total() === 1);

        $this->get(route('hub.dashboard', $hub->id))
            ->assertOk()
            ->assertSee('Fully Booked Returns')
            ->assertSee($returnsUrl, false);
        $this->actingAs($otherStaff)->get($returnsUrl)->assertForbidden();

        $this->actingAs($inventoryStaff)->post(route('inventory-transactions.return.store'), [
            'type' => 'return',
            'store_hub_id' => $hub->id,
            'occurred_on' => '2026-10-03',
            'channel' => 'fully_booked',
            'sales_transaction_id' => $sale->id,
            'reference' => $sale->order_number,
            'items' => [[
                'product_id' => $product->id,
                'transaction_item_id' => $item->id,
                'good_quantity' => 0,
                'damaged_quantity' => 1,
            ]],
        ])->assertRedirect();

        $notification = $staff->notifications()->where('data->event', 'return_recorded')->sole();
        $this->assertSame($returnsUrl, $notification->data['url']);
        $this->assertStringContainsString('Fully Booked Returns', $notification->data['message']);

        $legacyNotification = $staff->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => InventoryWorkflowNotification::class,
            'data' => [
                'event' => 'return_recorded',
                'channel' => 'fully_booked',
                'hub_id' => $hub->id,
                'url' => route('hub.report', ['hub' => $hub->id, 'channel' => 'fully_booked']),
            ],
        ]);
        $this->actingAs($staff)->get(route('notifications.read', $legacyNotification->id))
            ->assertRedirect($returnsUrl);
    }

    public function test_inventory_staff_can_reject_fully_booked_order_with_reason_and_notify_submitter(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office',
            'code' => 'HO',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $hub->id]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff']);
        $otherStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $path = $this->fakePdf('rejection-order.pdf')->store('fully-booked-orders', 'local');
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-REJECT-001',
            'store_hub_id' => $hub->id,
            'sales_staff_id' => $staff->id,
            'submitted_by' => $staff->id,
            'attachment_path' => $path,
            'original_filename' => 'rejection-order.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'reviewed',
        ]);

        $pullOutPage = $this->actingAs($inventoryStaff)
            ->get(route('inventory-transactions.sponsor.create', [
                'hub_id' => $hub->id,
                'activity_type' => 'fully_booked',
            ]));
        $pullOutPage->assertOk()
            ->assertSee('Reject Order')
            ->assertSee('name="rejection_reason"', false)
            ->assertSee(route('inventory-transactions.fully-booked.reject', $order), false);

        $this->patch(route('inventory-transactions.fully-booked.reject', $order), [])
            ->assertSessionHasErrors('rejection_reason');
        $this->patch(route('inventory-transactions.fully-booked.reject', $order), [
            'rejection_reason' => 'The attachment is missing the requested quantities.',
        ])->assertRedirect(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertSessionHas('success');

        $this->assertDatabaseHas('fully_booked_orders', [
            'id' => $order->id,
            'status' => 'rejected',
            'reviewed_by' => $inventoryStaff->id,
            'rejection_reason' => 'The attachment is missing the requested quantities.',
            'pulled_out_at' => null,
        ]);
        $this->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()->assertViewHas('fullyBookedOrders', fn ($orders) => ! $orders->contains('id', $order->id));
        $this->actingAs($inventoryStaff)
            ->get(route('inventory-transactions.index', [
                'hub_id' => $hub->id,
                'type' => 'fully_booked',
                'status' => 'rejected',
            ]))
            ->assertOk()
            ->assertSee('FB-REJECT-001')
            ->assertSee('Order rejected')
            ->assertDontSee('<span class="badge mt-1 d-table text-bg-danger">REJECTED</span>', false)
            ->assertSee('The attachment is missing the requested quantities.');

        $rejectedUrl = route('hub.fully-booked-rejected', ['hub' => $hub->id]);
        $notification = $staff->notifications()->where('data->event', 'fully_booked_rejected')->sole();
        $this->assertSame($rejectedUrl, $notification->data['url']);
        $this->assertSame('FB-REJECT-001', $notification->data['reference']);
        $this->assertStringContainsString('The attachment is missing the requested quantities.', $notification->data['message']);

        $this->actingAs($staff)->get($rejectedUrl)
            ->assertOk()
            ->assertSee('FB-REJECT-001')
            ->assertSee('The attachment is missing the requested quantities.')
            ->assertSee(route('inventory-transactions.fully-booked.attachment', $order), false);
        $this->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))
            ->assertOk()
            ->assertSee('Rejected')
            ->assertSee('Rejected by')
            ->assertSee('The attachment is missing the requested quantities.');
        $this->get(route('hub.dashboard', $hub->id))
            ->assertOk()
            ->assertSeeInOrder([
                '<span class="hub-action-label">Fully Booked Returns</span>',
                '<span class="hub-action-label">Rejected Fully Booked</span>',
            ], false)
            ->assertDontSee('<span class="hub-action-label">Inventory</span>', false);
        $this->actingAs($otherStaff)->get($rejectedUrl)
            ->assertOk()
            ->assertDontSee('FB-REJECT-001')
            ->assertSee('You do not have any rejected Fully Booked orders.');
        $this->actingAs($admin)->get($rejectedUrl)
            ->assertOk()
            ->assertSee('FB-REJECT-001')
            ->assertSee('The attachment is missing the requested quantities.');
        $this->actingAs($staff)->get(route('notifications.read', $notification->id))
            ->assertRedirect($rejectedUrl);
        $this->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('fa-circle-xmark');
    }

    public function test_other_fully_booked_store_requires_and_saves_a_specified_name(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);

        $this->actingAs($staff)->post(route('fully-booked-orders.store'), [
            'store_selection' => 'other',
            'po_number' => 'PO-OTHER-VALIDATION',
            'attachment' => $this->fakePdf(),
        ])->assertSessionHasErrors('other_store_name');

        $this->post(route('fully-booked-orders.store'), [
            'store_selection' => 'other',
            'other_store_name' => 'Downtown Bookshop',
            'po_number' => 'PO-OTHER-001',
            'attachment' => $this->fakePdf(),
        ])->assertSessionHasNoErrors();

        $this->assertSame('Downtown Bookshop', FullyBookedOrder::sole()->store_name);
    }

    public function test_fully_booked_submission_requires_a_unique_po_number(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);

        $this->actingAs($staff)->post(route('fully-booked-orders.store'), [
            'store_selection' => (string) $hub->id,
            'attachment' => $this->fakePdf('missing-po.pdf'),
        ])->assertSessionHasErrors('po_number');

        $this->post(route('fully-booked-orders.store'), [
            'store_selection' => (string) $hub->id,
            'po_number' => 'PO-UNIQUE-001',
            'attachment' => $this->fakePdf('first-po.pdf'),
        ])->assertSessionHasNoErrors();

        $this->post(route('fully-booked-orders.store'), [
            'store_selection' => (string) $hub->id,
            'po_number' => 'PO-UNIQUE-001',
            'attachment' => $this->fakePdf('duplicate-po.pdf'),
        ])->assertSessionHasErrors('po_number');

        $this->assertDatabaseCount('fully_booked_orders', 1);
        $this->assertSame('PO-UNIQUE-001', FullyBookedOrder::sole()->order_number);
    }

    public function test_fully_booked_submission_accepts_multiple_attachments_for_gallery_preview(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);

        $this->actingAs($staff)
            ->get(route('inventory-transactions.sponsor.create', [
                'hub_id' => $hub->id,
                'activity_type' => 'fully_booked',
            ]))
            ->assertOk()
            ->assertSee('name="attachments[]"', false)
            ->assertSee('multiple required', false)
            ->assertSee('fullyBookedUploadList')
            ->assertSee('fullyBookedAttachmentViewer');

        $poNumber = 'PO-GALLERY-001';
        $response = $this->post(route('fully-booked-orders.store'), [
            'store_selection' => (string) $hub->id,
            'po_number' => $poNumber,
            'attachments' => [
                $this->fakePdf('first-order-page.pdf'),
                $this->fakePdf('second-order-page.pdf'),
            ],
        ])->assertSessionHasNoErrors();

        $order = FullyBookedOrder::with('attachments')->sole();
        $this->assertCount(2, $order->attachments);
        $this->assertSame($poNumber, $order->order_number);
        $this->assertSame('first-order-page.pdf', $order->attachments[0]->original_filename);
        $this->assertSame($order->attachments[0]->path, $order->attachment_path);
        $response->assertSessionHas('success', 'Fully Booked P.O. '.$poNumber.' submitted for review.');
        foreach ($order->attachments as $attachment) {
            Storage::disk('local')->assertExists($attachment->path);
            $this->actingAs($staff)->get(route('inventory-transactions.fully-booked.attachment', [
                'fullyBookedOrder' => $order,
                'attachment_id' => $attachment->id,
            ]))->assertOk();
        }
        $trackingResponse = $this->actingAs($staff)->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()
            ->assertSee('P.O. # '.$poNumber)
            ->assertDontSee('Generated automatically when submitted');
        $this->assertSame(2, substr_count($trackingResponse->getContent(), 'class="fully-booked-attachment-thumb"'));
    }

    public function test_designated_staff_can_submit_an_attachment_for_private_inventory_review(): void
    {
        config(['filesystems.attachment_disks.inventory' => 'inventory-attachments']);
        Storage::fake('inventory-attachments');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'name' => 'Fully Booked Staff',
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $hub->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'name' => 'Unaffected Product',
            'item_id' => 'FB-1',
            'description' => 'Fully Booked product description',
            'barcode' => '00123456789012345678',
            'store_hub_id' => $hub->id,
            'stock' => 12,
            'status' => 'active',
        ]);

        $otherStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $response = $this->actingAs($staff)->post(route('fully-booked-orders.store'), [
            'sales_staff_id' => $otherStaff->id,
            'store_selection' => (string) $hub->id,
            'po_number' => 'PO-PRIVATE-001',
            'attachment' => $this->fakePdf(),
            'customer_name' => 'Juan Dela Cruz',
            'contact_number' => '09171234567',
            'remarks' => 'Please prioritize this order.',
        ])->assertSessionHasNoErrors();

        $order = FullyBookedOrder::sole();
        $secondAttachmentPath = $this->fakePdf('second-order-page.pdf')
            ->store('fully-booked-orders', 'inventory-attachments');
        $secondAttachment = $order->attachments()->create([
            'path' => $secondAttachmentPath,
            'original_filename' => 'second-order-page.pdf',
            'mime_type' => 'application/pdf',
        ]);
        $orderNumber = 'PO-PRIVATE-001';
        $this->assertSame($orderNumber, $order->order_number);
        Storage::disk('inventory-attachments')->assertExists($order->attachment_path);
        $this->assertSame($staff->id, $order->sales_staff_id);
        $this->assertSame($staff->id, $order->submitted_by);
        $this->assertSame('HEAD OFFICE', $order->store_name);
        $this->assertSame('Juan Dela Cruz', $order->customer_name);
        $this->assertSame('09171234567', $order->contact_number);
        $this->assertSame('Please prioritize this order.', $order->remarks);
        $this->assertSame('pending', $order->status);
        $this->assertSame(12, $product->fresh()->stock);
        $this->assertSame(1, $inventoryStaff->notifications()->count());
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(
            route('inventory-transactions.sponsor.create', [
                'hub_id' => $hub->id,
                'activity_type' => 'fully_booked',
            ]),
            $inventoryStaff->notifications()->first()->data['url']
        );
        $response->assertRedirect(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]));
        $response->assertSessionHas('success', 'Fully Booked P.O. '.$orderNumber.' submitted for review.');
        $this->actingAs($staff)->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()
            ->assertSee('id="fullyBookedRemarks"', false)
            ->assertSee('My Fully Booked Orders')
            ->assertSee('Pending inventory pull-out')
            ->assertSee('Store: HEAD OFFICE')
            ->assertSee('Please prioritize this order.')
            ->assertSee($orderNumber)
            ->assertDontSee('View Items');

        $previewUrl = route('inventory-transactions.fully-booked.attachment', $order);
        $this->actingAs($inventoryStaff)->get(route('inventory-transactions.index', [
            'type' => 'fully_booked',
        ]))->assertOk()
            ->assertViewHas('transactions', fn ($logs) => $logs->total() === 0)
            ->assertDontSee($previewUrl, false)
            ->assertDontSee('Please prioritize this order.')
            ->assertDontSee(route('inventory-transactions.fully-booked.pull-out', $order), false)
            ->assertDontSee('name="items[0][product_id]"', false)
            ->assertDontSee('Complete Order & Update Stock', false);
        $this->get(route('inventory-transactions.index'))
            ->assertOk()
            ->assertViewHas('transactions', fn ($logs) => $logs->total() === 0);
        $this->get(route('inventory-transactions.index', [
            'type' => 'fully_booked',
            'status' => 'reviewed',
        ]))->assertOk()
            ->assertViewHas('transactions', fn ($logs) => $logs->total() === 0);
        $this->get(route('inventory-transactions.fully-booked.index'))
            ->assertRedirect(route('inventory-transactions.index', ['type' => 'fully_booked']));
        $this->get($previewUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('inventory-transactions.fully-booked.attachment', [
            'fullyBookedOrder' => $order,
            'download' => 1,
        ]))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="order.pdf"');

        $this->actingAs($inventoryStaff)->post(route('inventory-transactions.fully-booked.pull-out', $order), [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertRedirect(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertSessionHas('success', 'Fully Booked order completed and stock updated.');
        $this->assertSame(9, $product->fresh()->stock);
        $this->assertDatabaseHas('fully_booked_order_items', [
            'fully_booked_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'reference' => $orderNumber,
            'type' => 'sponsor_workshop',
            'channel' => 'fully_booked',
            'quantity' => 3,
        ]);
        $fullyBookedSale = SalesTransaction::where('order_number', $orderNumber)->sole();
        $this->assertSame('fully_booked', $fullyBookedSale->channel_type);
        $this->assertSame('Juan Dela Cruz', $fullyBookedSale->customer_name);
        $this->assertSame('09171234567', $fullyBookedSale->contact_number);
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $fullyBookedSale->id,
            'product_id' => $product->id,
            'quantity' => 3,
        ]);
        $this->getJson(route('inventory-transactions.return.sales', [
            'hub_id' => $hub->id,
            'channel' => 'fully_booked',
            'date' => $fullyBookedSale->order_date->toDateString(),
        ]))
            ->assertOk()
            ->assertJsonPath('orders.0.id', $fullyBookedSale->id)
            ->assertJsonPath('orders.0.order_number', $orderNumber);
        $this->getJson(route('inventory-transactions.return.sales', [
            'hub_id' => $hub->id,
            'channel' => 'fully_booked',
            'date' => $fullyBookedSale->order_date->toDateString(),
            'transaction_id' => $fullyBookedSale->id,
        ]))
            ->assertOk()
            ->assertJsonPath('transaction.fully_booked_attachment.url', $previewUrl)
            ->assertJsonPath('transaction.fully_booked_attachment.file_name', $order->original_filename)
            ->assertJsonPath('transaction.fully_booked_attachment.mime_type', 'application/pdf');
        $transactionLogResponse = $this->get(route('inventory-transactions.index', ['type' => 'fully_booked']))
            ->assertOk()
            ->assertSee('fully-booked-detail-summary', false)
            ->assertSee('fully-booked-detail-meta', false)
            ->assertSee('Juan Dela Cruz')
            ->assertSee('09171234567')
            ->assertSee('fully-booked-log-attachment-gallery', false)
            ->assertSee('fullyBookedLogAttachmentViewer', false)
            ->assertSee('fully-booked-log-viewer-previous', false)
            ->assertSee('fully-booked-log-viewer-next', false)
            ->assertSee('data-fully-booked-log-preview', false)
            ->assertSee('second-order-page.pdf')
            ->assertSee(route('inventory-transactions.fully-booked.attachment', [
                'fullyBookedOrder' => $order,
                'attachment_id' => $secondAttachment->id,
            ]), false)
            ->assertDontSee('target="_blank" rel="noopener"><i class="fa-solid fa-eye me-1"></i>Preview</a>', false)
            ->assertSee('fully-booked-detail-items', false)
            ->assertSee('aria-label="Items pulled out"', false)
            ->assertSee('scrollbar-gutter: stable', false)
            ->assertSee('Items Pulled Out')
            ->assertSee('export-fully-booked-xlsx', false)
            ->assertSee('Export Excel')
            ->assertSee(route('inventory-transactions.fully-booked.export-worksheet', $order), false)
            ->assertSee('data-barcode="00123456789012345678"', false)
            ->assertSee('data-stock="9"', false)
            ->assertSee('Unaffected Product')
            ->assertSee('Please prioritize this order.')
            ->assertDontSee('class="btn-close"', false)
            ->assertSee('data-bs-backdrop="static" data-bs-keyboard="false"', false)
            ->assertSee('<div class="modal-footer">', false)
            ->assertSee('data-bs-dismiss="modal">Close</button>', false)
            ->assertDontSee('<iframe src="'.$previewUrl.'"', false)
            ->assertDontSee('<img src="'.$previewUrl.'"', false)
            ->assertDontSee('PENDING PULL-OUT')
            ->assertDontSee('Pending inventory pull-out');
        $this->assertSame(2, substr_count($transactionLogResponse->getContent(), 'data-fully-booked-log-preview data-preview-url'));
        $this->assertSame(1, $staff->notifications()->where('data->event', 'fully_booked_completed')->count());
        $completionNotification = $staff->notifications()->where('data->event', 'fully_booked_completed')->first();
        $this->assertSame($orderNumber, $completionNotification->data['reference']);
        $this->assertSame(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]), $completionNotification->data['url']);
        $this->actingAs($staff)->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()
            ->assertSee('Stock updated')
            ->assertSee($orderNumber)
            ->assertSee('fully-booked-tracking-panel', false)
            ->assertSee('fully-booked-tracking-card', false)
            ->assertSee('Juan Dela Cruz')
            ->assertSee('09171234567')
            ->assertSee('View Items')
            ->assertSee('data-bs-target="#fullyBookedItemsModal'.$order->id.'"', false)
            ->assertSee('data-bs-backdrop="static" data-bs-keyboard="false"', false)
            ->assertSee('modal fade fully-booked-items-modal', false)
            ->assertSee("document.querySelectorAll('.fully-booked-items-modal').forEach(modal => document.body.appendChild(modal));", false)
            ->assertSee('Items for P.O. # '.$orderNumber)
            ->assertSee('1 item line(s) &middot; 3 total quantity', false)
            ->assertSee('fully-booked-tracking-items', false)
            ->assertSee('Items pulled out for '.$orderNumber)
            ->assertSee('Unaffected Product')
            ->assertSee('Item ID: FB-1')
            ->assertSee('Qty 3')
            ->assertDontSee('class="btn-close"', false)
            ->assertDontSee('Pending inventory pull-out');
        $this->actingAs($inventoryStaff)->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()
            ->assertSee('0 pending')
            ->assertSee('There are no Fully Booked attachments awaiting pull-out.')
            ->assertSee('id="fullyBookedPageBack"', false)
            ->assertSee(route('inventory-transactions.index', ['hub_id' => $hub->id]), false);
        $this->actingAs($otherStaff)->get(route('inventory-transactions.sponsor.create', [
            'hub_id' => $hub->id,
            'activity_type' => 'fully_booked',
        ]))->assertOk()
            ->assertDontSee($orderNumber)
            ->assertDontSee('View Items');
        $this->actingAs($inventoryStaff)
            ->post(route('inventory-transactions.fully-booked.pull-out', $order), [
                'items' => [['product_id' => $product->id, 'quantity' => 3]],
            ])->assertStatus(409);

        $this->actingAs($inventoryStaff)->patch(route('inventory-transactions.fully-booked.review', $order))
            ->assertSessionHas('success', 'Fully Booked attachment marked as reviewed.');
        $this->assertDatabaseHas('fully_booked_orders', [
            'id' => $order->id,
            'status' => 'reviewed',
            'reviewed_by' => $inventoryStaff->id,
        ]);
        $this->assertSame(9, $product->fresh()->stock);
    }

    public function test_fully_booked_upload_rejects_staff_without_channel_designation(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $authorizedStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $unauthorizedStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['online'],
        ]);

        $this->actingAs($authorizedStaff)->post(route('fully-booked-orders.store'), [
            'sales_staff_id' => $unauthorizedStaff->id,
            'store_selection' => (string) $hub->id,
            'po_number' => 'PO-AUTHORIZED-001',
            'attachment' => $this->fakePdf(),
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fully_booked_orders', [
            'sales_staff_id' => $authorizedStaff->id,
            'submitted_by' => $authorizedStaff->id,
        ]);

        $this->actingAs($unauthorizedStaff)->post(route('fully-booked-orders.store'), [
            'sales_staff_id' => $authorizedStaff->id,
            'attachment' => $this->fakePdf(),
        ])->assertForbidden();
        $this->assertDatabaseCount('fully_booked_orders', 1);
    }

    public function test_non_inventory_staff_cannot_review_or_preview_another_staff_attachment(): void
    {
        Storage::fake('local');
        $hub = StoreHub::create([
            'name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true,
        ]);
        $staff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $otherStaff = User::factory()->create([
            'role' => 'sales_marketing_staff',
            'hub_id' => $hub->id,
            'sales_channels' => ['fully_booked'],
        ]);
        $path = $this->fakePdf('private.pdf')->store('fully-booked-orders', 'local');
        $order = FullyBookedOrder::create([
            'order_number' => 'FB-PRIVATE',
            'store_hub_id' => $hub->id,
            'sales_staff_id' => $otherStaff->id,
            'submitted_by' => $otherStaff->id,
            'attachment_path' => $path,
            'original_filename' => 'private.pdf',
            'mime_type' => 'application/pdf',
            'status' => 'pending',
        ]);

        $this->actingAs($staff)->get(route('inventory-transactions.fully-booked.attachment', $order))
            ->assertForbidden();
        $this->patch(route('inventory-transactions.fully-booked.review', $order))
            ->assertForbidden();
        $this->post(route('inventory-transactions.fully-booked.pull-out', $order))
            ->assertForbidden();
        $this->assertSame('pending', $order->fresh()->status);
    }

    private function fakePdf(string $name = 'order.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF"
        );
    }
}
