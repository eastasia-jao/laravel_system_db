<?php

namespace Tests\Feature;

use App\Models\DocumentationBranch;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class BranchTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_to_branch_transfer_submission_routes_are_removed(): void
    {
        $source = StoreHub::create(['name' => 'Branch A', 'code' => 'BR-A', 'status' => 'active']);
        $target = StoreHub::create(['name' => 'Branch B', 'code' => 'BR-B', 'status' => 'active']);
        $product = Product::create([
            'store_hub_id' => $source->id,
            'item_id' => 'B2B-REMOVED',
            'name' => 'Removed Transfer Product',
            'stock' => 10,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->assertFalse(Route::has('inventory-transactions.branch-transfer.create'));
        $this->assertFalse(Route::has('inventory-transactions.branch-transfer.store'));

        $this->actingAs($admin)
            ->get('/inventory-transactions/branch-transfer/create')
            ->assertNotFound();
        $this->post('/inventory-transactions/branch-transfer', [
            'type' => 'branch_transfer',
            'store_hub_id' => $source->id,
            'target_hub_id' => $target->id,
            'occurred_on' => '2026-12-18',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertNotFound();
        $this->post(route('inventory-transactions.store'), [
            'type' => 'branch_transfer',
            'store_hub_id' => $source->id,
            'target_hub_id' => $target->id,
            'occurred_on' => '2026-12-18',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertNotFound();

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_branch_transfer_actions_and_workbooks_are_removed_while_history_remains_visible(): void
    {
        $source = StoreHub::create(['name' => 'Historical Branch A', 'code' => 'HIST-A', 'status' => 'active']);
        $target = StoreHub::create(['name' => 'Historical Branch B', 'code' => 'HIST-B', 'status' => 'active']);
        $product = Product::create([
            'store_hub_id' => $source->id,
            'item_id' => 'B2B-HISTORY',
            'name' => 'Historical Transfer Product',
            'stock' => 8,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        InventoryTransaction::create([
            'type' => 'branch_transfer',
            'reference' => 'B2B-HISTORICAL-001',
            'transfer_batch_id' => 'B2B-HISTORICAL-BATCH',
            'store_hub_id' => $source->id,
            'source_hub_id' => $source->id,
            'target_hub_id' => $target->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'occurred_on' => '2026-10-15',
            'status' => 'approved',
            'created_by' => $admin->id,
        ]);

        $productsPage = $this->actingAs($admin)
            ->get(route('products.index', ['hub_id' => $source->id]))
            ->assertOk()
            ->assertDontSee('Review Stock Transfer Requests')
            ->assertDontSee('/inventory-transactions/branch-transfer/create', false);

        $this->assertStringNotContainsString('Stock Transfer (Branch to Branch)', $productsPage->getContent());

        $this->get(route('inventory-transactions.index', ['type' => 'branch_transfer']))
            ->assertOk()
            ->assertSee('B2B-HISTORICAL-001')
            ->assertSee('<option value="branch_transfer" selected>', false)
            ->assertDontSee('/inventory-transactions/branch-transfer/create', false);

        $this->get(route('inventory-transactions.product-worksheet', [
            'hub_id' => $source->id,
            'type' => 'branch_transfer',
        ]))->assertSessionHasErrors('type');
        $this->get(route('inventory-transactions.items-workbook', [
            'hub_id' => $source->id,
            'type' => 'branch_transfer',
        ]))->assertSessionHasErrors('type');
    }

    public function test_head_office_to_branch_and_branch_to_head_office_routes_remain_available(): void
    {
        $headOffice = StoreHub::create(['name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true]);
        $branch = StoreHub::create(['name' => 'Branch', 'code' => 'BR', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('inventory-transactions.transfer.ho-to-branch.create', ['hub_id' => $headOffice->id]))
            ->assertOk()
            ->assertSee('HO to BRANCH');
        $this->get(route('inventory-transactions.transfer.branch-to-ho.create', ['hub_id' => $branch->id]))
            ->assertOk()
            ->assertSee('BRANCH to HO');
    }

    public function test_ho_to_branch_transfer_deducts_only_head_office_stock_and_records_a_documentation_branch(): void
    {
        [, , , $legacyTargetProduct, $headOffice] = $this->fixtures();
        $documentationBranch = DocumentationBranch::create([
            'name' => 'Documentation Branch',
            'code' => 'DOC-BR',
            'status' => 'active',
        ]);
        $headOfficeProduct = Product::create([
            'name' => 'Transfer Test Product',
            'item_id' => 'TRANSFER-1',
            'store_hub_id' => $headOffice->id,
            'stock' => 50,
            'damaged_stock' => 4,
            'status' => 'active',
        ]);
        ProductStockAllocation::create([
            'product_id' => $headOfficeProduct->id,
            'online' => 15,
            'wholesale' => 5,
        ]);

        $form = $this->get(route('inventory-transactions.transfer.ho-to-branch.create', [
            'hub_id' => $headOffice->id,
        ]))->assertOk()
            ->assertSee('Target Documentation Branch')
            ->assertSee($documentationBranch->name)
            ->assertSee('(available physical stock: 30)')
            ->assertViewHas('allHubs', fn ($hubs) => $hubs->modelKeys() === [$headOffice->id]);

        $payload = [
            'type' => 'stock_transfer',
            'transfer_direction' => 'ho_to_branch',
            'store_hub_id' => $headOffice->id,
            'target_documentation_branch_id' => $documentationBranch->id,
            'occurred_on' => '2026-10-27',
            'reference' => $form->viewData('transferReference'),
            'items' => [['product_id' => $headOfficeProduct->id, 'quantity' => 31]],
        ];
        $this->post(route('inventory-transactions.store'), $payload)->assertSessionHasErrors('items');
        $this->assertSame(50, $headOfficeProduct->fresh()->stock);

        $payload['items'][0]['quantity'] = 30;
        $this->post(route('inventory-transactions.store'), $payload)->assertSessionHasNoErrors();

        $transfer = InventoryTransaction::where('type', 'stock_transfer')->sole();
        $this->assertSame(20, $headOfficeProduct->fresh()->stock);
        $this->assertSame(4, $headOfficeProduct->fresh()->damaged_stock);
        $this->assertSame(2, $legacyTargetProduct->fresh()->stock);
        $this->assertSame($headOffice->id, $transfer->source_hub_id);
        $this->assertNull($transfer->target_hub_id);
        $this->assertSame($documentationBranch->id, $transfer->target_documentation_branch_id);
    }

    public function test_branch_to_ho_document_records_good_and_damaged_receipts_in_head_office_only(): void
    {
        [, , , , $headOffice] = $this->fixtures();
        $documentationBranch = DocumentationBranch::create([
            'name' => 'Receiving Documentation Branch',
            'code' => 'RECV-BR',
            'status' => 'active',
        ]);
        $headOfficeProduct = Product::create([
            'name' => 'Received Product',
            'item_id' => 'RECEIVE-1',
            'store_hub_id' => $headOffice->id,
            'stock' => 4,
            'damaged_stock' => 1,
            'status' => 'active',
        ]);

        $form = $this->get(route('inventory-transactions.transfer.branch-to-ho.create', [
            'hub_id' => $headOffice->id,
        ]))->assertOk()
            ->assertSee('Source Documentation Branch')
            ->assertSee('Target Head Office')
            ->assertSee('name="items[0][stock_condition]"', false)
            ->assertViewHas('hubId', $headOffice->id)
            ->assertViewHas('products', fn ($products) => $products->contains('id', $headOfficeProduct->id));

        $response = $this->post(route('inventory-transactions.store'), [
            'type' => 'stock_transfer',
            'transfer_direction' => 'branch_to_ho',
            'store_hub_id' => $headOffice->id,
            'source_documentation_branch_id' => $documentationBranch->id,
            'occurred_on' => '2026-09-30',
            'reference' => $form->viewData('transferReference'),
            'items' => [
                ['product_id' => $headOfficeProduct->id, 'quantity' => 3, 'stock_condition' => 'good'],
                ['product_id' => $headOfficeProduct->id, 'quantity' => 2, 'stock_condition' => 'damaged'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(7, $headOfficeProduct->fresh()->stock);
        $this->assertSame(3, $headOfficeProduct->fresh()->damaged_stock);
        $this->assertDatabaseCount('inventory_transactions', 2);
        $this->assertDatabaseHas('inventory_transactions', [
            'source_documentation_branch_id' => $documentationBranch->id,
            'target_hub_id' => $headOffice->id,
            'condition' => 'good',
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'source_documentation_branch_id' => $documentationBranch->id,
            'condition' => 'damaged',
            'quantity' => 2,
        ]);
        $response->assertRedirect(route('inventory-transactions.index', [
            'hub_id' => $headOffice->id,
            'stock_transfer_saved' => 1,
            'reference' => InventoryTransaction::firstOrFail()->reference,
        ]));
    }

    public function test_stock_transfer_logs_keep_same_reference_routes_separate(): void
    {
        [$branchA, , $branchProduct, , $headOffice] = $this->fixtures();
        $headOfficeProduct = Product::create([
            'name' => $branchProduct->name,
            'item_id' => $branchProduct->item_id,
            'store_hub_id' => $headOffice->id,
            'stock' => 5,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $reference = 'TRF-SHARED-REFERENCE';

        foreach ([
            [$branchA, $headOffice, $branchProduct],
            [$headOffice, $branchA, $headOfficeProduct],
        ] as [$source, $target, $product]) {
            InventoryTransaction::create([
                'type' => 'stock_transfer',
                'reference' => $reference,
                'store_hub_id' => $source->id,
                'product_id' => $product->id,
                'source_hub_id' => $source->id,
                'target_hub_id' => $target->id,
                'quantity' => 5,
                'occurred_on' => '2026-10-15',
                'created_by' => $admin->id,
            ]);
        }

        $response = $this->actingAs($admin)
            ->get(route('inventory-transactions.index', ['type' => 'stock_transfer']))
            ->assertOk()
            ->assertSee('<strong>'.$reference.'</strong>', false);
        $groups = $response->viewData('transactions')->getCollection();

        $this->assertCount(2, $groups);
        $this->assertEqualsCanonicalizing([5, 5], $groups->map(fn ($group) => $group->sum('quantity'))->all());
        $this->assertEqualsCanonicalizing([1, 1], $groups->map(fn ($group) => $group->count())->all());
    }

    public function test_stock_transfer_submissions_with_reused_reference_get_separate_log_groups(): void
    {
        [, , , , $headOffice] = $this->fixtures();
        $documentationBranch = DocumentationBranch::create([
            'name' => 'Repeated Reference Branch',
            'code' => 'REPEAT',
            'status' => 'active',
        ]);
        $headOfficeProduct = Product::create([
            'name' => 'Repeated Reference Product',
            'item_id' => 'REPEAT-1',
            'store_hub_id' => $headOffice->id,
            'stock' => 0,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = [
            'type' => 'stock_transfer',
            'transfer_direction' => 'branch_to_ho',
            'store_hub_id' => $headOffice->id,
            'source_documentation_branch_id' => $documentationBranch->id,
            'occurred_on' => '2026-10-15',
            'reference' => 'TRF-HO-20261015-151100-ABCDEF',
            'items' => [[
                'product_id' => $headOfficeProduct->id,
                'quantity' => 1,
                'stock_condition' => 'good',
            ]],
        ];

        $this->actingAs($admin)->post(route('inventory-transactions.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('inventory-transactions.store'), $payload)->assertSessionHasNoErrors();

        $groups = $this->get(route('inventory-transactions.index', ['type' => 'stock_transfer']))
            ->assertOk()->viewData('transactions')->getCollection();
        $batches = InventoryTransaction::where('type', 'stock_transfer')->pluck('transfer_batch_id');

        $this->assertCount(2, $groups);
        $this->assertCount(2, $batches->unique());
        $this->assertSame(2, $headOfficeProduct->fresh()->stock);
    }

    private function fixtures(): array
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $source = StoreHub::create(['name' => 'Branch A', 'code' => 'A', 'status' => 'active', 'is_head_office' => false]);
        $target = StoreHub::create(['name' => 'Branch B', 'code' => 'B', 'status' => 'active', 'is_head_office' => false]);
        $ho = StoreHub::create(['name' => 'Head Office', 'code' => 'HO', 'status' => 'active', 'is_head_office' => true]);
        $product = Product::create(['name' => 'Transfer Test Product', 'item_id' => 'TRANSFER-1', 'store_hub_id' => $source->id, 'stock' => 10, 'status' => 'active']);
        $receiving = Product::create(['name' => 'Transfer Test Product', 'item_id' => 'TRANSFER-1', 'store_hub_id' => $target->id, 'stock' => 2, 'status' => 'active']);

        return [$source, $target, $product, $receiving, $ho];
    }

    private function payload(StoreHub $source, StoreHub $target, Product $product): array
    {
        return [
            'type' => 'stock_transfer',
            'store_hub_id' => $source->id,
            'target_hub_id' => $target->id,
            'occurred_on' => '2026-09-08',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ];
    }
}
