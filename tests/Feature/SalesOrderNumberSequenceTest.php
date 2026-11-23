<?php

namespace Tests\Feature;

use App\Models\PendingSale;
use App\Models\Product;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesOrderNumberSequenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_submissions_advance_automatic_order_numbers_for_all_automatic_channels(): void
    {
        [$hub, $admin, $product] = $this->salesFixtures();
        $this->actingAs($admin);

        $channels = [
            'online' => ['ONLINE-000001', 'ONLINE-000002', 'ONLINE-000003'],
            'wholesale' => ['WHOLESALE-000001', 'WHOLESALE-000002', 'WHOLESALE-000003'],
            'walk_in' => ['WALK-IN001', 'WALK-IN002', 'WALK-IN003'],
        ];

        foreach ($channels as $channel => [$first, $second, $next]) {
            $this->getJson(route('sales.order-number-preview', ['channel' => $channel]))
                ->assertOk()
                ->assertJsonPath('order_number', $first);

            $this->post(route('sales.storeMultiChannelSale'), $this->salePayload($hub, $product, $channel, 'First'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success');
            $this->assertSame($first, PendingSale::where('customer_name', "First {$channel} Customer")->value('invoice_number'));

            $this->post(route('sales.storeMultiChannelSale'), $this->salePayload($hub, $product, $channel, 'Second'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success');
            $this->assertSame($second, PendingSale::where('customer_name', "Second {$channel} Customer")->value('invoice_number'));

            $this->getJson(route('sales.order-number-preview', ['channel' => $channel]))
                ->assertOk()
                ->assertJsonPath('order_number', $next);
        }
    }

    public function test_preview_and_submission_recover_from_a_stale_sequence_row(): void
    {
        [$hub, $admin, $product] = $this->salesFixtures();
        SalesTransaction::create([
            'user_id' => $admin->id,
            'store_hub_id' => $hub->id,
            'channel_type' => 'online',
            'order_number' => 'ONLINE-000007',
            'customer_name' => 'Existing Customer',
            'order_date' => '2026-11-22',
            'status' => 'completed',
        ]);
        DB::table('sales_order_sequences')->insert([
            'channel' => 'ONLINE',
            'next_number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson(route('sales.order-number-preview', ['channel' => 'online']))
            ->assertOk()
            ->assertJsonPath('order_number', 'ONLINE-000008');

        $this->post(route('sales.storeMultiChannelSale'), $this->salePayload($hub, $product, 'online', 'Recovered'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('ONLINE-000008', PendingSale::where('customer_name', 'Recovered online Customer')->value('invoice_number'));
        $this->assertSame(9, (int) DB::table('sales_order_sequences')->where('channel', 'ONLINE')->value('next_number'));
    }

    private function salesFixtures(): array
    {
        $hub = StoreHub::create([
            'name' => 'Sequence Head Office',
            'code' => 'SEQUENCE-HO',
            'status' => 'active',
            'is_head_office' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'hub_id' => $hub->id]);
        $product = Product::create([
            'store_hub_id' => $hub->id,
            'item_id' => 'SEQUENCE-ITEM',
            'name' => 'Sequence Product',
            'sales_price' => 100,
            'stock' => 20,
            'status' => 'active',
        ]);

        return [$hub, $admin, $product];
    }

    private function salePayload(StoreHub $hub, Product $product, string $channel, string $ordinal): array
    {
        return [
            'store_hub_id' => $hub->id,
            'channel_type' => $channel,
            'order_date' => '2026-11-23',
            'customer_name' => "{$ordinal} {$channel} Customer",
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 100,
            ]],
        ];
    }
}
