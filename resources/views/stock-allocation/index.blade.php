@extends('layouts.app')

@section('content')
<style>
    .workspace-page { max-width: 1500px; }
    .workspace-card { border: 0; border-radius: 18px; box-shadow: 0 8px 24px rgba(15,23,42,.07); }
    .allocation-stat { border: 0; border-radius: 16px; box-shadow: 0 7px 20px rgba(15,23,42,.06); }
    .allocation-stat .stat-icon { width: 40px; height: 40px; display: inline-flex; align-items: center; justify-content: center; border-radius: 12px; background: #eff6ff; color: #2563eb; }
    .allocation-table thead th { background: #f8fafc; color: #475569; font-size: .7rem; line-height: 1.25; letter-spacing: .04em; white-space: normal; overflow-wrap: anywhere; }
    .allocation-table tbody td { border-color: #eef2f7; }
    .allocation-table tbody tr:hover { background: #f8fbff; }
    .allocation-table { min-width: 1280px; table-layout: fixed; }
    .allocation-table .product-column { width: 28%; }
    .allocation-table .physical-column { width: 12%; }
    .allocation-table .channel-column { width: 9.5%; }
    .allocation-table .remaining-column { width: 12%; }
    .allocation-table .product-cell { width: 28%; min-width: 280px; }
    .allocation-table .physical-cell { width: 12%; text-align: center; }
    .allocation-table .physical-cell small { display: block; margin-top: .2rem; font-size: .68rem; font-weight: 500; }
    .allocation-table .channel-cell { position: relative; width: 9.5%; padding: .55rem .45rem 1.45rem; text-align: center; }
    .allocation-table .channel-input { width: 100%; min-width: 0; border-radius: 9px; text-align: center; }
    .allocation-table .channel-input:focus { border-color: #2563eb; box-shadow: 0 0 0 .18rem rgba(37,99,235,.12); }
    .allocation-table .channel-input.allocation-error { border-color: #dc3545; background: #fff5f5; box-shadow: 0 0 0 .18rem rgba(220,53,69,.12); }
    .allocation-table .sold-count { position: absolute; right: .45rem; bottom: .28rem; left: .45rem; display: flex; align-items: center; justify-content: center; min-height: 1rem; color: #64748b; font-size: .7rem; line-height: 1; white-space: nowrap; }
    .allocation-table .sold-count::before { content: ''; width: .32rem; height: .32rem; margin-right: .3rem; border-radius: 50%; background: #94a3b8; }
    .allocation-table .remaining-cell { width: 12%; background: #f0fdf4; color: #15803d; text-align: center !important; vertical-align: middle !important; }
    .allocation-table thead th:not(:first-child) { text-align: center; vertical-align: middle; }
    .allocation-table tbody td { height: 70px; vertical-align: middle; }
    .allocation-table .product-cell small { display: block; margin-top: .2rem; color: #64748b; }
    .allocation-import-loading { position: fixed; inset: 0; z-index: 1080; display: grid; place-items: center; background: rgba(15,23,42,.58); backdrop-filter: blur(4px); }
    .allocation-import-loading[hidden] { display: none; }
    .allocation-import-loading-card { width: min(440px, calc(100vw - 2rem)); padding: 1.5rem; border: 1px solid rgba(255,255,255,.35); border-radius: 18px; background: #fff; box-shadow: 0 24px 70px rgba(15,23,42,.28); text-align: center; }
    .allocation-import-spinner { width: 54px; height: 54px; margin: 0 auto 1rem; border: 5px solid #dbeafe; border-top-color: #2563eb; border-radius: 50%; animation: allocationImportSpin .8s linear infinite; }
    .allocation-import-progress { height: 8px; overflow: hidden; border-radius: 999px; background: #e2e8f0; }
    .allocation-import-progress::after { content: ''; display: block; width: 42%; height: 100%; border-radius: inherit; background: linear-gradient(90deg,#60a5fa,#2563eb,#60a5fa); background-size: 200% 100%; animation: allocationImportProgress 1.1s ease-in-out infinite; }
    @keyframes allocationImportSpin { to { transform: rotate(360deg); } }
    @keyframes allocationImportProgress { 0% { transform: translateX(-110%); background-position: 100% 0; } 100% { transform: translateX(250%); background-position: 0 0; } }
</style>
@php($canEditAllocations = auth()->user()->can('manage-inventory') && $hub)
@php($returnToQueue = request('return_to') === 'verification-queue')
@php($returnHubId = request('return_hub_id') ?: $hub?->id)
<div class="p-5 workspace-page">
    <x-page-header class="mb-4" eyebrow="Inventory control center" title="Sales Stock Allocation" description="Distribute good stock across sales channels. Damaged stock is tracked separately and cannot be allocated for sale." icon="fa-layer-group">
        @if($canEditAllocations)
            <x-slot:actions>
                @if($returnToQueue && $returnHubId)
                    <a href="{{ route('hub.sales.pending', ['hubId' => $returnHubId]) }}" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-2"></i>Back to verification queue</a>
                @endif
                <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#allocationImportModal"><i class="fa-solid fa-file-excel me-2"></i>Import Excel</button>
                <form id="allocation-export-form" method="POST" action="{{ route('stock-allocation.export') }}" class="d-inline">
                    @csrf
                    <input type="hidden" name="hub_id" value="{{ $hub->id }}">
                    @if(request('search'))<input type="hidden" name="search" value="{{ request('search') }}">@endif
                    <div id="allocation-selected-export-ids"></div>
                    <input type="hidden" name="export_scope" value="all" id="allocation-export-scope">
                    <button type="submit" class="btn btn-outline-primary" data-allocation-export-scope="all"><i class="fa-solid fa-file-export me-2"></i>Export All</button>
                    <button type="submit" class="btn btn-outline-primary" data-allocation-export-scope="selected" id="allocation-export-selected" disabled><i class="fa-solid fa-file-export me-2"></i>Export Selected</button>
                </form>
                <button form="allocation-form" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-2"></i>Save Allocations</button>
            </x-slot:actions>
        @endif
    </x-page-header>
    @if(auth()->user()->can('manage-inventory') && ! $hub)
        <div class="alert alert-info">Select a store hub before editing allocations.</div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3"><div class="card allocation-stat h-100 p-3"><div class="d-flex align-items-center gap-3"><span class="stat-icon"><i class="fa-solid fa-boxes-stacked"></i></span><div><div class="small text-muted">Products shown</div><div class="fs-5 fw-bold">{{ number_format($products->total()) }}</div></div></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card allocation-stat h-100 p-3"><div class="d-flex align-items-center gap-3"><span class="stat-icon"><i class="fa-solid fa-store"></i></span><div><div class="small text-muted">Store scope</div><div class="fs-6 fw-bold">{{ $hub?->name ?? 'All stores' }}</div></div></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card allocation-stat h-100 p-3"><div class="d-flex align-items-center gap-3"><span class="stat-icon"><i class="fa-solid fa-arrows-up-down"></i></span><div><div class="small text-muted">Allocation mode</div><div class="fs-6 fw-bold">{{ $canEditAllocations ? 'Editable' : 'View only' }}</div></div></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card allocation-stat h-100 p-3"><div class="d-flex align-items-center gap-3"><span class="stat-icon"><i class="fa-solid {{ $hasSoldDateRange ? 'fa-calendar-check' : 'fa-circle-info' }}"></i></span><div><div class="small text-muted">{{ $hasSoldDateRange ? 'Sold-items range' : 'Page' }}</div><div class="fs-6 fw-bold">{{ $hasSoldDateRange ? $soldFrom.' to '.$soldTo : $products->currentPage().' / '.max(1, $products->lastPage()) }}</div></div></div></div></div>
    </div>

    <div class="card workspace-card p-3 mb-4">
        <form id="allocation-filter-form" method="GET" action="{{ route('stock-allocation.index') }}" class="row g-3 align-items-end">
            @if($allocationHubs->count() > 1)
                <div class="col-md-3">
                    <label class="small text-muted fw-bold"><i class="fa-solid fa-store me-1"></i>STORE HUB</label>
                    <select name="hub_id" class="form-select" onchange="this.form.submit()">
                        <option value="">All stores</option>
                        @foreach($allocationHubs as $storeHub)
                            <option value="{{ $storeHub->id }}" @selected($hub?->id === $storeHub->id)>{{ strtoupper($storeHub->name) }}</option>
                        @endforeach
                    </select>
                </div>
            @elseif($hub)
                <input type="hidden" name="hub_id" value="{{ $hub->id }}">
            @endif
            <div class="col-md-3">
                <label class="small text-muted fw-bold"><i class="fa-solid fa-magnifying-glass me-1"></i>SEARCH PRODUCTS</label>
                <input name="search" value="{{ request('search') }}" class="form-control" placeholder="Product name, item ID, or barcode">
            </div>
            <div class="col-md-2">
                <label class="small text-muted fw-bold"><i class="fa-solid fa-calendar-day me-1"></i>SOLD FROM</label>
                <input type="date" name="sold_from" value="{{ $soldFrom }}" class="form-control">
            </div>
            <div class="col-md-2">
                <label class="small text-muted fw-bold"><i class="fa-solid fa-calendar-day me-1"></i>SOLD TO</label>
                <input type="date" name="sold_to" value="{{ $soldTo }}" class="form-control">
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i>Apply Filters</button>
            </div>
        </form>
        <p class="small text-muted mb-0 mt-3"><i class="fa-solid fa-circle-info me-1"></i>When both sold dates are selected, this Head Office view shows only product items sold during that date range.</p>
    </div>

    <form id="allocation-form" method="POST" action="{{ route('stock-allocation.update') }}">
        @csrf
        <input type="hidden" name="hub_id" value="{{ $hub?->id ?? request('hub_id') }}">
        @if(request('product_id'))
            <input type="hidden" name="product_id" value="{{ request('product_id') }}">
        @endif
        @if(request('search'))
            <input type="hidden" name="search" value="{{ request('search') }}">
        @endif
        @if($soldFrom)
            <input type="hidden" name="sold_from" value="{{ $soldFrom }}">
        @endif
        @if($soldTo)
            <input type="hidden" name="sold_to" value="{{ $soldTo }}">
        @endif
        @if($returnToQueue)
            <input type="hidden" name="return_to" value="verification-queue">
            <input type="hidden" name="return_hub_id" value="{{ $returnHubId }}">
        @endif
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 allocation-table">
                    <colgroup>
                        <col style="width:44px">
                        <col class="product-column">
                        <col class="physical-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="channel-column">
                        <col class="remaining-column">
                    </colgroup>
                    <thead class="small text-uppercase">
                        <tr>
                            <th class="text-center"><input type="checkbox" id="allocation-select-all" class="form-check-input" aria-label="Select all shown items"></th>
                            <th>Product</th>
                            <th>Total Physical Stocks</th>
                            <th>Online</th>
                            <th>Wholesale</th>
                            <th>Shopee</th>
                            <th>Lazada</th>
                            <th>TikTok</th>
                            <th>Online Store</th>
                            <th>Walk-In Sold</th>
                            <th class="remaining-heading">Total Allocated Remaining</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($products as $product)
                        <tr>
                            <td class="text-center">
                                <input type="checkbox" class="form-check-input allocation-row-checkbox" name="allocation_selected_ids[]" value="{{ $product->id }}" aria-label="Select {{ $product->name }}">
                            </td>
                            <td class="product-cell">
                                <div class="fw-semibold">{{ $product->name }}</div>
                                <small class="text-muted">{{ $product->item_id }}{{ $product->barcode ? ' · '.$product->barcode : '' }}</small>
                            </td>
                            <td class="physical-cell fw-semibold" data-allocatable-stock="{{ $product->starting_inventory }}">
                                <span class="total-physical-stock">{{ $product->physical_stock_total }}</span>
                            </td>
                            @foreach(['online', 'wholesale', 'shopee', 'lazada', 'tiktok', 'online_store'] as $channel)
                                <td class="channel-cell">
                                    @if($canEditAllocations)
                                        <input type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="{{ $product->starting_inventory }}" class="form-control form-control-sm channel-input"
                                            name="allocations[{{ $product->id }}][{{ $channel }}]"
                                            value="{{ $product->allocation_values[$channel] }}">
                                    @else
                                        <span>{{ in_array($channel, $assignedChannels, true) ? $product->remaining_values[$channel] : '—' }}</span>
                                    @endif
                                    @if($product->sold_values->get($channel, 0) > 0)
                                        <small class="sold-count">Sold: {{ $product->sold_values[$channel] }}</small>
                                    @endif
                                </td>
                            @endforeach
                            <td class="channel-cell">
                                <span>{{ $product->sold_values->get('walk_in', 0) }}</span>
                                @if($product->sold_values->get('walk_in', 0) > 0)
                                    <small class="sold-count">Sold via walk-in</small>
                                @endif
                            </td>
                            <td class="fw-bold remaining-cell">
                                {{ $product->remaining_values->sum() }}
                                @if($product->remaining_values->sum() > $product->starting_inventory)
                                    <small class="d-block text-danger fw-semibold">Reduce by {{ $product->remaining_values->sum() - $product->starting_inventory }}</small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="11" class="text-center text-muted py-5">No products found.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-3 allocation-pagination">{{ $products->links() }}</div>
        </div>
    </form>
</div>

<div class="modal fade" id="allocationImportModal" tabindex="-1" aria-labelledby="allocationImportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="allocationImportForm" method="POST" action="{{ route('stock-allocation.import') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="hub_id" value="{{ $hub?->id }}">
                <div class="modal-header">
                    <h5 class="modal-title" id="allocationImportModalLabel">Import Stock Allocations</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted mb-3">Upload an exported allocation worksheet or an Excel file with matching <strong>ITEM ID</strong> values.</p>
                    <label class="form-label fw-bold" for="allocationImportFile">Excel Worksheet</label>
                    <input id="allocationImportFile" type="file" name="file" class="form-control" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    <div class="form-text">Required columns: ITEM ID, Total Physical Stocks, Online, Wholesale, Shopee, Lazada, Tiktok, Online Store.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-upload me-1"></i>Upload for Review</button>
                </div>
            </form>
        </div>
    </div>
</div>

@if(is_array($allocationImportReview))
<div class="modal fade" id="allocationReviewModal" tabindex="-1" aria-labelledby="allocationReviewModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="allocationReviewModalLabel">Review Imported Allocations</h5>
                    <div class="small text-muted">{{ $allocationImportReview['matched_count'] ?? count($allocationImportReview['rows']) }} item(s) matched · {{ $allocationImportReview['skipped_count'] ?? 0 }} zero-stock item(s) skipped. Confirm before any allocation is changed.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th>ITEM ID</th><th>Product</th><th>Worksheet Stock</th><th>Current Stock</th>
                                <th>Online</th><th>Wholesale</th><th>Shopee</th><th>Lazada</th><th>Tiktok</th><th>Online Store</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach($allocationImportReview['rows'] as $row)
                            @php($total = array_sum($row['allocations']))
                            <tr>
                                <td>{{ $row['item_id'] }}</td>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['worksheet_physical_stock'] }}</td>
                                <td>{{ $row['physical_stock'] }}</td>
                                @foreach(['online','wholesale','shopee','lazada','tiktok','online_store'] as $channel)
                                    <td>{{ $row['allocations'][$channel] }}</td>
                                @endforeach
                                <td>
                                    @if($row['skipped'] ?? false)
                                        <span class="badge text-bg-secondary">Skipped — zero stock</span>
                                    @elseif($row['overstock'])
                                        <span class="badge text-bg-danger">Exceeds stock by {{ $total - $row['physical_stock'] }}</span>
                                    @elseif($row['physical_stock_changed'])
                                        <span class="badge text-bg-warning">Physical stock changed</span>
                                    @else
                                        <span class="badge text-bg-success">Ready</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <form method="POST" action="{{ route('stock-allocation.import.cancel') }}">
                    @csrf
                    <input type="hidden" name="hub_id" value="{{ $allocationImportReview['hub_id'] }}">
                    @if(request('search'))<input type="hidden" name="search" value="{{ request('search') }}">@endif
                    <button type="submit" class="btn btn-outline-secondary">Cancel Import</button>
                </form>
                <form id="allocationImportConfirmForm" method="POST" action="{{ route('stock-allocation.import.confirm') }}">
                    @csrf
                    <input type="hidden" name="hub_id" value="{{ $allocationImportReview['hub_id'] }}">
                    <button type="submit" class="btn btn-primary" @disabled($allocationImportReview['has_errors'])><i class="fa-solid fa-check me-1"></i>Apply Allocations</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endif

<div id="allocationImportLoading" class="allocation-import-loading" hidden role="status" aria-live="polite" aria-label="Processing allocation import">
    <div class="allocation-import-loading-card">
        <div class="allocation-import-spinner" aria-hidden="true"></div>
        <h5 class="fw-bold mb-2">Processing Excel import</h5>
        <p class="text-muted mb-3" id="allocationImportLoadingText">Opening the worksheet...</p>
        <div class="allocation-import-progress" aria-hidden="true"></div>
    </div>
</div>

<script>
    const allocationImportLoading = document.getElementById('allocationImportLoading');
    const allocationImportLoadingText = document.getElementById('allocationImportLoadingText');
    let allocationImportStageTimer = null;
    const showAllocationImportLoading = (action) => {
        if (!allocationImportLoading) return;
        allocationImportLoading.hidden = false;
        const stages = action === 'confirm'
            ? ['Validating reviewed allocations...', 'Applying channel stock...', 'Saving allocation changes...']
            : ['Opening the Excel worksheet...', 'Matching ITEM IDs...', 'Validating stock and allocations...', 'Preparing review...'];
        let stage = 0;
        if (allocationImportLoadingText) allocationImportLoadingText.textContent = stages[0];
        clearInterval(allocationImportStageTimer);
        allocationImportStageTimer = setInterval(() => {
            stage = Math.min(stage + 1, stages.length - 1);
            if (allocationImportLoadingText) allocationImportLoadingText.textContent = stages[stage];
        }, 900);
    };
    document.getElementById('allocationImportForm')?.addEventListener('submit', function () {
        showAllocationImportLoading('import');
    });
    document.getElementById('allocationImportConfirmForm')?.addEventListener('submit', function () {
        showAllocationImportLoading('confirm');
    });
    const allocationSelectedIds = new Set(@json(array_map('strval', $selectedAllocationIds ?? [])));
    const allocationSelectAll = document.getElementById('allocation-select-all');
    const allocationRowCheckboxes = [...document.querySelectorAll('.allocation-row-checkbox')];
    allocationRowCheckboxes.forEach((checkbox) => {
        checkbox.checked = allocationSelectedIds.has(String(checkbox.value));
        checkbox.addEventListener('change', () => {
            if (checkbox.checked) {
                allocationSelectedIds.add(String(checkbox.value));
            } else {
                allocationSelectedIds.delete(String(checkbox.value));
            }
            allocationSelectAll.checked = allocationRowCheckboxes.length > 0
                && allocationRowCheckboxes.every((item) => item.checked);
            allocationSelectAll.indeterminate = !allocationSelectAll.checked
                && allocationRowCheckboxes.some((item) => item.checked);
            syncAllocationExportIds();
        });
    });
    allocationSelectAll?.addEventListener('change', function () {
        allocationRowCheckboxes.forEach((checkbox) => {
            checkbox.checked = allocationSelectAll.checked;
            if (checkbox.checked) {
                allocationSelectedIds.add(String(checkbox.value));
            } else {
                allocationSelectedIds.delete(String(checkbox.value));
            }
        });
        syncAllocationExportIds();
    });
    allocationSelectAll.checked = allocationRowCheckboxes.length > 0
        && allocationRowCheckboxes.every((item) => item.checked);
    allocationSelectAll.indeterminate = !allocationSelectAll.checked
        && allocationRowCheckboxes.some((item) => item.checked);
    function syncAllocationExportIds() {
        const container = document.getElementById('allocation-selected-export-ids');
        if (!container) return;
        container.replaceChildren();
        const filterForm = document.getElementById('allocation-filter-form');
        if (filterForm) {
            filterForm.querySelectorAll('input[data-allocation-selection]').forEach((input) => input.remove());
            allocationSelectedIds.forEach((selectedId) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'selected_ids[]';
                input.value = selectedId;
                input.dataset.allocationSelection = '1';
                filterForm.appendChild(input);
            });
        }
        document.querySelectorAll('.allocation-pagination a.page-link').forEach((link) => {
            const url = new URL(link.href, window.location.href);
            url.searchParams.delete('selected_ids[]');
            allocationSelectedIds.forEach((selectedId) => url.searchParams.append('selected_ids[]', selectedId));
            link.href = url.toString();
        });
        const selectedButton = document.getElementById('allocation-export-selected');
        if (selectedButton) {
            selectedButton.disabled = allocationSelectedIds.size === 0;
            selectedButton.innerHTML = `<i class="fa-solid fa-file-export me-2"></i>Export Selected${allocationSelectedIds.size ? ` (${allocationSelectedIds.size})` : ''}`;
        }
        allocationSelectedIds.forEach((selectedId) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'selected_ids[]';
            input.value = selectedId;
            container.appendChild(input);
        });
    }
    syncAllocationExportIds();

    document.querySelectorAll('[data-allocation-export-scope]').forEach((button) => {
        button.addEventListener('click', function () {
            const scopeInput = document.getElementById('allocation-export-scope');
            if (scopeInput) {
                scopeInput.value = button.dataset.allocationExportScope;
            }
        });
    });

    window.addEventListener('DOMContentLoaded', function () {
        if (allocationImportLoading) {
            allocationImportLoading.hidden = true;
        }
        clearInterval(allocationImportStageTimer);
        const reviewModalElement = document.getElementById('allocationReviewModal');
        if (reviewModalElement && window.bootstrap?.Modal) {
            bootstrap.Modal.getOrCreateInstance(reviewModalElement, {
                backdrop: 'static',
                keyboard: false,
            }).show();
        }
    });

    document.querySelectorAll('.channel-input').forEach((input) => {
        input.addEventListener('input', function () {
            const digitsOnly = this.value.replace(/[^\d]/g, '');
            this.value = digitsOnly === '' ? '' : String(Number.parseInt(digitsOnly, 10));
            this.classList.remove('allocation-error');
        });
    });

    document.getElementById('allocation-form')?.addEventListener('submit', function (event) {
        const form = event.currentTarget;
        const rows = form.querySelectorAll('tbody tr');
        let invalidInput = null;
        let invalidMessage = '';

        form.querySelectorAll('.allocation-error').forEach((input) => input.classList.remove('allocation-error'));

        rows.forEach((row) => {
            if (invalidInput) return;

            const inputs = [...row.querySelectorAll('.channel-input')];
            if (!inputs.length) return;

            const startingInventory = Number(row.querySelector('.physical-cell')?.dataset.allocatableStock || 0);
            let allocated = 0;
            let exceedingInput = null;
            for (const input of inputs) {
                allocated += Math.max(0, Number.parseInt(input.value || '0', 10) || 0);
                if (allocated > startingInventory) {
                    exceedingInput = input;
                    break;
                }
            }

            if (exceedingInput) {
                invalidInput = exceedingInput;
                invalidInput.classList.add('allocation-error');
                const productName = row.querySelector('.product-cell .fw-semibold')?.textContent.trim() || 'this product';
                invalidMessage = `${productName} exceeds its available stock of ${startingInventory} units. Review the highlighted quantity.`;
            }
        });

        if (!invalidInput) return;

        event.preventDefault();
        invalidInput.focus({ preventScroll: true });
        invalidInput.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });

        if (window.AppAlert?.show) {
            AppAlert.show(invalidMessage, 'error', {
                title: 'Allocation exceeds available stock',
                buttonLabel: 'Review quantity',
            });
        } else {
            window.alert(invalidMessage);
        }
    });
</script>
@endsection
