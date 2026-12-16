@extends('layouts.app')

@section('content')
<style>
    .inventory-dashboard { color: #243247; }
    .inventory-dashboard .panel { background: #fff; border: 1px solid #dfe7f1; border-radius: 14px; box-shadow: 0 4px 16px rgba(24, 43, 73, .06); }
    .inventory-dashboard .filter-panel { padding: 1rem; }
    .inventory-dashboard .filter-title { color: #334155; font-size: .78rem; font-weight: 750; }
    .inventory-dashboard .metric-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: .85rem; }
    .inventory-dashboard .metric { min-height: 112px; padding: 1rem; border-top: 4px solid var(--metric-color); }
    .inventory-dashboard .metric-icon { width: 38px; height: 38px; display: inline-flex; align-items: center; justify-content: center; border-radius: 11px; color: var(--metric-color); background: #eef4ff; }
    .inventory-dashboard .metric-label { margin-top: .7rem; color: #64748b; font-size: .68rem; font-weight: 800; letter-spacing: .035em; text-transform: uppercase; }
    .inventory-dashboard .metric-value { margin-top: .15rem; color: #17345d; font-size: 1.45rem; font-weight: 850; font-variant-numeric: tabular-nums; }
    .inventory-dashboard .metric-help { color: #64748b; font-size: .68rem; }
    .inventory-dashboard .section-title { color: #17345d; font-size: 1rem; font-weight: 800; }
    .inventory-dashboard .section-help { color: #64748b; font-size: .76rem; }
    .inventory-dashboard .health-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .8rem; }
    .inventory-dashboard .health-card { padding: 1rem; border: 1px solid #e2e8f0; border-left: 4px solid var(--health-color); border-radius: 12px; color: inherit; background: var(--health-bg); text-decoration: none; transition: transform .15s ease, box-shadow .15s ease; }
    .inventory-dashboard .health-card:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(15, 23, 42, .09); }
    .inventory-dashboard .health-label { color: #64748b; font-size: .68rem; font-weight: 800; letter-spacing: .035em; text-transform: uppercase; }
    .inventory-dashboard .health-value { margin-top: .25rem; color: #17345d; font-size: 1.5rem; font-weight: 850; font-variant-numeric: tabular-nums; }
    .inventory-dashboard .health-help { color: #64748b; font-size: .68rem; }
    .inventory-dashboard .product-panel { min-height: 410px; }
    .inventory-dashboard .product-row { display: grid; grid-template-columns: 34px minmax(0, 1fr) auto; gap: .7rem; align-items: center; padding: .8rem 0; border-bottom: 1px solid #edf1f6; }
    .inventory-dashboard .rank { width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; border-radius: 9px; color: #52627a; background: #f1f5f9; font-size: .75rem; font-weight: 800; }
    .inventory-dashboard .product-name { color: #243247; font-size: .82rem; font-weight: 700; }
    .inventory-dashboard .product-code { color: #94a3b8; font-size: .68rem; }
    .inventory-dashboard .product-value { color: #17345d; font-size: .8rem; font-weight: 800; text-align: right; white-space: nowrap; }
    .inventory-dashboard .product-meta { color: #64748b; font-size: .67rem; font-weight: 500; }
    .inventory-dashboard .empty-state { padding: 3rem 1rem; color: #64748b; font-size: .82rem; text-align: center; }
    .inventory-dashboard .report-table { min-width: 760px; }
    .inventory-dashboard .report-table thead th { color: #52627a; background: #f8fafc; font-size: .7rem; font-weight: 800; white-space: nowrap; }
    .inventory-dashboard .report-table tbody td { color: #334155; font-size: .76rem; vertical-align: middle; }
    .inventory-dashboard .report-table .report-product { color: #17345d; font-weight: 700; }
    .inventory-dashboard .report-number { color: #17345d; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .inventory-dashboard .slow-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .65rem; }
    .inventory-dashboard .slow-summary-card { min-width: 0; padding: .8rem; border: 1px solid var(--summary-border); border-radius: 9px; background: var(--summary-bg); }
    .inventory-dashboard .slow-summary-label { color: #64748b; font-size: .62rem; font-weight: 800; text-transform: uppercase; }
    .inventory-dashboard .slow-summary-value { margin-top: .2rem; color: #17345d; font-size: 1.15rem; font-weight: 850; font-variant-numeric: tabular-nums; }
    .inventory-dashboard .slow-summary-help { color: #64748b; font-size: .63rem; }
    .inventory-dashboard .slow-status-badge { display: inline-block; padding: .2rem .55rem; border-radius: 999px; font-size: .65rem; font-weight: 700; white-space: nowrap; }
    .inventory-dashboard .slow-status-badge.slow { color: #854d0e; background: #fef3c7; }
    .inventory-dashboard .slow-status-badge.non_moving { color: #9a3412; background: #ffedd5; }
    .inventory-dashboard .slow-status-badge.dead { color: #991b1b; background: #fee2e2; }
    @media (max-width: 1199.98px) { .inventory-dashboard .metric-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 767.98px) { .inventory-dashboard .metric-grid, .inventory-dashboard .health-grid, .inventory-dashboard .slow-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 479.98px) { .inventory-dashboard .metric-grid, .inventory-dashboard .health-grid { grid-template-columns: 1fr; } }
</style>

@php
    $inventoryAlertParams = array_filter(['hub_id' => $hubId], fn ($value) => $value !== null && $value !== '');
    $inventoryScopeParams = request()->except(['channel', 'inventory_scope', 'slow_page']);
    $inventoryScopeParams['inventory_scope'] = 'store';
    $nationalInventoryScopeParams = request()->except(['channel', 'inventory_scope', 'slow_page']);
    $nationalInventoryScopeParams['inventory_scope'] = 'national';
    $inventoryHealthCardUrls = $isNationalInventoryDashboard
        ? [
            'out_of_stock' => route('dashboard.inventory-alerts', ['hub_id' => $nationalInventoryHubId, 'inventory_scope' => 'national', 'severity' => 'out_of_stock']),
            'critical' => route('dashboard.inventory-alerts', ['hub_id' => $nationalInventoryHubId, 'inventory_scope' => 'national', 'severity' => 'critical']),
            'low' => route('dashboard.inventory-alerts', ['hub_id' => $nationalInventoryHubId, 'inventory_scope' => 'national', 'severity' => 'low']),
            'healthy' => route('dashboard.inventory-alerts', ['hub_id' => $nationalInventoryHubId, 'inventory_scope' => 'national', 'severity' => 'healthy']),
        ]
        : [
            'out_of_stock' => route('dashboard.inventory-alerts', array_merge($inventoryAlertParams, ['severity' => 'out_of_stock'])),
            'critical' => route('dashboard.inventory-alerts', array_merge($inventoryAlertParams, ['severity' => 'critical'])),
            'low' => route('dashboard.inventory-alerts', array_merge($inventoryAlertParams, ['severity' => 'low'])),
            'healthy' => route('dashboard.inventory-alerts', array_merge($inventoryAlertParams, ['severity' => 'healthy'])),
        ];
@endphp

<div class="inventory-dashboard">
    <x-page-header class="mb-4" eyebrow="Inventory workspace" title="Inventory Dashboard" :description="$scopeName.' · Current stock health and movement activity'" icon="fa-boxes-stacked" />

    <section class="panel filter-panel mb-4">
        <form method="GET" action="{{ route('dashboard') }}" class="row g-3 align-items-end">
            <input type="hidden" name="inventory_scope" value="{{ $isNationalInventoryDashboard ? 'national' : 'store' }}">
            <div class="col-12 col-lg-5">
                @if($dashboardHubs->count() === 1)
                    <span class="form-label filter-title mb-1 d-block">Store location</span>
                    <div class="form-control bg-light">{{ $dashboardHubs->first()->name }}</div>
                    <input type="hidden" name="hub_id" value="{{ $dashboardHubs->first()->id }}">
                @else
                    <label for="dashboardHub" class="form-label filter-title mb-1">Store location</label>
                    <select name="hub_id" id="dashboardHub" class="form-select">
                        @if(auth()->user()?->role === 'admin')<option value="">All accessible stores</option>@endif
                        @foreach($dashboardHubs as $store)
                            <option value="{{ $store->id }}" @selected((int) $hubId === $store->id)>{{ $store->name }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <div class="col-6 col-lg-2">
                <label for="dashboardFrom" class="form-label filter-title mb-1">Movement from</label>
                <input type="date" id="dashboardFrom" name="from" value="{{ $fromDate->toDateString() }}" max="{{ $asOf->toDateString() }}" class="form-control" required>
            </div>
            <div class="col-6 col-lg-2">
                <label for="dashboardTo" class="form-label filter-title mb-1">Movement to</label>
                <input type="date" id="dashboardTo" name="to" value="{{ $asOf->toDateString() }}" min="{{ $fromDate->toDateString() }}" class="form-control" required>
            </div>
            <div class="col-12 col-lg-3 d-flex justify-content-lg-end">
                <button type="submit" class="btn btn-primary px-4"><i class="fa-solid fa-filter me-2"></i>Apply</button>
            </div>
        </form>
    </section>

    <div class="metric-grid mb-4">
        <section class="panel metric" style="--metric-color:#2563eb"><span class="metric-icon"><i class="fa-solid fa-boxes-stacked"></i></span><div class="metric-label">Active products</div><div class="metric-value">{{ number_format($inventoryOverview['products']) }}</div><div class="metric-help">products in the selected inventory</div></section>
        <section class="panel metric" style="--metric-color:#16a34a"><span class="metric-icon"><i class="fa-solid fa-box"></i></span><div class="metric-label">Good stock</div><div class="metric-value">{{ number_format($inventoryOverview['good_stock']) }}</div><div class="metric-help">sellable physical units</div></section>
        <section class="panel metric" style="--metric-color:#7c3aed"><span class="metric-icon"><i class="fa-solid fa-layer-group"></i></span><div class="metric-label">Allocated stock</div><div class="metric-value">{{ number_format($inventoryOverview['allocated_stock']) }}</div><div class="metric-help">units assigned to channels</div></section>
        <section class="panel metric" style="--metric-color:#0891b2"><span class="metric-icon"><i class="fa-solid fa-box-open"></i></span><div class="metric-label">Unallocated stock</div><div class="metric-value">{{ number_format($inventoryOverview['unallocated_stock']) }}</div><div class="metric-help">good units available to assign</div></section>
        <section class="panel metric" style="--metric-color:#dc2626"><span class="metric-icon"><i class="fa-solid fa-triangle-exclamation"></i></span><div class="metric-label">Damaged stock</div><div class="metric-value">{{ number_format($inventoryOverview['damaged_stock']) }}</div><div class="metric-help">units excluded from good stock</div></section>
    </div>

    <section class="panel p-3 p-lg-4 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
            <div>
                <h2 class="section-title mb-1"><i class="fa-solid fa-heart-pulse text-primary me-2"></i>Inventory Health</h2>
                <p class="section-help mb-0">{{ $isNationalInventoryDashboard ? 'National Inventory · Good stock only; damaged stock is excluded' : $scopeName.' · Physical good stock only; damaged stock is excluded' }}</p>
            </div>
            @if($canViewNationalInventory)
                <div class="btn-group btn-group-sm" role="group" aria-label="Inventory scope">
                    <a class="btn {{ $isNationalInventoryDashboard ? 'btn-outline-primary' : 'btn-primary' }}" href="{{ route('dashboard', $inventoryScopeParams) }}">Store Inventory</a>
                    <a class="btn {{ $isNationalInventoryDashboard ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('dashboard', $nationalInventoryScopeParams) }}">National Inventory</a>
                </div>
            @endif
        </div>
        <div class="health-grid">
            <a class="health-card" style="--health-color:#991b1b;--health-bg:#fff7f7" href="{{ $inventoryHealthCardUrls['out_of_stock'] }}"><div class="health-label">Out of stock</div><div class="health-value">{{ number_format($inventoryHealth['out_of_stock']) }}</div><div class="health-help">products at 0 units</div></a>
            <a class="health-card" style="--health-color:#dc2626;--health-bg:#fff8f8" href="{{ $inventoryHealthCardUrls['critical'] }}"><div class="health-label">Critical stock</div><div class="health-value">{{ number_format($inventoryHealth['critical']) }}</div><div class="health-help">1–10 units remaining</div></a>
            <a class="health-card" style="--health-color:#f59e0b;--health-bg:#fffbeb" href="{{ $inventoryHealthCardUrls['low'] }}"><div class="health-label">Low stock</div><div class="health-value">{{ number_format($inventoryHealth['low']) }}</div><div class="health-help">11–30 units remaining</div></a>
            <a class="health-card" style="--health-color:#16a34a;--health-bg:#f0fdf4" href="{{ $inventoryHealthCardUrls['healthy'] }}"><div class="health-label">Healthy stock</div><div class="health-value">{{ number_format($inventoryHealth['healthy']) }}</div><div class="health-help">more than 30 units</div></a>
        </div>
    </section>

    @if($isNationalInventoryDashboard)
        <div class="row g-4">
            <div class="col-xl-6"><section class="panel product-panel p-3 p-lg-4 h-100">
                <h2 class="section-title mb-1"><i class="fa-solid fa-ranking-star text-warning me-2"></i>Top 10 Products</h2>
                <p class="section-help mb-3">Products with the highest current good-stock quantity.</p>
                @forelse($topInventoryProducts as $product)
                    <div class="product-row"><span class="rank">{{ $loop->iteration }}</span><div><div class="product-name">{{ $product['name'] }}</div><div class="product-code">Item {{ $product['item_id'] }}</div></div><div class="product-value">{{ number_format($product['stock']) }} units<div class="product-meta">{{ number_format($product['allocated']) }} allocated</div></div></div>
                @empty<div class="empty-state">No active inventory products found.</div>@endforelse
            </section></div>

            <div class="col-xl-6"><section class="panel product-panel p-3 p-lg-4 h-100">
                <h2 class="section-title mb-1"><i class="fa-solid fa-hourglass-half text-secondary me-2"></i>Slow-Moving Items</h2>
                <p class="section-help mb-3">In-stock products with the lowest inventory movement from {{ $fromDate->format('M d, Y') }} to {{ $asOf->format('M d, Y') }}.</p>
                @forelse($slowInventoryItems as $product)
                    <div class="product-row"><span class="rank">{{ $slowInventoryItems->firstItem() + $loop->index }}</span><div><div class="product-name">{{ $product['name'] }}</div><div class="product-code">Item {{ $product['item_id'] }}</div></div><div class="product-value">{{ number_format($product['movement_units']) }} moved<div class="product-meta">{{ number_format($product['stock']) }} in stock</div></div></div>
                @empty<div class="empty-state">No in-stock products found.</div>@endforelse
                @if($slowInventoryItems->hasPages())<div class="mt-3">{{ $slowInventoryItems->onEachSide(1)->links() }}</div>@endif
            </section></div>
        </div>
    @else
        <section class="panel p-3 p-lg-4 mb-4">
            <div class="mb-3">
                <h2 class="section-title mb-1"><i class="fa-solid fa-ranking-star text-warning me-2"></i>Top 10 Sold Items</h2>
                <p class="section-help mb-0">Products with the highest quantity sold from {{ $fromDate->format('M d, Y') }} to {{ $asOf->format('M d, Y') }}.</p>
            </div>
            <div class="table-responsive">
                <table class="table table-sm report-table align-middle mb-0">
                    <thead><tr><th>Rank</th><th>Product</th><th class="text-end">Qty sold</th><th class="text-end">Sales amount</th><th class="text-end">In stock</th></tr></thead>
                    <tbody>
                        @forelse($topSoldProducts as $product)
                            <tr><td class="report-number">{{ $loop->iteration }}</td><td class="report-product">{{ $product['name'] }}</td><td class="text-end report-number">{{ number_format($product['qty_sold']) }}</td><td class="text-end report-number">₱{{ number_format($product['sales_amount'], 2) }}</td><td class="text-end">{{ number_format($product['stock']) }}</td></tr>
                        @empty
                            <tr><td colspan="5" class="empty-state">No sold products found in this date range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @php
            $slowFilterParams = request()->except(['slow_status', 'slow_page', 'slow_export']);
            $slowExportParams = request()->except(['slow_page', 'slow_export']);
            $slowExportParams['slow_export'] = '1';
            $slowStatusLabels = ['all' => 'All', 'slow' => 'Slow', 'non_moving' => 'Non-moving', 'dead' => 'Dead'];
        @endphp
        <section class="panel p-3 p-lg-4">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                <div>
                    <h2 class="section-title mb-1"><i class="fa-solid fa-hourglass-half text-secondary me-2"></i>Slow-Moving Items</h2>
                    <p class="section-help mb-0">In-stock products grouped by days since last sale.</p>
                </div>
                <span class="badge rounded-pill text-bg-primary">Stock aging report</span>
            </div>

            <div class="slow-summary mb-3">
                <div class="slow-summary-card" style="--summary-border:#f3e8b3;--summary-bg:#fffbeb"><div class="slow-summary-label">Slow moving</div><div class="slow-summary-value">{{ number_format($slowReportSummary['slow']) }}</div><div class="slow-summary-help">No sale in 61–180 days</div></div>
                <div class="slow-summary-card" style="--summary-border:#fed7aa;--summary-bg:#fff7ed"><div class="slow-summary-label">Non-moving</div><div class="slow-summary-value">{{ number_format($slowReportSummary['non_moving']) }}</div><div class="slow-summary-help">No sale in 181–365 days</div></div>
                <div class="slow-summary-card" style="--summary-border:#fecaca;--summary-bg:#fef2f2"><div class="slow-summary-label">Dead stock</div><div class="slow-summary-value">{{ number_format($slowReportSummary['dead']) }}</div><div class="slow-summary-help">No sale in over 365 days</div></div>
                <div class="slow-summary-card" style="--summary-border:#dbe4ef;--summary-bg:#f1f5f9"><div class="slow-summary-label">Tied-up value</div><div class="slow-summary-value">₱{{ number_format($slowReportSummary['tied_up_value'], 2) }}</div><div class="slow-summary-help">Stock × cost across these groups</div></div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <nav class="d-flex flex-wrap gap-1" aria-label="Slow item status filter">
                    @foreach($slowStatusLabels as $statusKey => $statusLabel)
                        <a class="btn btn-sm {{ $slowStatus === $statusKey ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('dashboard', array_merge($slowFilterParams, ['slow_status' => $statusKey])) }}">{{ $statusLabel }}@if($statusKey !== 'all') <span class="ms-1">{{ number_format($slowReportSummary[$statusKey]) }}</span>@endif</a>
                    @endforeach
                </nav>
                <div class="d-flex flex-wrap gap-2">
                    <form method="GET" action="{{ route('dashboard') }}" class="d-flex gap-2">
                        @if($hubId !== null)<input type="hidden" name="hub_id" value="{{ $hubId }}">@endif
                        <input type="hidden" name="inventory_scope" value="store">
                        <input type="hidden" name="from" value="{{ $fromDate->toDateString() }}">
                        <input type="hidden" name="to" value="{{ $asOf->toDateString() }}">
                        <input type="hidden" name="slow_status" value="{{ $slowStatus }}">
                        <input type="search" name="slow_search" value="{{ $slowSearch }}" class="form-control form-control-sm" placeholder="Search item" aria-label="Search slow-moving items">
                        <button class="btn btn-sm btn-outline-primary" type="submit">Search</button>
                    </form>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('dashboard', $slowExportParams) }}"><i class="fa-solid fa-file-export me-1"></i>Export</a>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-sm report-table align-middle mb-0">
                    <thead><tr><th>Product</th><th class="text-end">In stock</th><th class="text-end">Sold (90d)</th><th>Last sale</th><th class="text-end">Days idle</th><th class="text-end">Value</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($slowReportItems as $product)
                            <tr>
                                <td class="report-product">{{ $product['name'] }}</td>
                                <td class="text-end">{{ number_format($product['stock']) }}</td>
                                <td class="text-end">{{ number_format($product['sold_90']) }}</td>
                                <td>{{ $product['last_sale_on'] ? \Illuminate\Support\Carbon::parse($product['last_sale_on'])->format('M d, Y') : 'Never sold' }}</td>
                                <td class="text-end report-number">{{ number_format($product['days_idle']) }}</td>
                                <td class="text-end">₱{{ number_format($product['value'], 2) }}</td>
                                <td><span class="slow-status-badge {{ $product['status'] }}">{{ str_replace('_', '-', ucfirst($product['status'])) }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="empty-state">No in-stock items match this status and search.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($slowReportItems->hasPages())<div class="mt-3">{{ $slowReportItems->onEachSide(1)->links() }}</div>@endif
        </section>
    @endif

    @if(auth()->user()?->role === 'admin')
        <section class="panel p-3 p-lg-4 mt-4"><div class="d-flex flex-wrap justify-content-between align-items-center gap-3"><div><h2 class="section-title mb-1"><i class="fa-solid fa-clipboard-check text-warning me-2"></i>Inventory Verification Queue</h2><p class="section-help mb-0">Records waiting for inventory staff to verify and deduct stock.</p></div><a href="{{ route('sales.pending') }}" class="btn btn-outline-warning btn-sm">Review {{ number_format($pendingVerificationCount) }} pending {{ \Illuminate\Support\Str::plural('record', $pendingVerificationCount) }}</a></div></section>
    @endif
</div>
@endsection
