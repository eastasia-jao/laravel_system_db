<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use App\Models\User;
use App\Support\ProductExportWorkbook;
use App\Support\CsvIdentifier;
use App\Support\XlsxTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class StockAllocationHeadOfficeScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_good_units_can_be_allocated_and_condition_label_is_hidden(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-DAMAGED', 'status' => 'active', 'is_head_office' => true]);
        $product = Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'CANVAS-24X24',
            'name' => 'Fredrix Stretched Canvas Roll Label 24x24',
            'stock' => 47,
            'damaged_stock' => 1,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $headOffice->id]);

        $response = $this->actingAs($admin)->get(route('stock-allocation.index', ['hub_id' => $headOffice->id]));
        $response->assertOk()
            ->assertSee('<th>Online</th>', false)
            ->assertDontSee('Online / Event / Restock')
            ->assertSee('Total Physical Stocks')
            ->assertSee('Total Channel Allocations')
            ->assertDontSee('Total Allocated Remaining')
            ->assertSee('<span class="total-physical-stock">47</span>', false)
            ->assertDontSee('Good Stock:')
            ->assertDontSee('Damaged Stock:')
            ->assertSee('max="47"', false);
        $this->assertSame(7, substr_count($response->getContent(), '<col class="channel-column">'));

        $this->post(route('stock-allocation.update'), [
            'hub_id' => $headOffice->id,
            'allocations' => [
                $product->id => ['online' => 48, 'wholesale' => 0, 'shopee' => 0, 'lazada' => 0, 'tiktok' => 0],
            ],
        ])->assertUnprocessable();

        $this->post(route('stock-allocation.update'), [
            'hub_id' => $headOffice->id,
            'allocations' => [
                $product->id => ['online' => 10, 'wholesale' => 7, 'shopee' => 10, 'lazada' => 10, 'tiktok' => 10],
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $savedAllocation = ProductStockAllocation::where('product_id', $product->id)->firstOrFail();
        $this->assertSame(47, array_sum($savedAllocation->only(['online', 'wholesale', 'shopee', 'lazada', 'tiktok'])));
        $this->assertSame(1, (int) $product->fresh()->damaged_stock);
    }

    public function test_all_stores_allocation_scope_only_lists_head_office_hubs_and_products(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-ALLOC', 'status' => 'active', 'is_head_office' => true]);
        $branch = StoreHub::create(['name' => 'Branch Store', 'code' => 'BR-ALLOC', 'status' => 'active', 'is_head_office' => false]);
        Product::create(['store_hub_id' => $headOffice->id, 'item_id' => 'HO-ITEM', 'name' => 'Head Office Item', 'stock' => 10, 'status' => 'active']);
        Product::create(['store_hub_id' => $branch->id, 'item_id' => 'BR-ITEM', 'name' => 'Branch Item', 'stock' => 10, 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->get(route('stock-allocation.index'));

        $response->assertOk()
            ->assertSee('HEAD OFFICE')
            ->assertSee('Head Office Item')
            ->assertDontSee('Branch Item')
            ->assertSee('name="hub_id" value="'.$headOffice->id.'"', false)
            ->assertViewHas('hub', fn ($hub) => $hub?->id === $headOffice->id);
        preg_match('/<select name="hub_id".*?<\/select>/s', $response->getContent(), $selector);
        $this->assertEmpty($selector);
        $this->assertSame([$headOffice->id], $response->viewData('allocationHubs')->modelKeys());
        $this->assertSame([$headOffice->id], $response->viewData('products')->getCollection()->pluck('store_hub_id')->unique()->all());
    }

    public function test_stock_allocation_shows_hub_selector_when_multiple_head_offices_exist(): void
    {
        StoreHub::create(['name' => 'First Head Office', 'code' => 'HO-FIRST', 'status' => 'active', 'is_head_office' => true]);
        StoreHub::create(['name' => 'Second Head Office', 'code' => 'HO-SECOND', 'status' => 'active', 'is_head_office' => true]);

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('stock-allocation.index'));

        $response->assertOk()
            ->assertSee('<select name="hub_id"', false)
            ->assertSee('FIRST HEAD OFFICE')
            ->assertSee('SECOND HEAD OFFICE')
            ->assertSee('<option value="">All stores</option>', false);
    }

    public function test_stock_allocation_search_matches_product_description_on_screen_and_in_export(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-DESCRIPTION', 'status' => 'active', 'is_head_office' => true]);
        Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'DESC-MATCH',
            'name' => 'Matching Product',
            'description' => 'Archival cotton paper for watercolor studies',
            'stock' => 10,
            'status' => 'active',
        ]);
        Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'DESC-OTHER',
            'name' => 'Other Product',
            'description' => 'Synthetic brush set',
            'stock' => 10,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('stock-allocation.index', ['hub_id' => $headOffice->id, 'search' => 'watercolor']))
            ->assertOk()
            ->assertSee('Matching Product')
            ->assertDontSee('Other Product')
            ->assertSee('Product name, description, item ID, or barcode');

        $export = $this->actingAs($admin)->post(route('stock-allocation.export'), [
            'hub_id' => $headOffice->id,
            'search' => 'watercolor',
            'export_scope' => 'all',
        ]);
        $export->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'allocation-description-search') ?: '/tmp/allocation-description-search.xlsx';
        file_put_contents($path, $export->getContent());
        $rows = XlsxTable::read($path);
        @unlink($path);

        $this->assertSame(['ITEM ID', 'Product Name'], array_slice($rows[0], 0, 2));
        $this->assertCount(2, $rows);
        $this->assertSame('Matching Product', $rows[1][1]);
    }

    public function test_non_head_office_hub_cannot_be_opened_in_stock_allocations(): void
    {
        $branch = StoreHub::create(['name' => 'Branch Store', 'code' => 'BR-ALLOC', 'status' => 'active', 'is_head_office' => false]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('stock-allocation.index', ['hub_id' => $branch->id]))
            ->assertForbidden();
    }

    public function test_staff_assigned_to_non_head_office_branch_cannot_open_stock_allocations(): void
    {
        $branch = StoreHub::create(['name' => 'Branch Store', 'code' => 'BR-ALLOC', 'status' => 'active', 'is_head_office' => false]);
        $staff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $branch->id]);

        $this->actingAs($staff)
            ->get(route('stock-allocation.index'))
            ->assertForbidden();
    }

    public function test_admin_assigned_to_a_branch_can_manage_head_office_stock_allocations(): void
    {
        $branch = StoreHub::create(['name' => 'Admin Branch', 'code' => 'ADMIN-BR', 'status' => 'active', 'is_head_office' => false]);
        $headOffice = StoreHub::create(['name' => 'Admin Head Office', 'code' => 'ADMIN-HO', 'status' => 'active', 'is_head_office' => true]);
        $product = Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'ADMIN-GLOBAL-ALLOC',
            'name' => 'Admin Global Allocation Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $branch->id]);

        $this->actingAs($admin)
            ->get(route('stock-allocation.index', ['hub_id' => $headOffice->id]))
            ->assertOk()
            ->assertSee('Admin Global Allocation Product');

        $this->post(route('stock-allocation.update'), [
            'hub_id' => $headOffice->id,
            'allocations' => [
                $product->id => ['online' => 2, 'wholesale' => 2, 'shopee' => 2, 'lazada' => 2, 'tiktok' => 2],
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(2, (int) $product->fresh()->stockAllocation->online);
    }

    public function test_non_head_office_hub_cannot_be_updated_in_stock_allocations(): void
    {
        $branch = StoreHub::create(['name' => 'Branch Store', 'code' => 'BR-ALLOC', 'status' => 'active', 'is_head_office' => false]);
        $product = Product::create(['store_hub_id' => $branch->id, 'item_id' => 'BR-ITEM', 'name' => 'Branch Item', 'stock' => 10, 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('stock-allocation.update'), [
                'hub_id' => $branch->id,
                'allocations' => [
                    $product->id => ['online' => 0, 'wholesale' => 0, 'shopee' => 0, 'lazada' => 0, 'tiktok' => 0],
                ],
            ])
            ->assertForbidden();
    }

    public function test_stock_allocations_export_and_import_support_review(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-XLSX', 'status' => 'active', 'is_head_office' => true]);
        $product = Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'ALLOC-001',
            'name' => 'Allocation Worksheet Item',
            'stock' => 20,
            'status' => 'active',
        ]);
        Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'ALLOC-002',
            'name' => 'Second Allocation Worksheet Item',
            'stock' => 12,
            'status' => 'active',
        ]);
        $zeroProduct = Product::create([
            'store_hub_id' => $headOffice->id,
            'item_id' => 'ALLOC-ZERO',
            'name' => 'Zero Stock Worksheet Item',
            'stock' => 0,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $index = $this->actingAs($admin)->get(route('stock-allocation.index', ['hub_id' => $headOffice->id]));
        $index->assertOk()
            ->assertSee('allocation-select-all', false)
            ->assertSee('Import Excel')
            ->assertSee('Export All')
            ->assertSee('Export Selected');

        $export = $this->actingAs($admin)->post(route('stock-allocation.export'), [
            'hub_id' => $headOffice->id,
            'selected_ids' => [$product->id],
        ]);
        $export->assertOk();
        $exportPath = tempnam(sys_get_temp_dir(), 'allocation-export') ?: '/tmp/allocation-export.xlsx';
        file_put_contents($exportPath, $export->getContent());
        $exportRows = XlsxTable::read($exportPath);
        $this->assertSame('ITEM ID', $exportRows[0][0]);
        $worksheetZip = new \ZipArchive;
        $this->assertTrue($worksheetZip->open($exportPath) === true);
        $sheetXml = $worksheetZip->getFromName('xl/worksheets/sheet1.xml');
        $worksheetZip->close();
        $this->assertStringContainsString('<sheetProtection', $sheetXml);
        $this->assertStringContainsString('<col min="1" max="1" width="18" customWidth="1"/>', $sheetXml);
        $this->assertStringContainsString('<col min="2" max="2" width="48" customWidth="1"/>', $sheetXml);
        $this->assertStringContainsString('<col min="3" max="3" width="22" customWidth="1"/>', $sheetXml);
        $this->assertStringContainsString('<col min="9" max="9" width="16" customWidth="1"/>', $sheetXml);
        @unlink($exportPath);

        $exportAll = $this->actingAs($admin)->post(route('stock-allocation.export'), [
            'hub_id' => $headOffice->id,
            'export_scope' => 'all',
            'selected_ids' => [$product->id],
        ]);
        $exportAll->assertOk();
        $exportAllPath = tempnam(sys_get_temp_dir(), 'allocation-export-all') ?: '/tmp/allocation-export-all.xlsx';
        file_put_contents($exportAllPath, $exportAll->getContent());
        $allRows = XlsxTable::read($exportAllPath);
        $this->assertGreaterThanOrEqual(3, count($allRows));
        @unlink($exportAllPath);

        $workbook = ProductExportWorkbook::fromRows([
            ['ITEM ID', 'Product Name', 'Total Physical Stocks', 'Online', 'Wholesale', 'Shopee', 'Lazada', 'Tiktok', 'Online Store'],
            [CsvIdentifier::write($product->item_id, 'Item ID'), 'Allocation Worksheet Item', 19, 5, 3, 2, 2, 2, 3],
            [CsvIdentifier::write($zeroProduct->item_id, 'Item ID'), 'Zero Stock Worksheet Item', 0, 9, 9, 9, 9, 9, 9],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'allocation') ?: '/tmp/allocation.xlsx';
        file_put_contents($path, $workbook);
        $file = new UploadedFile($path, 'allocations.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $import = $this->actingAs($admin)
            ->post(route('stock-allocation.import'), [
                'hub_id' => $headOffice->id,
                'file' => $file,
            ]);
        $import->assertSessionHasNoErrors();
        $import->assertRedirect(route('stock-allocation.index', ['hub_id' => $headOffice->id]));

        $review = session('allocation_import_review');
        $this->assertIsArray($review);
        $this->assertFalse($review['has_errors']);
        $this->assertTrue(collect($review['rows'])->contains(fn ($row) => ($row['skipped'] ?? false) && $row['item_id'] === 'ALLOC-ZERO'));
        $reviewPage = $this->actingAs($admin)
            ->get(route('stock-allocation.index', ['hub_id' => $headOffice->id]));
        $reviewPage->assertOk()
            ->assertSee('allocationReviewModal', false)
            ->assertSee('Review Imported Allocations');

        $this->actingAs($admin)
            ->post(route('stock-allocation.import.confirm'), ['hub_id' => $headOffice->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $allocation = ProductStockAllocation::where('product_id', $product->id)->firstOrFail();
        $this->assertSame(5, (int) $allocation->online);
        $this->assertSame(3, (int) $allocation->online_store);
        $this->assertDatabaseMissing('product_stock_allocations', [
            'product_id' => $zeroProduct->id,
        ]);

        @unlink($path);
    }

    public function test_head_office_can_filter_stock_allocations_to_items_sold_in_a_date_range(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-DATES', 'status' => 'active', 'is_head_office' => true]);
        $soldProduct = Product::create(['store_hub_id' => $headOffice->id, 'item_id' => 'SOLD-ITEM', 'name' => 'Sold During Range', 'stock' => 10, 'status' => 'active']);
        $outsideRangeProduct = Product::create(['store_hub_id' => $headOffice->id, 'item_id' => 'OLD-ITEM', 'name' => 'Sold Outside Range', 'stock' => 10, 'status' => 'active']);
        $eventOnlyProduct = Product::create(['store_hub_id' => $headOffice->id, 'item_id' => 'EVENT-ITEM', 'name' => 'Event Sold During Range', 'stock' => 10, 'status' => 'active']);
        Product::create(['store_hub_id' => $headOffice->id, 'item_id' => 'NONE-ITEM', 'name' => 'Never Sold', 'stock' => 10, 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);

        $inRangeSale = SalesTransaction::create([
            'user_id' => $admin->id, 'store_hub_id' => $headOffice->id, 'channel_type' => 'shopee',
            'customer_name' => 'Range Customer', 'order_number' => 'RANGE-001', 'order_date' => '2026-10-02',
            'grand_total' => 300, 'status' => 'completed',
        ]);
        $inRangeSale->items()->create(['product_id' => $soldProduct->id, 'quantity' => 3, 'unit_price' => 100, 'line_total' => 300]);

        $outsideRangeSale = SalesTransaction::create([
            'user_id' => $admin->id, 'store_hub_id' => $headOffice->id, 'channel_type' => 'shopee',
            'customer_name' => 'Older Customer', 'order_number' => 'OLD-001', 'order_date' => '2026-09-30',
            'grand_total' => 100, 'status' => 'completed',
        ]);
        $outsideRangeSale->items()->create(['product_id' => $outsideRangeProduct->id, 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]);

        $eventSale = SalesTransaction::create([
            'user_id' => $admin->id, 'store_hub_id' => $headOffice->id, 'channel_type' => 'event',
            'customer_name' => 'Event Customer', 'order_number' => 'EVENT-RANGE-001', 'order_date' => '2026-10-02',
            'grand_total' => 200, 'status' => 'completed',
        ]);
        $eventSale->items()->create(['product_id' => $eventOnlyProduct->id, 'quantity' => 2, 'unit_price' => 100, 'line_total' => 200]);

        $response = $this->actingAs($admin)->get(route('stock-allocation.index', [
            'hub_id' => $headOffice->id,
            'sold_from' => '2026-10-02',
            'sold_to' => '2026-10-02',
        ]));

        $response->assertOk()
            ->assertSee('Sold During Range')
            ->assertDontSee('Sold Outside Range')
            ->assertDontSee('Event Sold During Range')
            ->assertDontSee('Never Sold')
            ->assertSee('2026-10-02 to 2026-10-02');
        $this->assertSame([$soldProduct->id], $response->viewData('products')->getCollection()->pluck('id')->all());
    }
}
