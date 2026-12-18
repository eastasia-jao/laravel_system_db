<?php

namespace Tests\Feature;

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

    public function test_ho_transfer_defaults_follow_head_office_mode(): void
    {
        [$source, $target, $product, $receiving, $ho] = $this->fixtures();
        $url = route('inventory-transactions.transfer.ho-to-branch.create', ['hub_id' => $source->id]);
        $form = $this->get($url)->assertOk()
            ->assertSee('class="page-hero mb-3"', false)
            ->assertDontSee('Transfer Type')
            ->assertSee('name="transfer_direction" value="ho_to_branch"', false)
            ->assertViewHas('hubId', $ho->id)
            ->assertViewHas('transferSourceHubs', fn ($hubs) => $hubs->modelKeys() === [$ho->id])
            ->assertViewHas('allHubs', fn ($hubs) => ! $hubs->contains('id', $ho->id))
            ->assertViewHas('transferReference', fn ($reference) => preg_match('/^TRF-HO-\d{8}-\d{6}-[A-F0-9]{6}$/', $reference) === 1)
            ->assertSee('name="reference"', false)
            ->assertSee('readonly', false);
        $transferReference = $form->viewData('transferReference');

        $ho->update(['is_head_office' => false]);
        $source->update(['is_head_office' => true]);
        $this->get($url)->assertOk()
            ->assertViewHas('hubId', $source->id)
            ->assertViewHas('transferSourceHubs', fn ($hubs) => $hubs->modelKeys() === [$source->id])
            ->assertViewHas('products', fn ($products) => $products->contains('id', $product->id));

        $payload = array_replace($this->payload($source, $target, $product), ['type' => 'stock_transfer']);
        $payload['reference'] = $transferReference;
        $response = $this->post(route('inventory-transactions.store'), $payload)
            ->assertSessionHasNoErrors();
        $savedTransfer = InventoryTransaction::where('type', 'stock_transfer')->firstOrFail();
        $this->assertMatchesRegularExpression('/^TRF-A-\d{8}-\d{6}-[A-F0-9]{6}$/', $savedTransfer->reference);
        $popupUrl = route('inventory-transactions.index', [
            'hub_id' => $source->id,
            'stock_transfer_saved' => 1,
            'reference' => $savedTransfer->reference,
        ]);
        $response->assertRedirect($popupUrl);
        $this->get($popupUrl)
            ->assertOk()
            ->assertSee('id="stock-transfer-success-popup"', false)
            ->assertSee($savedTransfer->reference)
            ->assertSee('.branch-transfer-success-popup', false)
            ->assertSee('Source Hub')
            ->assertSee('Destination Hub')
            ->assertDontSee('<strong>Transfer</strong>', false);
        $this->assertEquals(7, $product->fresh()->stock);
        $this->assertEquals(5, $receiving->fresh()->stock);

        $source->update(['is_head_office' => false]);
        $this->get($url)->assertOk()->assertViewHas('hubId', null)
            ->assertSee('Enable Head Office Mode for an active store first');
        $this->post(route('inventory-transactions.store'), $payload)->assertSessionHasErrors('store_hub_id');
        $this->assertEquals(7, $product->fresh()->stock);
    }

    public function test_stock_transfer_can_move_stock_from_branch_to_head_office(): void
    {
        [$source, , $product, , $ho] = $this->fixtures();
        $headOfficeProduct = Product::create([
            'name' => 'Transfer Test Product',
            'item_id' => 'TRANSFER-1',
            'store_hub_id' => $ho->id,
            'stock' => 4,
            'status' => 'active',
        ]);

        $form = $this->get(route('inventory-transactions.transfer.branch-to-ho.create', [
            'hub_id' => $source->id,
        ]))->assertOk()
            ->assertSee('class="page-hero mb-3"', false)
            ->assertDontSee('Transfer Type')
            ->assertSee('name="transfer_direction" value="branch_to_ho"', false)
            ->assertSee('Source Branch')
            ->assertSee('Target Head Office')
            ->assertViewHas('hubId', $source->id)
            ->assertViewHas('transferDirection', 'branch_to_ho')
            ->assertViewHas('transferSourceHubs', fn ($hubs) => $hubs->count() === 2 && $hubs->contains('id', $source->id))
            ->assertViewHas('allHubs', fn ($hubs) => $hubs->modelKeys() === [$ho->id])
            ->assertViewHas('products', fn ($products) => $products->contains('id', $product->id));

        $response = $this->post(route('inventory-transactions.store'), [
            'type' => 'stock_transfer',
            'transfer_direction' => 'branch_to_ho',
            'store_hub_id' => $source->id,
            'target_hub_id' => $ho->id,
            'occurred_on' => '2026-09-30',
            'reference' => $form->viewData('transferReference'),
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertSessionHasNoErrors();

        $transfer = InventoryTransaction::where('type', 'stock_transfer')->firstOrFail();
        $this->assertSame($source->id, $transfer->source_hub_id);
        $this->assertSame($ho->id, $transfer->target_hub_id);
        $this->assertNotNull($transfer->transfer_batch_id);
        $this->assertSame(7, $product->fresh()->stock);
        $this->assertSame(7, $headOfficeProduct->fresh()->stock);
        $this->get(route('inventory-transactions.product-worksheet', [
            'hub_id' => $source->id,
            'type' => 'stock_transfer',
        ]))->assertOk()
            ->assertHeader(
                'Content-Disposition',
                'attachment; filename="A_Download_StockTrf_B2HO_'.now()->format('Ymd_His').'.xlsx"'
            );

        $logsUrl = route('inventory-transactions.index', [
            'hub_id' => $source->id,
            'stock_transfer_saved' => 1,
            'reference' => $transfer->reference,
        ]);
        $response->assertRedirect($logsUrl);
        $this->get(route('inventory-transactions.index', ['hub_id' => $source->id, 'type' => 'stock_transfer']))
            ->assertOk()
            ->assertSee('Stock Transfer (BRANCH to HO)');
    }

    public function test_ho_transfer_shows_and_enforces_only_unallocated_physical_stock(): void
    {
        [, $target, , $targetProduct, $headOffice] = $this->fixtures();
        $headOfficeProduct = Product::create([
            'name' => 'Transfer Test Product',
            'item_id' => 'TRANSFER-1',
            'store_hub_id' => $headOffice->id,
            'stock' => 50,
            'status' => 'active',
        ]);
        ProductStockAllocation::create([
            'product_id' => $headOfficeProduct->id,
            'online' => 15,
            'wholesale' => 5,
            'shopee' => 0,
            'lazada' => 0,
            'tiktok' => 0,
        ]);

        $form = $this->get(route('inventory-transactions.transfer.ho-to-branch.create', [
            'hub_id' => $headOffice->id,
        ]))->assertOk()
            ->assertSee('(available physical stock: 30)')
            ->assertDontSee('(stock: 50)');
        $this->getJson(route('hub.products.search.ajax', [
            'hubId' => $headOffice->id,
            'q' => 'TRANSFER-1',
            'active_only' => 1,
            'stock_channel' => 'walk_in',
        ]))->assertOk()
            ->assertJsonPath('0.channel_available_stock', 30);

        $payload = [
            'type' => 'stock_transfer',
            'transfer_direction' => 'ho_to_branch',
            'store_hub_id' => $headOffice->id,
            'target_hub_id' => $target->id,
            'occurred_on' => '2026-10-27',
            'reference' => $form->viewData('transferReference'),
            'items' => [['product_id' => $headOfficeProduct->id, 'quantity' => 31]],
        ];
        $this->post(route('inventory-transactions.store'), $payload)
            ->assertSessionHasErrors('items');
        $this->assertSame(50, $headOfficeProduct->fresh()->stock);
        $this->assertSame(2, $targetProduct->fresh()->stock);

        $payload['items'][0]['quantity'] = 30;
        $this->post(route('inventory-transactions.store'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(20, $headOfficeProduct->fresh()->stock);
        $this->assertSame(32, $targetProduct->fresh()->stock);
        $this->assertSame(20, $headOfficeProduct->fresh()->stockAllocation->online + $headOfficeProduct->fresh()->stockAllocation->wholesale);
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
        [$branch, , $branchProduct, , $headOffice] = $this->fixtures();
        Product::create([
            'name' => $branchProduct->name,
            'item_id' => $branchProduct->item_id,
            'store_hub_id' => $headOffice->id,
            'stock' => 0,
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = [
            'type' => 'stock_transfer',
            'transfer_direction' => 'branch_to_ho',
            'store_hub_id' => $branch->id,
            'target_hub_id' => $headOffice->id,
            'occurred_on' => '2026-10-15',
            'reference' => 'TRF-A-20261015-151100-ABCDEF',
            'items' => [['product_id' => $branchProduct->id, 'quantity' => 1]],
        ];

        $this->actingAs($admin)
            ->post(route('inventory-transactions.store'), $payload)
            ->assertSessionHasNoErrors();
        $this->post(route('inventory-transactions.store'), $payload)
            ->assertSessionHasNoErrors();

        $groups = $this->get(route('inventory-transactions.index', ['type' => 'stock_transfer']))
            ->assertOk()
            ->viewData('transactions')
            ->getCollection();
        $batches = InventoryTransaction::where('type', 'stock_transfer')->pluck('transfer_batch_id');

        $this->assertCount(2, $groups);
        $this->assertCount(2, $batches->unique());
        $this->assertEqualsCanonicalizing([1, 1], $groups->map(fn ($group) => $group->sum('quantity'))->all());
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
