<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductStockAllocation;
use App\Models\StoreHub;
use App\Models\User;
use App\Notifications\InventoryWorkflowNotification;
use App\Services\StockAllocationSales;
use App\Support\KeywordSearch;
use App\Support\CsvIdentifier;
use App\Support\ProductExportWorkbook;
use App\Support\XlsxTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAllocationController extends Controller
{
    private const CHANNELS = ['online', 'online_store', 'wholesale', 'shopee', 'lazada', 'tiktok'];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'sold_from' => ['nullable', 'date_format:Y-m-d', 'required_with:sold_to'],
            'sold_to' => ['nullable', 'date_format:Y-m-d', 'required_with:sold_from', 'after_or_equal:sold_from'],
            'selected_ids' => ['nullable', 'array'],
            'selected_ids.*' => ['integer', 'exists:products,id'],
        ]);
        $soldFrom = $filters['sold_from'] ?? null;
        $soldTo = $filters['sold_to'] ?? null;
        $hasSoldDateRange = $soldFrom !== null && $soldTo !== null;
        $user = auth()->user();
        $assignedHub = $user?->role !== 'admin' && $user?->store_hub_id
            ? StoreHub::find($user->store_hub_id)
            : null;
        abort_if($assignedHub && ! $assignedHub->is_head_office, 403, 'Stock allocations are only available for head office stores.');
        $canViewAllHubs = in_array($user?->role, ['admin', 'inventory_staff'], true)
            && (! $assignedHub || $assignedHub->is_head_office);
        $hubId = $request->integer('hub_id')
            ?: ($user?->role === 'admin' ? null : $user?->store_hub_id);

        if (! $canViewAllHubs) {
            $hubId = $user?->store_hub_id ?: 0;
        }

        $allocationHubs = $canViewAllHubs
            ? StoreHub::where('status', 'active')->where('is_head_office', true)->orderBy('name')->get()
            : StoreHub::whereKey($user?->store_hub_id)->where('status', 'active')->where('is_head_office', true)->get();
        if ($allocationHubs->count() === 1 && ! $hubId) {
            $hubId = (int) $allocationHubs->first()->id;
        }
        if ($hubId && $hubId !== 0) {
            abort_unless($allocationHubs->contains('id', (int) $hubId), 403, 'Stock allocations are only available for head office stores.');
        }
        $hub = $hubId ? $allocationHubs->firstWhere('id', (int) $hubId) : null;
        abort_if($hubId && ! $hub, 404);
        $query = Product::query()
            ->with('stockAllocation')
            ->whereIn('store_hub_id', $hubId ? [(int) $hubId] : $allocationHubs->modelKeys())
            ->when($request->filled('product_id'), fn ($builder) => $builder->whereKey($request->integer('product_id')))
            ->when($request->filled('search'), function ($builder) use ($request) {
                $search = $request->string('search')->toString();
                $builder->whereHas('catalogProduct', function ($nested) use ($search) {
                    KeywordSearch::apply($nested, $search, ['name', 'description', 'item_id', 'barcode']);
                });
            })
            ->when($hasSoldDateRange, function ($builder) use ($soldFrom, $soldTo) {
                $builder->whereIn('products.id', DB::table('transaction_items')
                    ->join('sales_transactions', 'sales_transactions.id', '=', 'transaction_items.transaction_id')
                    ->where('transaction_items.quantity', '>', 0)
                    ->whereDate('sales_transactions.order_date', '>=', $soldFrom)
                    ->whereDate('sales_transactions.order_date', '<=', $soldTo)
                    ->where(function ($query) {
                        $query->whereNull('sales_transactions.channel_type')
                            ->orWhere('sales_transactions.channel_type', '<>', 'event');
                    })
                    ->where(function ($query) {
                        $query->whereNull('sales_transactions.status')
                            ->orWhereNotIn('sales_transactions.status', ['cancelled', 'rejected']);
                    })
                    ->select('transaction_items.product_id'));
            })
            ->orderByCatalog('item_id');

        $products = $query->paginate(25)->withQueryString();
        $soldByProduct = app(StockAllocationSales::class)->soldByProduct(
            $products->getCollection()->pluck('id'),
            $soldFrom,
            $soldTo,
            includeEventSales: false,
            includeFullyBookedSales: false
        );

        $products->getCollection()->transform(function (Product $product) use ($soldByProduct) {
            $allocation = $product->stockAllocation;
            $allocated = collect(self::CHANNELS)->mapWithKeys(
                fn ($channel) => [$channel => (int) ($allocation?->{$channel} ?? 0)]
            );
            $sold = $soldByProduct->get($product->id, collect());
            $product->allocation_values = $allocated;
            $product->sold_values = $sold;
            $product->remaining_values = $allocated;
            $product->starting_inventory = max(0, (int) $product->stock);
            $product->physical_stock_total = max(0, (int) $product->stock);

            return $product;
        });

        $assignedChannels = $user?->role === 'sales_marketing_staff'
            ? collect($user->sales_channels ?? [])->map(fn ($channel) => $this->normalizeChannel($channel))->filter()->values()->all()
            : self::CHANNELS;
        $allocationImportReview = session('allocation_import_review');
        if (is_array($allocationImportReview) && (int) ($allocationImportReview['hub_id'] ?? 0) !== (int) ($hub?->id ?? 0)) {
            $allocationImportReview = null;
        }
        $selectedAllocationIds = array_values(array_unique(array_map('intval', $request->input('selected_ids', []))));

        return view('stock-allocation.index', compact(
            'products',
            'allocationHubs',
            'hub',
            'assignedChannels',
            'soldFrom',
            'soldTo',
            'hasSoldDateRange',
            'allocationImportReview',
            'selectedAllocationIds',
        ));
    }

    public function export(Request $request)
    {
        $validated = $request->validate([
            'hub_id' => ['required', 'integer', 'exists:store_hubs,id'],
            'search' => ['nullable', 'string', 'max:255'],
            'export_scope' => ['nullable', 'in:all,selected'],
            'selected_ids' => ['nullable', 'array'],
            'selected_ids.*' => ['integer', 'exists:products,id'],
        ]);

        $user = auth()->user();
        abort_unless($user?->can('manage-inventory'), 403);
        $hub = StoreHub::findOrFail((int) $validated['hub_id']);
        abort_unless($hub->is_head_office, 403);

        $query = Product::query()
            ->with('stockAllocation')
            ->where('store_hub_id', $hub->id);

        $selectedIds = array_values(array_unique(array_map('intval', $validated['selected_ids'] ?? [])));
        $exportScope = $validated['export_scope'] ?? ($selectedIds !== [] ? 'selected' : 'all');
        if ($exportScope === 'selected' && $selectedIds !== []) {
            $query->whereIn('id', $selectedIds);
        } elseif (filled($validated['search'] ?? null)) {
            $search = (string) $validated['search'];
            $query->whereHas('catalogProduct', fn ($builder) => KeywordSearch::apply($builder, $search, ['name', 'description', 'item_id', 'barcode']));
        }

        $rows = [[
            'ITEM ID',
            'Product Name',
            'Total Physical Stocks',
            'Online',
            'Wholesale',
            'Shopee',
            'Lazada',
            'Tiktok',
            'Online Store',
        ]];

        $query->orderByCatalog('item_id')->get()->each(function (Product $product) use (&$rows) {
            $allocation = $product->stockAllocation;
            $rows[] = [
                CsvIdentifier::write($product->item_id, 'Item ID'),
                $product->name,
                (int) $product->stock,
                (int) ($allocation?->online ?? 0),
                (int) ($allocation?->wholesale ?? 0),
                (int) ($allocation?->shopee ?? 0),
                (int) ($allocation?->lazada ?? 0),
                (int) ($allocation?->tiktok ?? 0),
                (int) ($allocation?->online_store ?? 0),
            ];
        });

        $filename = 'StockAllocations_'.$hub->code.'_'.now()->format('Ymd_His').'.xlsx';

        return response(ProductExportWorkbook::fromRows(
            $rows,
            ['ITEM ID', 'Product Name', 'Total Physical Stocks'],
            ['Online', 'Wholesale', 'Shopee', 'Lazada', 'Tiktok', 'Online Store'],
            [
                'ITEM ID' => 18,
                'Product Name' => 48,
                'Total Physical Stocks' => 22,
                'Online' => 14,
                'Wholesale' => 14,
                'Shopee' => 14,
                'Lazada' => 14,
                'Tiktok' => 14,
                'Online Store' => 16,
            ]
        ), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function import(Request $request)
    {
        $validated = $request->validate([
            'hub_id' => ['required', 'integer', 'exists:store_hubs,id'],
            'file' => ['required', 'file', 'extensions:xlsx', 'max:10240'],
        ]);

        $user = auth()->user();
        abort_unless($user?->can('manage-inventory'), 403);
        $hub = StoreHub::findOrFail((int) $validated['hub_id']);
        abort_unless($hub->is_head_office, 403);

        try {
            $worksheetRows = XlsxTable::read($request->file('file')->getRealPath());
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        $header = array_shift($worksheetRows);
        if (! is_array($header) || $header === []) {
            throw ValidationException::withMessages(['file' => 'The Excel worksheet must include a header row.']);
        }

        $columns = [];
        foreach ($header as $index => $value) {
            $columns[$this->normalizeAllocationHeader((string) $value)] = $index;
        }

        $required = ['item_id', 'total_physical_stocks', 'online', 'wholesale', 'shopee', 'lazada', 'tiktok', 'online_store'];
        foreach ($required as $column) {
            if (! array_key_exists($column, $columns)) {
                throw ValidationException::withMessages(['file' => 'The Excel worksheet must include the '.$this->allocationHeaderLabel($column).' column.']);
            }
        }

        $rows = [];
        $seen = [];
        foreach ($worksheetRows as $lineIndex => $values) {
            $line = $lineIndex + 2;
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $value = fn (string $column) => trim((string) ($values[$columns[$column] ?? -1] ?? ''));
            $itemId = CsvIdentifier::read($value('item_id'), "Row {$line} ITEM ID");
            if ($itemId === '') {
                throw ValidationException::withMessages(['file' => "Row {$line} requires an ITEM ID."]);
            }
            if (isset($seen[$itemId])) {
                throw ValidationException::withMessages(['file' => "Item ID {$itemId} is duplicated in the worksheet."]);
            }
            $seen[$itemId] = true;

            $product = Product::where('store_hub_id', $hub->id)
                ->whereHas('catalogProduct', fn ($catalog) => $catalog->whereRaw('LOWER(TRIM(item_id)) = ?', [strtolower($itemId)]))
                ->with('stockAllocation')
                ->first();
            if (! $product && ctype_digit($itemId)) {
                $product = Product::where('store_hub_id', $hub->id)
                    ->whereKey((int) $itemId)
                    ->with('stockAllocation')
                    ->first();
            }
            if (! $product && ctype_digit($itemId)) {
                $product = Product::where('store_hub_id', $hub->id)
                    ->whereHas('catalogProduct', fn ($catalog) => $catalog->whereKey((int) $itemId))
                    ->with('stockAllocation')
                    ->first();
            }
            if (! $product) {
                throw ValidationException::withMessages(['file' => "Row {$line} has unknown Item ID {$itemId}."]);
            }

            $physicalStock = $this->allocationNumber($value('total_physical_stocks'), "Row {$line} Total Physical Stocks");
            if ((int) $product->stock === 0) {
                $rows[] = [
                    'product_id' => $product->id,
                    'item_id' => $itemId,
                    'name' => $product->name ?: $product->description ?: 'Unnamed Product',
                    'physical_stock' => 0,
                    'worksheet_physical_stock' => $physicalStock,
                    'physical_stock_changed' => false,
                    'overstock' => false,
                    'skipped' => true,
                    'allocations' => [
                        'online' => 0,
                        'wholesale' => 0,
                        'shopee' => 0,
                        'lazada' => 0,
                        'tiktok' => 0,
                        'online_store' => 0,
                    ],
                ];
                continue;
            }
            $allocations = [];
            foreach (['online', 'wholesale', 'shopee', 'lazada', 'tiktok', 'online_store'] as $channel) {
                $allocations[$channel] = $this->allocationNumber($value($channel), "Row {$line} ".$this->allocationHeaderLabel($channel));
            }
            $total = array_sum($allocations);
            $overstock = $total > (int) $product->stock;

            $rows[] = [
                'product_id' => $product->id,
                'item_id' => $itemId,
                'name' => $product->name ?: $product->description ?: 'Unnamed Product',
                'physical_stock' => (int) $product->stock,
                'worksheet_physical_stock' => $physicalStock,
                'physical_stock_changed' => $physicalStock !== (int) $product->stock,
                'overstock' => $overstock,
                'skipped' => false,
                'allocations' => $allocations,
            ];
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The Excel worksheet contains no product rows.']);
        }

        session(['allocation_import_review' => [
            'hub_id' => $hub->id,
            'rows' => $rows,
            'has_errors' => collect($rows)->contains(fn ($row) => $row['overstock']),
            'matched_count' => count($rows),
            'skipped_count' => collect($rows)->where('skipped', true)->count(),
        ]]);

        return redirect()->route('stock-allocation.index', ['hub_id' => $hub->id])
            ->with('success', 'Excel allocations staged. Review the changes before applying.');
    }

    public function cancelImport(Request $request)
    {
        session()->forget('allocation_import_review');

        return redirect()->route('stock-allocation.index', array_filter([
            'hub_id' => $request->input('hub_id'),
            'search' => $request->input('search'),
        ]));
    }

    public function confirmImport(Request $request)
    {
        $validated = $request->validate([
            'hub_id' => ['required', 'integer', 'exists:store_hubs,id'],
        ]);

        $review = session('allocation_import_review');
        abort_unless(is_array($review) && (int) ($review['hub_id'] ?? 0) === (int) $validated['hub_id'], 422);

        $rows = $review['rows'] ?? [];
        if ($rows === []) {
            abort(422, 'There are no staged allocation changes.');
        }

        $appliedRows = 0;
        $skippedRows = 0;
        DB::transaction(function () use ($validated, $rows, &$appliedRows, &$skippedRows) {
            foreach ($rows as $row) {
                if ($row['skipped'] ?? false) {
                    $skippedRows++;
                    continue;
                }
                $product = Product::whereKey((int) $row['product_id'])
                    ->where('store_hub_id', (int) $validated['hub_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $total = array_sum($row['allocations']);
                if ($total > (int) $product->stock) {
                    throw ValidationException::withMessages([
                        'allocations' => "Allocation for {$product->name} exceeds its {$product->stock} units of Good stock.",
                    ]);
                }

                ProductStockAllocation::updateOrCreate(
                    ['product_id' => $product->id],
                    $row['allocations']
                );
                $appliedRows++;
            }
        });

        session()->forget('allocation_import_review');

        return redirect()->route('stock-allocation.index', ['hub_id' => $validated['hub_id']])
            ->with('success', "Reviewed stock allocations applied successfully. {$appliedRows} item(s) updated, {$skippedRows} zero-stock item(s) skipped.");
    }

    private function normalizeAllocationHeader(string $header): string
    {
        return str_replace([' ', '-', '.'], '_', strtolower(trim(preg_replace('/\s+/', ' ', $header) ?? $header)));
    }

    private function allocationHeaderLabel(string $column): string
    {
        return match ($column) {
            'item_id' => 'ITEM ID',
            'total_physical_stocks' => 'Total Physical Stocks',
            'online_store' => 'Online Store',
            default => ucfirst($column),
        };
    }

    private function allocationNumber(string $value, string $label): int
    {
        if ($value === '') {
            throw ValidationException::withMessages(['file' => "{$label} is required."]);
        }
        if (! preg_match('/^\d+$/', $value)) {
            throw ValidationException::withMessages(['file' => "{$label} must be a nonnegative whole number."]);
        }

        return (int) $value;
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'hub_id' => ['required', 'exists:store_hubs,id'],
            'return_to' => ['nullable', 'in:verification-queue'],
            'return_hub_id' => ['nullable', 'integer', 'exists:store_hubs,id'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'search' => ['nullable', 'string', 'max:255'],
            'sold_from' => ['nullable', 'date_format:Y-m-d', 'required_with:sold_to'],
            'sold_to' => ['nullable', 'date_format:Y-m-d', 'required_with:sold_from', 'after_or_equal:sold_from'],
            'allocations' => ['required', 'array'],
            'allocations.*.online' => ['required', 'integer', 'min:0'],
            'allocations.*.online_store' => ['nullable', 'integer', 'min:0'],
            'allocations.*.wholesale' => ['required', 'integer', 'min:0'],
            'allocations.*.shopee' => ['required', 'integer', 'min:0'],
            'allocations.*.lazada' => ['required', 'integer', 'min:0'],
            'allocations.*.tiktok' => ['required', 'integer', 'min:0'],
        ]);

        $user = auth()->user();
        if ($user && ! in_array($user->role, ['admin', 'inventory_staff'], true)) {
            abort(403, 'Only inventory staff can update stock allocations.');
        }
        $assignedHub = $user?->role !== 'admin' && $user?->store_hub_id
            ? StoreHub::find($user->store_hub_id)
            : null;
        $canUpdateAllHubs = $user?->role === 'admin' || ! $assignedHub || $assignedHub->is_head_office;
        $targetHub = StoreHub::findOrFail($validated['hub_id']);
        abort_unless($targetHub->is_head_office, 403, 'Stock allocations are only available for head office stores.');
        if (! $canUpdateAllHubs && (int) $user->store_hub_id !== (int) $validated['hub_id']) {
            abort(403, 'Unauthorized action for this store hub.');
        }

        DB::transaction(function () use ($validated) {
            $products = Product::where('store_hub_id', $validated['hub_id'])
                ->whereIn('id', array_keys($validated['allocations']))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($validated['allocations'] as $productId => $values) {
                $product = $products->get((int) $productId);
                if (! $product) {
                    continue;
                }

                $total = collect(self::CHANNELS)->sum(fn ($channel) => (int) ($values[$channel] ?? 0));
                if ($total > max(0, (int) $product->stock)) {
                    abort(422, "The allocation for {$product->name} exceeds its Good stock available for allocation.");
                }

                ProductStockAllocation::updateOrCreate(
                    ['product_id' => $product->id],
                    collect(self::CHANNELS)->mapWithKeys(fn ($channel) => [$channel => (int) ($values[$channel] ?? 0)])->all()
                );
            }
        });

        $hub = StoreHub::find($validated['hub_id']);
        User::whereIn('role', ['admin', 'inventory_staff'])
            ->where('id', '<>', auth()->id())
            ->get()
            ->each(fn (User $recipient) => $recipient->notify(
                new InventoryWorkflowNotification(
                    'stock_allocation',
                    sprintf('%s updated stock allocation for %s.', auth()->user()->name, $hub?->name ?? 'the store hub'),
                    (int) $validated['hub_id'],
                    route('stock-allocation.index', ['hub_id' => $validated['hub_id']])
                )
            ));

        $allocationQuery = [
            'hub_id' => $validated['hub_id'],
            'product_id' => $validated['product_id'] ?? null,
            'search' => $validated['search'] ?? null,
            'sold_from' => $validated['sold_from'] ?? null,
            'sold_to' => $validated['sold_to'] ?? null,
            'return_to' => $validated['return_to'] ?? null,
            'return_hub_id' => $validated['return_hub_id'] ?? null,
        ];

        return redirect()->route('stock-allocation.index', array_filter($allocationQuery, fn ($value) => $value !== null && $value !== ''))
            ->with('success', 'Stock allocations updated successfully.');
    }
}
