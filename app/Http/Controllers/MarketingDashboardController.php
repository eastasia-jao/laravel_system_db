<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StoreHub;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
            'brand' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'availability' => ['nullable', Rule::in(['available', 'unavailable'])],
            'details_status' => ['nullable', Rule::in(['complete', 'missing_description', 'missing_category', 'missing_brand'])],
            'sort' => ['nullable', Rule::in(['name', 'sku', 'category', 'brand', 'availability', 'details_status', 'date_added', 'last_updated'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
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
            ->values();

        $categories = $products->pluck('category')->filter(fn ($value) => $value !== 'Uncategorized')->unique()->sort()->values();
        $brands = $products->pluck('brand')->filter(fn ($value) => $value !== 'Unspecified')->unique()->sort()->values();

        $summary = [
            'products_in_channel' => $products->where('product_status', 'active')->count(),
            'ready_to_promote' => $products->where('product_status', 'active')->where('details_status', 'complete')->count(),
            'needs_details' => $products->where('product_status', 'active')->where('details_status', '!=', 'complete')->count(),
            'new_this_period' => $products->where('date_added_value', '>=', $from->toDateString())
                ->where('date_added_value', '<=', $to->toDateString())->count(),
            'currently_available' => $products->where('availability', 'available')->count(),
        ];

        $completeness = [
            'missing_description' => $products->filter(fn ($row) => ! $row['has_description'])->count(),
            'missing_category' => $products->filter(fn ($row) => ! $row['has_category'])->count(),
            'missing_brand' => $products->filter(fn ($row) => ! $row['has_brand'])->count(),
            'complete' => $products->filter(fn ($row) => $row['details_status'] === 'complete')->count(),
        ];
        $completenessPercent = $products->isEmpty() ? 0 : round(($completeness['complete'] / $products->count()) * 100);

        $categoryCounts = $products->groupBy('category')->map->count();
        $brandCounts = $products->groupBy('brand')->map->count();

        $trendRows = $products->filter(fn ($row) => $row['date_added_value'] >= $from->toDateString()
            && $row['date_added_value'] <= $to->toDateString())
            ->groupBy('date_added_value')->map->count()->sortKeys();
        $distinctTrendDates = $trendRows->count();
        $trend = $distinctTrendDates > 1
            ? ['labels' => $trendRows->keys()->values(), 'values' => $trendRows->values()]
            : ['labels' => [], 'values' => []];

        $filtered = $this->filterProducts($products, $filters, $from, $to);
        $sort = $filters['sort'] ?? 'name';
        $direction = $filters['direction'] ?? 'asc';
        $filtered = $direction === 'desc' ? $filtered->sortByDesc($sort) : $filtered->sortBy($sort);

        if (($filters['export'] ?? null) === 'csv') {
            return $this->exportCsv($filtered, $channel);
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $productRecords = (new LengthAwarePaginator(
            $filtered->forPage($page, 25)->values(),
            $filtered->count(),
            25,
            $page,
            ['path' => $request->url()]
        ))->withQueryString();

        $attention = [
            'missing_description' => [
                'count' => $products->filter(fn ($row) => ! $row['has_description'])->count(),
                'rows' => $products->filter(fn ($row) => ! $row['has_description'])->sortBy('name')->take(5)->values(),
            ],
            'missing_category_brand' => [
                'count' => $products->filter(fn ($row) => ! $row['has_category'] || ! $row['has_brand'])->count(),
                'rows' => $products->filter(fn ($row) => ! $row['has_category'] || ! $row['has_brand'])->sortBy('name')->take(5)->values(),
            ],
            'new_missing_details' => [
                'count' => $products->filter(fn ($row) => $row['date_added_value'] >= $from->toDateString()
                    && $row['date_added_value'] <= $to->toDateString()
                    && $row['details_status'] !== 'complete')->count(),
                'rows' => $products->filter(fn ($row) => $row['date_added_value'] >= $from->toDateString()
                    && $row['date_added_value'] <= $to->toDateString()
                    && $row['details_status'] !== 'complete')->sortByDesc('date_added_value')->take(5)->values(),
            ],
        ];

        $chartData = [
            'completeness' => [
                'labels' => ['Complete', 'Missing Description', 'Missing Category', 'Missing Brand'],
                'values' => [$completeness['complete'], $completeness['missing_description'], $completeness['missing_category'], $completeness['missing_brand']],
            ],
            'categories' => $this->topWithOthers($categoryCounts),
            'brands' => $this->topWithOthers($brandCounts),
            'trend' => $trend,
            'trendHasData' => $distinctTrendDates > 1,
        ];

        $channelMeta = $this->channelMeta($channel);
        return view('marketing.dashboard', compact(
            'channels', 'channel', 'channelMeta', 'from', 'to', 'products', 'categories', 'brands',
            'summary', 'completeness', 'completenessPercent', 'chartData', 'productRecords', 'attention'
        ));
    }

    private function assignedChannels(Request $request): Collection
    {
        return collect($request->user()->sales_channels ?? [])
            ->map(fn ($channel) => $this->normalizeChannel($channel))->filter()->unique()->values();
    }

    private function normalizeChannel(?string $channel): string
    {
        return match (strtolower(str_replace(['-', ' '], '_', trim((string) $channel)))) {
            'online_order', 'online_orders', 'online_sales' => 'online',
            'walkin' => 'walk_in',
            default => strtolower(str_replace(['-', ' '], '_', trim((string) $channel))),
        };
    }

    private function isListedInChannel(Product $product, string $channel): bool
    {
        if (! in_array($channel, self::ALLOCATION_CHANNELS, true)) {
            return true;
        }

        return max(0, (int) ($product->stockAllocation?->{$channel} ?? 0)) > 0;
    }

    private function productRecord(Product $product, string $channel): array
    {
        $category = trim((string) ($product->retail_department ?: $product->retail_group));
        $brand = trim((string) $product->brand);
        $description = trim((string) ($product->description ?: $product->name));
        $hasDescription = trim((string) $product->description) !== '';
        $hasCategory = $category !== '';
        $hasBrand = $brand !== '';
        $availability = in_array($channel, self::ALLOCATION_CHANNELS, true)
            ? (max(0, (int) ($product->stockAllocation?->{$channel} ?? 0)) > 0 ? 'available' : 'unavailable')
            : (max(0, (int) $product->stock) > 0 ? 'available' : 'unavailable');

        $detailsStatus = match (true) {
            ! $hasDescription => 'missing_description',
            ! $hasCategory => 'missing_category',
            ! $hasBrand => 'missing_brand',
            default => 'complete',
        };

        return [
            'id' => $product->id,
            'name' => $description ?: $product->item_id,
            'description' => (string) $product->description,
            'sku' => (string) $product->item_id,
            'category' => $category ?: 'Uncategorized',
            'brand' => $brand ?: 'Unspecified',
            'availability' => $availability,
            'channel_listing_status' => $this->isListedInChannel($product, $channel) ? 'Listed' : 'Not listed',
            'details_status' => $detailsStatus,
            'details_status_label' => match ($detailsStatus) {
                'missing_description' => 'Needs Description',
                'missing_category' => 'Needs Category',
                'missing_brand' => 'Needs Brand',
                default => 'Complete',
            },
            'product_status' => $product->status ?: 'inactive',
            'date_added' => $product->created_at?->format('M d, Y') ?? '—',
            'date_added_value' => $product->created_at?->toDateString() ?? '',
            'last_updated' => $product->updated_at?->format('M d, Y') ?? '—',
            'last_updated_value' => $product->updated_at?->toDateString() ?? '',
            'has_description' => $hasDescription,
            'has_category' => $hasCategory,
            'has_brand' => $hasBrand,
        ];
    }

    private function filterProducts(Collection $products, array $filters, Carbon $from, Carbon $to): Collection
    {
        $search = mb_strtolower(trim($filters['search'] ?? ''));
        return $products
            ->when($search !== '', fn ($rows) => $rows->filter(fn ($row) =>
                str_contains(mb_strtolower($row['name']), $search)
                || str_contains(mb_strtolower($row['sku']), $search)))
            ->when(! empty($filters['category']), fn ($rows) => $rows->where('category', $filters['category']))
            ->when(! empty($filters['brand']), fn ($rows) => $rows->where('brand', $filters['brand']))
            ->when(! empty($filters['status']), fn ($rows) => $rows->where('product_status', $filters['status']))
            ->when(! empty($filters['availability']), fn ($rows) => $rows->where('availability', $filters['availability']))
            ->when(! empty($filters['details_status']), fn ($rows) => $rows->where('details_status', $filters['details_status']))
            ->filter(fn ($row) =>
                ($row['date_added_value'] >= $from->toDateString() && $row['date_added_value'] <= $to->toDateString())
                || ($row['last_updated_value'] >= $from->toDateString() && $row['last_updated_value'] <= $to->toDateString()))
            ->values();
    }

    private function topWithOthers(Collection $counts): array
    {
        $counts = $counts->sortDesc();
        $top = $counts->take(10);
        $labels = $top->keys()->values()->all();
        $values = $top->values()->all();

        if ($counts->count() > 10) {
            $labels[] = 'Others';
            $values[] = $counts->slice(10)->sum();
        }

        return ['labels' => $labels, 'values' => $values];
    }

    private function exportCsv(Collection $products, string $channel)
    {
        return response()->streamDownload(function () use ($products) {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['Name', 'SKU', 'Category', 'Brand', 'Availability', 'Details Status', 'Date Added', 'Last Updated']);
            foreach ($products as $product) {
                fputcsv($stream, [
                    $product['name'], $product['sku'], $product['category'], $product['brand'],
                    ucfirst($product['availability']), $product['details_status_label'],
                    $product['date_added'], $product['last_updated'],
                ]);
            }
            fclose($stream);
        }, 'marketing-products-'.$channel.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function channelMeta(string $channel): array
    {
        return [
            'label' => Str::headline($channel),
            'icon' => match ($channel) {
                'tiktok' => 'fa-brands fa-tiktok',
                'shopee' => 'fa-solid fa-bag-shopping',
                'lazada' => 'fa-solid fa-heart',
                'wholesale' => 'fa-solid fa-boxes-stacked',
                'walk_in' => 'fa-solid fa-store',
                'fully_booked' => 'fa-solid fa-book-open',
                'event' => 'fa-solid fa-tents',
                default => 'fa-solid fa-globe',
            },
        ];
    }
}
