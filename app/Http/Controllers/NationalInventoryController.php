<?php

namespace App\Http\Controllers;

use App\Models\CatalogProduct;
use App\Models\NationalProduct;
use App\Models\StaffActivityLog;
use App\Models\StoreHub;
use App\Support\CsvIdentifier;
use App\Support\ProductExportWorkbook;
use App\Support\XlsxTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NationalInventoryController extends Controller
{
    private const EXPORT_HEADERS = [
        'ID', 'Item ID', 'Name', 'Description', 'Barcode', 'Brand', 'Good Items', 'Damaged Items', 'Unit Type',
    ];

    public function index(Request $request)
    {
        $hub = $this->headOffice($request);
        $query = NationalProduct::query();

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('item_id', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%");
            });
        }

        $this->orderByItemId($query);
        $nationalProducts = $query->paginate(25)->withQueryString();

        return view('products.national', compact('nationalProducts', 'hub'));
    }

    public function import(Request $request)
    {
        $hub = $this->headOffice($request);
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx', 'max:10240'],
        ]);
        try {
            $worksheetRows = XlsxTable::read($request->file('file')->getRealPath());
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }
        $header = array_shift($worksheetRows);
        if (! is_array($header)) {
            throw ValidationException::withMessages(['file' => 'The Excel worksheet must include a header row.']);
        }

        $columns = collect($header)->mapWithKeys(fn ($value, $index) => [
            $this->normalizeHeader((string) $value) => $index,
        ]);
        if (! $columns->has('item_id')) {
            throw ValidationException::withMessages(['file' => 'The Excel worksheet must include an Item ID column.']);
        }

        $rows = [];
        $seenItemIds = [];
        $line = 1;
        foreach ($worksheetRows as $values) {
            $line++;
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $value = fn (string $key) => $columns->has($key) ? trim((string) ($values[$columns[$key]] ?? '')) : '';
            $itemId = CsvIdentifier::read($value('item_id'), "Row {$line} Item ID");
            if ($itemId === '') {
                throw ValidationException::withMessages(['file' => "Row {$line} requires an Item ID."]);
            }
            if (isset($seenItemIds[$itemId])) {
                throw ValidationException::withMessages(['file' => "Item ID {$itemId} is duplicated in rows {$seenItemIds[$itemId]} and {$line}."]);
            }
            $seenItemIds[$itemId] = $line;

            $row = [
                'item_id' => $itemId,
                'name' => $value('name'),
                'description' => $value('description') ?: null,
                'barcode' => ($barcode = CsvIdentifier::read($value('barcode'), "Row {$line} Barcode")) !== '' ? $barcode : null,
                'brand' => $value('brand') ?: null,
                'stock' => $columns->has('stock') ? $this->stock($value('stock'), $line) : null,
                'unit_type' => $value('unit_type') ?: null,
            ];
            if ($columns->has('damaged_stock')) {
                $row['damaged_stock'] = $this->stock($value('damaged_stock'), $line, 'Damaged Items');
            }
            $rows[] = $row;
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The Excel worksheet contains no product rows.']);
        }

        $catalogByItemId = [];
        foreach (array_chunk(array_keys($seenItemIds), 500) as $itemIds) {
            foreach (CatalogProduct::whereIn('item_id', $itemIds)->get() as $catalogProduct) {
                $catalogByItemId[(string) $catalogProduct->item_id] = $catalogProduct;
            }
        }

        $reviewRows = [];
        foreach ($rows as $row) {
            $product = NationalProduct::where('item_id', $row['item_id'])->first();
            $catalogProduct = $catalogByItemId[$row['item_id']] ?? null;
            $displayName = $this->firstValue($row['name'], $catalogProduct?->name, $product?->name, $row['description'], $catalogProduct?->description, $row['item_id']);
            $reviewRows[] = [
                'operation' => $product ? 'update' : 'create',
                'item_id' => $row['item_id'],
                'name' => $displayName,
                'description' => $this->firstValue($row['description'], $catalogProduct?->description, $product?->description),
                'barcode' => $this->firstValue($row['barcode'], $catalogProduct?->barcode, $product?->barcode),
                'brand' => $this->firstValue($row['brand'], $catalogProduct?->brand, $product?->brand),
                'unit_type' => $this->firstValue($row['unit_type'], $catalogProduct?->unit_type, $product?->unit_type),
                'good_items' => $row['stock'] ?? $product?->stock ?? 0,
                'damaged_items' => $row['damaged_stock'] ?? $product?->damaged_stock ?? 0,
            ];
        }

        session(['national_import_review' => [
            'hub_id' => $hub->id,
            'rows' => $reviewRows,
        ]]);

        return redirect()->route('national-inventory.index', ['hub_id' => $hub->id])
            ->with('success', 'National inventory staged. Review the changes before applying.');
    }

    public function confirmImport(Request $request)
    {
        $hub = $this->headOffice($request);
        $review = session('national_import_review');
        abort_unless(is_array($review) && (int) ($review['hub_id'] ?? 0) === (int) $hub->id, 422);

        $rows = $review['rows'] ?? [];
        if ($rows === []) {
            abort(422, 'There are no staged National inventory changes.');
        }

        $created = 0;
        $updated = 0;
        $logItems = [];
        DB::transaction(function () use ($rows, $hub, $request, &$created, &$updated, &$logItems) {
            foreach ($rows as $row) {
                $product = NationalProduct::where('item_id', $row['item_id'])->lockForUpdate()->first();
                $operation = $product ? 'updated' : 'created';
                $stockBefore = $product?->stock ?? 0;
                $product ? $updated++ : $created++;
                $product = NationalProduct::updateOrCreate(['item_id' => $row['item_id']], [
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'barcode' => $row['barcode'],
                    'brand' => $row['brand'],
                    'unit_type' => $row['unit_type'],
                    'stock' => $row['good_items'],
                    'damaged_stock' => $row['damaged_items'],
                    'status' => $product?->status ?? 'active',
                ]);
                $logItems[] = [
                    'product_id' => null,
                    'item_id' => $product->item_id,
                    'product_name' => $product->name,
                    'operation' => $operation,
                    'stock_before' => $stockBefore,
                    'stock_after' => $product->stock,
                    'details' => ['inventory_scope' => 'national', 'national_product_id' => $product->id],
                ];
            }

            $activityLog = StaffActivityLog::create([
                'user_id' => $request->user()->id,
                'store_hub_id' => $hub->id,
                'action_type' => 'product_import',
                'description' => "Imported {$created} new and updated {$updated} National inventory item(s).",
                'details' => ['inventory_scope' => 'national', 'created_count' => $created, 'updated_count' => $updated],
                'ip_address' => $request->ip(),
            ]);
            $activityLog->items()->createMany($logItems);
        });

        session()->forget('national_import_review');

        return redirect()->route('national-inventory.index', ['hub_id' => $hub->id])
            ->with('success', "National inventory import complete: {$created} new and {$updated} updated item(s).");
    }

    public function cancelImport(Request $request)
    {
        session()->forget('national_import_review');
        $hub = $this->headOffice($request);

        return redirect()->route('national-inventory.index', ['hub_id' => $hub->id]);
    }

    public function export(Request $request)
    {
        $hub = $this->headOffice($request);
        $request->validate([
            'export_all' => ['sometimes', 'boolean'],
            'product_ids' => ['sometimes', 'array', 'max:5000'],
            'product_ids.*' => ['integer', 'distinct', 'exists:national_products,id'],
        ]);

        $query = NationalProduct::query();
        if (! $request->boolean('export_all')) {
            $ids = $request->input('product_ids', []);
            if ($ids === []) {
                throw ValidationException::withMessages(['product_ids' => 'Select at least one National product or choose Export All.']);
            }
            $query->whereIn('id', $ids);
        }
        $count = (clone $query)->count();

        $activityLog = StaffActivityLog::create([
            'user_id' => $request->user()->id,
            'store_hub_id' => $hub->id,
            'action_type' => 'product_export',
            'description' => "Exported {$count} National inventory item(s) to Excel.",
            'details' => ['inventory_scope' => 'national', 'item_count' => $count],
            'ip_address' => $request->ip(),
        ]);
        (clone $query)->orderBy('id')->chunk(250, function ($products) use ($activityLog) {
            $activityLog->items()->createMany($products->map(fn (NationalProduct $product) => [
                'product_id' => null,
                'item_id' => $product->item_id,
                'product_name' => $product->name,
                'operation' => 'exported',
                'stock_before' => $product->stock,
                'stock_after' => $product->stock,
                'details' => ['inventory_scope' => 'national', 'national_product_id' => $product->id],
            ])->all());
        });

        $filename = 'national_inventory_'.now()->format('Ymd_His').'.xlsx';
        $rows = [self::EXPORT_HEADERS];
        $query->orderBy('id')->chunk(250, function ($products) use (&$rows) {
            foreach ($products as $product) {
                $rows[] = [
                    $product->id,
                    CsvIdentifier::read($product->item_id, "National product {$product->id} Item ID"),
                    $product->name,
                    $product->description,
                    CsvIdentifier::read($product->barcode, "National product {$product->id} Barcode"),
                    $product->brand,
                    $product->stock,
                    $product->damaged_stock,
                    $product->unit_type,
                ];
            }
        });

        return response(ProductExportWorkbook::fromRows(
            $rows,
            ['ID', 'Item ID', 'Name', 'Description', 'Barcode', 'Brand', 'Good Items', 'Damaged Items', 'Unit Type'],
            []
        ), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function update(Request $request, NationalProduct $nationalProduct)
    {
        $hub = $this->headOffice($request);
        $request->merge([
            'item_id' => CsvIdentifier::read($request->input('item_id'), 'Item ID'),
            'barcode' => CsvIdentifier::read($request->input('barcode'), 'Barcode') ?: null,
        ]);
        $validated = $request->validate([
            'item_id' => ['required', 'string', 'max:255', Rule::unique('national_products', 'item_id')->ignore($nationalProduct->id)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'stock' => ['required', 'integer', 'min:0'],
            'unit_type' => ['nullable', 'string', 'max:255'],
        ]);
        $nationalProduct->update($validated);

        return redirect()->route('national-inventory.index', ['hub_id' => $hub->id]);
    }

    public function toggleStatus(Request $request, NationalProduct $nationalProduct)
    {
        $hub = $this->headOffice($request);
        $nationalProduct->status = $nationalProduct->status === 'active' ? 'inactive' : 'active';
        $nationalProduct->save();

        return redirect()->route('national-inventory.index', ['hub_id' => $hub->id]);
    }

    public function destroy(Request $request, NationalProduct $nationalProduct)
    {
        $hub = $this->headOffice($request);
        abort_unless($request->user()->role === 'admin', 403);
        $nationalProduct->delete();

        return redirect()->route('national-inventory.index', ['hub_id' => $hub->id]);
    }

    private function headOffice(Request $request): StoreHub
    {
        $user = $request->user();
        abort_unless(in_array($user?->role, ['admin', 'inventory_staff'], true), 403);
        $query = StoreHub::query()->where('status', 'active')->where('is_head_office', true);
        if ($user->role === 'inventory_staff') {
            $query->whereKey($user->hub_id);
        }
        $hub = $request->integer('hub_id')
            ? $query->whereKey($request->integer('hub_id'))->first()
            : $query->orderBy('name')->first();
        abort_unless($hub, 403, 'National inventory is available only in an active Head Office mode.');

        return $hub;
    }

    private function normalizeHeader(string $header): string
    {
        $header = Str::of((string) preg_replace('/^\xEF\xBB\xBF/', '', $header))->lower()->replace(['/', '-'], ' ')->squish()->value();

        return match ($header) {
            'id' => 'id',
            'item id', 'item code' => 'item_id',
            'name', 'product name' => 'name',
            'description' => 'description',
            'barcode' => 'barcode',
            'brand' => 'brand',
            'stock', 'quantity', 'good items', 'good stock' => 'stock',
            'damaged items', 'damaged stock' => 'damaged_stock',
            'unit type', 'unit' => 'unit_type',
            default => Str::snake($header),
        };
    }

    private function stock(string $value, int $line, string $label = 'Stock'): int
    {
        if ($value === '') {
            return 0;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw ValidationException::withMessages(['file' => "Row {$line} {$label} must be a non-negative whole number."]);
        }

        return (int) $value;
    }

    private function firstValue(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function orderByItemId($query): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $query->orderByRaw("CASE WHEN item_id <> '' AND item_id NOT GLOB '*[^0-9]*' THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN item_id <> '' AND item_id NOT GLOB '*[^0-9]*' THEN LENGTH(LTRIM(item_id, '0')) END")
                ->orderByRaw("CASE WHEN item_id <> '' AND item_id NOT GLOB '*[^0-9]*' THEN LTRIM(item_id, '0') END");
        } elseif ($driver === 'pgsql') {
            $query->orderByRaw("CASE WHEN item_id ~ '^[0-9]+$' THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN item_id ~ '^[0-9]+$' THEN LENGTH(LTRIM(item_id, '0')) END")
                ->orderByRaw("CASE WHEN item_id ~ '^[0-9]+$' THEN LTRIM(item_id, '0') END");
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $query->orderByRaw("CASE WHEN item_id REGEXP '^[0-9]+$' THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN item_id REGEXP '^[0-9]+$' THEN LENGTH(TRIM(LEADING '0' FROM item_id)) END")
                ->orderByRaw("CASE WHEN item_id REGEXP '^[0-9]+$' THEN TRIM(LEADING '0' FROM item_id) END");
        } else {
            $query->orderByRaw('LENGTH(item_id)');
        }

        $query->orderBy('item_id');
    }
}
