<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\SalesTransaction;
use App\Models\StoreHub;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MarketingDashboardController extends Controller
{
    private const ALLOCATION_CHANNELS = ['online', 'online_store', 'wholesale', 'shopee', 'lazada', 'tiktok'];

    public function index(Request $request)
    {
        $channels = $this->assignedChannels($request);
        $filters = $request->validate([
            'channel' => ['nullable', Rule::in($channels->all())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'out_of_stock', 'critical', 'low', 'healthy'])],
            'sort' => ['nullable', Rule::in(['name', 'sku', 'category', 'allocated_stock', 'current_stock', 'date_added'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'export' => ['nullable', Rule::in(['csv'])],
        ]);

        $channel = $filters['channel'] ?? $channels->first();
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $from = Carbon::parse($filters['from'] ?? $to->copy()->startOfMonth()->toDateString())->startOfDay();
        $hubIds = StoreHub::query()->where('status', 'active')->where('is_head_office', true)->pluck('id');
        abort_if($hubIds->isEmpty(), 422, 'No active Head Office inventory is configured.');

        $products = Product::query()
            ->with('stockAllocation')
            ->whereIn('store_hub_id', $hubIds)
            ->orderByCatalog()
            ->get()
            ->filter(fn (Product $product) => $this->isListedInChannel($product, $channel))
            ->map(fn (Product $product) => $this->productRecord($product, $channel))
            ->filter(fn (array $product) => Carbon::parse($product['date_added'])->lessThanOrEqualTo($to));

        $activeProducts = $products->where('product_status', 'active')->values();
        $health = [
            'out_of_stock' => $activeProducts->where('stock_status', 'out_of_stock')->count(),
            'critical' => $activeProducts->where('stock_status', 'critical')->count(),
            'low' => $activeProducts->where('stock_status', 'low')->count(),
            'healthy' => $activeProducts->where('stock_status', 'healthy')->count(),
        ];
        $summary = [
            'active_products' => $activeProducts->count(),
            'allocated_stock' => (int) $activeProducts->sum('allocated_stock'),
            'available_to_sell' => (int) $activeProducts->sum('current_stock'),
            'out_of_stock' => $health['out_of_stock'],
            'new_products' => $activeProducts->filter(fn (array $product) => Carbon::parse($product['date_added'])->betweenIncluded($from, $to))->count(),
        ];

        [$soldUnits, $lastSaleDates] = $this->channelSales($hubIds->all(), $channel, $from, $to, $products->pluck('id')->all());
        $topProducts = collect($soldUnits)
            ->map(function (int $quantity, int|string $productId) use ($products) {
                $product = $products->firstWhere('id', (int) $productId);
                return $product ? [...$product, 'quantity_sold' => $quantity] : null;
            })
            ->filter()->sortByDesc('quantity_sold')->take(10)->values();

        $categories = $products->pluck('category')->filter()->unique()->sort()->values();
        $categoryChart = $activeProducts->groupBy('category')->map->count()->sortDesc();
        $groupTrendByDay = $from->diffInDays($to) <= 31;
        $trend = $activeProducts->filter(fn (array $product) => Carbon::parse($product['date_added'])->betweenIncluded($from, $to))
            ->groupBy(fn (array $product) => Carbon::parse($product['date_added'])
                ->when(! $groupTrendByDay, fn (Carbon $date) => $date->startOfWeek())
                ->format('Y-m-d'))
            ->map->count()->sortKeys();

        $restockAttention = $activeProducts->whereIn('stock_status', ['out_of_stock', 'critical'])->values();
        $missingAttention = $activeProducts->filter(fn (array $product) => $product['missing_fields'] !== [])->values();
        $slowAttention = $activeProducts->filter(function (array $product) use ($lastSaleDates, $to) {
                $lastSale = $lastSaleDates->get($product['id']);
                $idleSince = Carbon::parse($lastSale ?: $product['date_added']);
                return $idleSince->diffInDays($to) >= 60;
            })->map(function (array $product) use ($lastSaleDates) {
                return [...$product, 'last_sale_on' => $lastSaleDates->get($product['id'])];
            })->values();
        $attention = [
            'restock' => ['count' => $restockAttention->count(), 'rows' => $restockAttention->take(8)],
            'missing' => ['count' => $missingAttention->count(), 'rows' => $missingAttention->take(8)],
            'slow' => ['count' => $slowAttention->count(), 'rows' => $slowAttention->take(8)],
        ];

        $filtered = $this->filterProducts($products, $filters);
        if (($filters['export'] ?? null) === 'csv') {
            return $this->exportCsv($filtered, $channel);
        }
        $sort = $filters['sort'] ?? 'name';
        $direction = $filters['direction'] ?? 'asc';
        $filtered = $direction === 'desc' ? $filtered->sortByDesc($sort) : $filtered->sortBy($sort);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $productRecords = (new LengthAwarePaginator($filtered->forPage($page, 20)->values(), $filtered->count(), 20, $page, [
            'path' => $request->url(),
        ]))->withQueryString();

        $channelMeta = $this->channelMeta($channel);
        $chartData = [
            'health' => array_values($health),
            'categories' => ['labels' => $categoryChart->keys(), 'values' => $categoryChart->values()],
            'trend' => ['labels' => $trend->keys(), 'values' => $trend->values()],
            'top' => ['labels' => $topProducts->pluck('name'), 'values' => $topProducts->pluck('quantity_sold')],
        ];

        return view('marketing.dashboard', compact(
            'channels', 'channel', 'channelMeta', 'from', 'to', 'summary', 'health', 'chartData',
            'topProducts', 'productRecords', 'categories', 'attention'
        ));
    }

    private function assignedChannels(Request $request): Collection
    {
        return collect($request->user()->sales_channels ?? [])
            ->map(fn ($channel) => $this->normalizeChannel($channel))->filter()->unique()->values();
    }

    private function normalizeChannel(?string $channel): string
    {
        $channel = strtolower(str_replace(['-', ' '], '_', trim((string) $channel)));
        return match ($channel) {
            'online_order', 'online_orders', 'online_sales' => 'online',
            'walkin' => 'walk_in',
            default => $channel,
        };
    }

    private function isListedInChannel(Product $product, string $channel): bool
    {
        return in_array($channel, self::ALLOCATION_CHANNELS, true)
            ? max(0, (int) ($product->stockAllocation?->{$channel} ?? 0)) > 0
            : true;
    }

    private function productRecord(Product $product, string $channel): array
    {
        $allocated = in_array($channel, self::ALLOCATION_CHANNELS, true)
            ? max(0, (int) ($product->stockAllocation?->{$channel} ?? 0))
            : $product->unallocatedStock();
        $current = min(max(0, (int) $product->stock), $allocated);
        $stockStatus = match (true) {
            $current === 0 => 'out_of_stock',
            $current <= 10 => 'critical',
            $current <= 30 => 'low',
            default => 'healthy',
        };
        $category = $product->retail_department ?: ($product->retail_group ?: ($product->brand ?: 'Uncategorized'));

        return [
            'id' => $product->id,
            'name' => $product->description ?: ($product->name ?: $product->item_id),
            'sku' => (string) $product->item_id,
            'category' => $category,
            'allocated_stock' => $allocated,
            'current_stock' => $current,
            'stock_status' => $stockStatus,
            'product_status' => $product->status,
            'date_added' => $product->created_at->toDateString(),
            'has_description' => trim((string) $product->description) !== '',
            'has_image' => false,
            'missing_fields' => collect([
                'image' => false,
                'description' => trim((string) $product->description) !== '',
                'category' => $category !== 'Uncategorized',
            ])->filter(fn (bool $present) => ! $present)->keys()->values()->all(),
        ];
    }

    private function channelSales(array $hubIds, string $channel, Carbon $from, Carbon $to, array $productIds): array
    {
        $sales = SalesTransaction::query()->with('items.inventoryReturns')
            ->whereIn('store_hub_id', $hubIds)
            ->whereIn('status', ['completed', 'confirmed'])
            ->whereIn(
                DB::raw("LOWER(REPLACE(REPLACE(channel_type, '-', '_'), ' ', '_'))"),
                $this->salesChannelAliases($channel)
            )
            ->whereDate('order_date', '<=', $to->toDateString())
            ->get();
        $sold = [];
        $last = collect();
        foreach ($sales as $sale) {
            foreach ($sale->items as $item) {
                if (! in_array((int) $item->product_id, $productIds, true)) continue;
                $quantity = max(0, (int) $item->quantity - $item->returnedQuantity());
                if ($quantity < 1) continue;
                $last->put((int) $item->product_id, max((string) $last->get((int) $item->product_id, ''), $sale->order_date->toDateString()));
                if ($sale->order_date->betweenIncluded($from, $to)) {
                    $sold[$item->product_id] = ($sold[$item->product_id] ?? 0) + $quantity;
                }
            }
        }
        return [$sold, $last];
    }

    private function salesChannelAliases(string $channel): array
    {
        return match ($channel) {
            'online' => ['online', 'online_order', 'online_orders', 'online_sales'],
            'walk_in' => ['walk_in', 'walkin'],
            default => [$channel],
        };
    }

    private function filterProducts(Collection $products, array $filters): Collection
    {
        $search = mb_strtolower(trim($filters['search'] ?? ''));
        return $products
            ->when($search !== '', fn ($rows) => $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['name']), $search)
                || str_contains(mb_strtolower($row['sku']), $search)
                || str_contains(mb_strtolower($row['category']), $search)))
            ->when(! empty($filters['category']), fn ($rows) => $rows->where('category', $filters['category']))
            ->when(! empty($filters['status']), function ($rows) use ($filters) {
                return in_array($filters['status'], ['active', 'inactive'], true)
                    ? $rows->where('product_status', $filters['status'])
                    : $rows->where('stock_status', $filters['status']);
            })->values();
    }

    private function exportCsv(Collection $products, string $channel)
    {
        return response()->streamDownload(function () use ($products) {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['Product Name', 'SKU', 'Category', 'Allocated Stock', 'Current Stock', 'Product Status', 'Stock Status', 'Date Added']);
            foreach ($products as $product) {
                fputcsv($stream, [$product['name'], $product['sku'], $product['category'], $product['allocated_stock'], $product['current_stock'], $product['product_status'], $product['stock_status'], $product['date_added']]);
            }
            fclose($stream);
        }, 'marketing-products-'.$channel.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function channelMeta(string $channel): array
    {
        return [
            'label' => Str::headline($channel),
            'icon' => match ($channel) {
                'tiktok' => 'fa-brands fa-tiktok', 'shopee' => 'fa-solid fa-bag-shopping',
                'lazada' => 'fa-solid fa-heart', 'wholesale' => 'fa-solid fa-boxes-stacked',
                'walk_in' => 'fa-solid fa-store', 'fully_booked' => 'fa-solid fa-book-open',
                'event' => 'fa-solid fa-tents', default => 'fa-solid fa-globe',
            },
        ];
    }
}
