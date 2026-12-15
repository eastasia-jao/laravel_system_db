<?php

namespace Tests\Feature;

use App\Models\CatalogProduct;
use App\Models\NationalProduct;
use App\Models\StaffActivityLog;
use App\Models\StoreHub;
use App\Models\User;
use App\Support\ProductExportWorkbook;
use App\Support\XlsxTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NationalInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_national_inventory_is_visible_only_for_head_office_admin_and_inventory_staff(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $branch = StoreHub::create(['name' => 'Branch', 'code' => 'BR-NATIONAL', 'status' => 'active', 'is_head_office' => false]);

        foreach (['admin', 'inventory_staff'] as $role) {
            $user = User::factory()->create(['role' => $role, 'hub_id' => $headOffice->id]);
            $this->actingAs($user)
                ->get(route('products.index', ['hub_id' => $headOffice->id]))
                ->assertOk()
                ->assertSee('National Inventory');
            $this->actingAs($user)
                ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
                ->assertOk()
                ->assertSee('Separate inventory:')
                ->assertSee('Good Items')
                ->assertSee('Damaged Items')
                ->assertSee('Total Physical Stock');
            $this->actingAs($user)
                ->get(route('products.index', ['hub_id' => $branch->id]))
                ->assertOk()
                ->assertDontSee('National Inventory');
            $this->actingAs($user)
                ->get(route('national-inventory.index', ['hub_id' => $branch->id]))
                ->assertForbidden();
        }

        $salesAssociate = User::factory()->create(['role' => 'sales_associate', 'hub_id' => $headOffice->id]);
        $this->actingAs($salesAssociate)
            ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
            ->assertForbidden();

        $branchInventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $branch->id]);
        $this->actingAs($branchInventoryStaff)
            ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
            ->assertForbidden();
    }

    public function test_national_excel_import_and_export_are_separate_from_store_products(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $headOffice->id]);
        $csv = implode("\n", [
            'ID,Item ID,Name,Description,Barcode,Brand,Good Items,Damaged Items,Unit Type',
            '1,="00001",National Brush,National-only brush,="007661234567891234567890",ArtCo,15,2,PCS',
            '2,NAT-2,National Paint,National-only paint,90002,ColorCo,9,0,CAN',
        ])."\n";

        $this->actingAs($admin)
            ->post(route('national-inventory.import'), [
                'hub_id' => $headOffice->id,
                'file' => UploadedFile::fake()->createWithContent('national.xlsx', ProductExportWorkbook::fromCsv($csv)),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'National inventory staged. Review the changes before applying.')
            ->assertRedirect(route('national-inventory.index', ['hub_id' => $headOffice->id]));

        $this->assertDatabaseCount('national_products', 0);
        $this->actingAs($admin)
            ->post(route('national-inventory.import.confirm'), ['hub_id' => $headOffice->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('national_products', 2);
        $this->assertDatabaseCount('products', 0);
        $this->assertSame('007661234567891234567890', NationalProduct::where('item_id', '00001')->value('barcode'));
        $this->assertSame(2, NationalProduct::where('item_id', '00001')->value('damaged_stock'));
        $this->actingAs($admin)
            ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
            ->assertOk()
            ->assertSee('nationalImportSuccessModal')
            ->assertSee('Import complete')
            ->assertSee('2 new and 0 updated item(s).');
        $importLog = StaffActivityLog::where('action_type', 'product_import')->sole();
        $this->assertSame('national', $importLog->details['inventory_scope']);
        $this->assertSame(2, $importLog->items()->count());

        $response = $this->actingAs($admin)->get(route('national-inventory.export', [
            'hub_id' => $headOffice->id,
            'export_all' => 1,
        ]))->assertOk();
        $this->assertStringContainsString('national_inventory_', $response->headers->get('Content-Disposition'));
        $exportFile = UploadedFile::fake()->createWithContent('national-export.xlsx', $response->getContent());
        $exportRows = XlsxTable::read($exportFile->getRealPath());
        $this->assertSame(['ID', 'Item ID', 'Name', 'Description', 'Barcode', 'Brand', 'Good Items', 'Damaged Items', 'Unit Type'], $exportRows[0]);
        $this->assertSame('00001', $exportRows[1][1]);
        $this->assertSame('007661234567891234567890', $exportRows[1][4]);
        $this->assertFalse(Schema::hasColumn('national_products', 'retail_department'));
        $exportLog = StaffActivityLog::where('action_type', 'product_export')->sole();
        $this->assertSame(2, $exportLog->items()->count());

        $this->actingAs($admin)
            ->get(route('staff-logs.index'))
            ->assertOk()
            ->assertSee('National Product Import')
            ->assertSee('National Product Export')
            ->assertSee('log-activity-badge text-nowrap', false);
        $this->actingAs($admin)
            ->get(route('staff-logs.show', $importLog))
            ->assertOk()
            ->assertSee('National Product Import Item List')
            ->assertSee('National Brush');
    }

    public function test_invalid_national_excel_is_rejected_before_any_writes(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $headOffice->id]);
        $csv = "Item ID,Name,Stock\nNAT-1,Valid Item,5\nNAT-2,Bad Item,-3\n";

        $this->actingAs($inventoryStaff)
            ->post(route('national-inventory.import'), [
                'hub_id' => $headOffice->id,
                'file' => UploadedFile::fake()->createWithContent('national.xlsx', ProductExportWorkbook::fromCsv($csv)),
            ])
            ->assertSessionHasErrors('file');

        $this->assertDatabaseCount('national_products', 0);
    }

    public function test_national_import_requires_only_item_id_and_fills_blank_details_from_shared_catalog(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $headOffice->id]);
        CatalogProduct::create([
            'item_id' => '1',
            'name' => 'Fredrix Stretched Canvas Roll Label 12x12',
            'description' => 'Shared catalog description',
            'barcode' => '81702050548',
            'brand' => 'Fredrix',
            'unit_type' => 'PCS',
        ]);
        $rows = [
            ['ID', 'Item ID', 'Name', 'Description', 'Barcode', 'Brand', 'Stock', 'Unit Type'],
            ['', '1', '', '', '', '', '50', ''],
            ['', 'NATIONAL-ONLY', '', '', '', '', '', ''],
        ];

        $this->actingAs($inventoryStaff)
            ->post(route('national-inventory.import'), [
                'hub_id' => $headOffice->id,
                'file' => UploadedFile::fake()->createWithContent('national.xlsx', ProductExportWorkbook::fromRows($rows)),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'National inventory staged. Review the changes before applying.');

        $this->assertDatabaseCount('national_products', 0);
        $this->actingAs($inventoryStaff)
            ->post(route('national-inventory.import.confirm'), ['hub_id' => $headOffice->id])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('national_products', [
            'item_id' => '1',
            'name' => 'Fredrix Stretched Canvas Roll Label 12x12',
            'description' => 'Shared catalog description',
            'barcode' => '81702050548',
            'brand' => 'Fredrix',
            'unit_type' => 'PCS',
            'stock' => 50,
        ]);
        $this->assertDatabaseHas('national_products', [
            'item_id' => 'NATIONAL-ONLY',
            'name' => 'NATIONAL-ONLY',
            'stock' => 0,
        ]);
    }

    public function test_national_import_without_name_column_preserves_existing_details_and_stock_when_stock_is_absent(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $headOffice->id]);
        NationalProduct::create([
            'item_id' => 'NAT-1',
            'name' => 'Existing National Item',
            'description' => 'Existing description',
            'stock' => 8,
            'status' => 'active',
        ]);

        $this->actingAs($inventoryStaff)
            ->post(route('national-inventory.import'), [
                'hub_id' => $headOffice->id,
                'file' => UploadedFile::fake()->createWithContent('national.xlsx', ProductExportWorkbook::fromRows([
                    ['Item ID'],
                    ['NAT-1'],
                ])),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('national_products', [
            'item_id' => 'NAT-1',
            'name' => 'Existing National Item',
            'description' => 'Existing description',
            'stock' => 8,
        ]);
    }

    public function test_export_all_downloads_a_header_only_excel_file_when_national_inventory_is_empty(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $headOffice->id]);

        $response = $this->actingAs($admin)->get(route('national-inventory.export', [
            'hub_id' => $headOffice->id,
            'export_all' => 1,
        ]))->assertOk();

        $this->assertStringContainsString('national_inventory_', $response->headers->get('Content-Disposition'));
        $exportFile = UploadedFile::fake()->createWithContent('national-empty.xlsx', $response->getContent());
        $rows = XlsxTable::read($exportFile->getRealPath());
        $this->assertCount(1, $rows);
        $this->assertSame(['ID', 'Item ID', 'Name', 'Description', 'Barcode', 'Brand', 'Good Items', 'Damaged Items', 'Unit Type'], $rows[0]);

        $exportLog = StaffActivityLog::where('action_type', 'product_export')->sole();
        $this->assertSame(0, $exportLog->details['item_count']);
        $this->assertSame(0, $exportLog->items()->count());

        $this->actingAs($admin)
            ->get(route('national-inventory.export', ['hub_id' => $headOffice->id, 'export_all' => 0]))
            ->assertSessionHasErrors('product_ids');
    }

    public function test_head_office_staff_can_edit_and_toggle_while_only_admin_can_delete_without_mutation_logs(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $branch = StoreHub::create(['name' => 'Branch', 'code' => 'BR-NATIONAL', 'status' => 'active', 'is_head_office' => false]);
        $inventoryStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $headOffice->id]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $headOffice->id]);
        $branchStaff = User::factory()->create(['role' => 'inventory_staff', 'hub_id' => $branch->id]);
        $product = NationalProduct::create([
            'item_id' => '00001',
            'name' => 'National Brush',
            'description' => 'Original description',
            'barcode' => '001234567890',
            'brand' => 'ArtCo',
            'stock' => 5,
            'unit_type' => 'PCS',
            'status' => 'active',
        ]);

        $this->actingAs($inventoryStaff)
            ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
            ->assertOk()
            ->assertSee('Edit National product')
            ->assertSee('Deactivate National product')
            ->assertDontSee('Delete National product');

        $this->actingAs($inventoryStaff)
            ->put(route('national-inventory.update', $product), [
                'hub_id' => $headOffice->id,
                'item_id' => '00001',
                'name' => 'Updated National Brush',
                'description' => 'Updated description',
                'barcode' => '001234567890',
                'brand' => 'Updated ArtCo',
                'stock' => 12,
                'unit_type' => 'BOX',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('national-inventory.index', ['hub_id' => $headOffice->id]));
        $this->assertDatabaseHas('national_products', ['id' => $product->id, 'name' => 'Updated National Brush', 'stock' => 12, 'unit_type' => 'BOX']);

        $this->actingAs($inventoryStaff)
            ->patch(route('national-inventory.toggle', $product), ['hub_id' => $headOffice->id])
            ->assertSessionMissing('success')
            ->assertRedirect(route('national-inventory.index', ['hub_id' => $headOffice->id]));
        $this->assertSame('inactive', $product->fresh()->status);

        $this->actingAs($branchStaff)
            ->delete(route('national-inventory.destroy', $product), ['hub_id' => $headOffice->id])
            ->assertForbidden();
        $this->assertDatabaseHas('national_products', ['id' => $product->id]);

        $this->actingAs($inventoryStaff)
            ->delete(route('national-inventory.destroy', $product), ['hub_id' => $headOffice->id])
            ->assertForbidden();
        $this->assertDatabaseHas('national_products', ['id' => $product->id]);

        foreach (['product_update', 'product_status_change', 'product_delete'] as $actionType) {
            $this->assertDatabaseMissing('staff_activity_logs', ['action_type' => $actionType]);
        }

        $legacyMutationLog = StaffActivityLog::create([
            'user_id' => $inventoryStaff->id,
            'store_hub_id' => $headOffice->id,
            'action_type' => 'product_update',
            'description' => 'Legacy National product update that should stay hidden.',
            'details' => ['inventory_scope' => 'national'],
        ]);
        $this->actingAs($inventoryStaff)
            ->get(route('staff-logs.index'))
            ->assertOk()
            ->assertDontSee('Legacy National product update that should stay hidden.')
            ->assertDontSee('National Product Update')
            ->assertDontSee('National Status Change')
            ->assertDontSee('National Product Delete');
        $this->actingAs($inventoryStaff)
            ->get(route('staff-logs.show', $legacyMutationLog))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
            ->assertOk()
            ->assertSee('Delete National product');
        $this->actingAs($admin)
            ->delete(route('national-inventory.destroy', $product), ['hub_id' => $headOffice->id])
            ->assertRedirect(route('national-inventory.index', ['hub_id' => $headOffice->id]));
        $this->assertDatabaseMissing('national_products', ['id' => $product->id]);
    }

    public function test_national_products_use_numeric_item_id_order_and_selection_mode_controls(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO-NATIONAL', 'status' => 'active', 'is_head_office' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $headOffice->id]);
        foreach (['10', '2', '1', '100', '11', '3'] as $itemId) {
            NationalProduct::create(['item_id' => $itemId, 'name' => "National Item {$itemId}", 'stock' => 0, 'status' => 'active']);
        }

        $this->actingAs($admin)
            ->get(route('national-inventory.index', ['hub_id' => $headOffice->id]))
            ->assertOk()
            ->assertViewHas('nationalProducts', fn ($products) => $products->pluck('item_id')->values()->all() === ['1', '2', '3', '10', '11', '100'])
            ->assertSee('Select Rows Mode')
            ->assertSee('Exit Selection Mode')
            ->assertSee('nationalExportSelected', false)
            ->assertSee('nationalImportProgress', false)
            ->assertDontSee('>Clear</a>', false);
    }
}
