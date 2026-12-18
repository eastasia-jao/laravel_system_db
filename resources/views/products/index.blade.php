@extends('layouts.app')

@section('content')

@php
    $usesWholesalePricing = $displayChannel === 'wholesale';
    $canViewConditionStock = in_array(auth()->user()?->role, ['admin', 'inventory_staff'], true);
@endphp

<style>
    .product-list-table {
        width: 100%;
        min-width: 0;
    }

    .product-list-scroll {
        max-height: 65vh;
        overflow-y: auto;
        overflow-x: auto;
        overscroll-behavior: contain;
        scrollbar-gutter: stable;
        -webkit-overflow-scrolling: touch;
    }

    .product-scroll-hint {
        display: none;
        align-items: center;
        gap: .45rem;
        margin-bottom: .65rem;
        color: #64748b;
        font-size: .75rem;
        font-weight: 600;
    }

    .product-list-table thead th {
        position: sticky;
        top: 0;
        z-index: 2;
        white-space: nowrap;
        letter-spacing: .04em;
        font-size: 10px !important;
        color: #64748b !important;
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
    }

    .product-list-table tbody td {
        padding-top: .85rem;
        padding-bottom: .85rem;
        border-color: #eef2f7;
    }

    .product-name-cell {
        min-width: 220px;
        font-weight: 600;
        color: #1e293b;
    }

    .product-price-cell {
        white-space: nowrap;
        font-weight: 600;
        color: #0f172a;
    }

    .product-stock-cell {
        white-space: nowrap;
        font-weight: 700;
        color: #0f766e;
    }

    .product-list-table tbody tr:hover {
        background-color: #f8fbff;
    }

    @media (max-width: 767.98px) {
        .product-scroll-hint { display: flex; }
        .product-list-scroll { width: 100%; touch-action: pan-x pan-y; }
        .product-list-table { width: max-content; min-width: 100%; }
        .product-list-table th,
        .product-list-table td { white-space: nowrap; }
        .product-list-table .product-name-cell { width: 260px; min-width: 260px; max-width: 260px; white-space: normal; }
    }
</style>
<style>
    .workspace-page { max-width: 1500px; }
    .workspace-card { border: 0; border-radius: 16px; box-shadow: 0 8px 24px rgba(15,23,42,.07); }
</style>
<div class="p-5 workspace-page">
    <div class="mb-4">
        <x-page-header eyebrow="Inventory workspace" title="Master Product Stock Sheets" description="Review inventory balances per physical store hub." icon="fa-boxes-stacked" />
        @if(in_array(auth()->user()?->role, ['admin', 'inventory_staff'], true) && $selectedHub?->is_head_office)
        <nav class="inventory-scope-tabs mt-3" aria-label="Inventory type">
            <a class="btn btn-primary" href="{{ route('products.index', ['hub_id' => $selectedHub->id]) }}"><i class="fa-solid fa-warehouse me-1"></i> Store Inventory</a>
            <a class="btn btn-outline-primary" href="{{ route('national-inventory.index', ['hub_id' => $selectedHub->id]) }}"><i class="fa-solid fa-earth-asia me-1"></i> National Inventory</a>
        </nav>
        @endif
        @can('manage-shared-catalog')
        @if($selectedHub?->is_head_office)
        <a class="btn btn-outline-success mt-3" href="{{ route('catalog.index', ['hub_id' => $selectedHub->id]) }}">Shared Product Catalog</a>
        @endif
        @endcan
        @if(in_array(auth()->user()?->role, ['admin', 'inventory_staff'], true))
        <a class="btn btn-outline-primary mt-3" href="{{ route('product-file-requests.index') }}">
            Review Stock Transfer Requests
        </a>
        @endif
    </div>

    <div class="card workspace-card p-3 mb-4 bg-white">
        <form method="GET" action="{{ route('products.index') }}" class="row g-3 align-items-end">
            <div class="col-md-3">
                @if(in_array(auth()->user()->role, ['admin', 'inventory_staff'], true))
                    <label for="storeHubSelect" class="form-label small fw-semibold">Store branch</label>
                    <select name="hub_id" id="storeHubSelect" class="form-select" onchange="this.form.submit()">
                        @foreach($productHubs as $hub)
                            <option value="{{ $hub->id }}" @selected($selectedHub?->id == $hub->id)>{{ $hub->name }}</option>
                        @endforeach
                    </select>
                @elseif($isSalesAssociate && $productHubs->count() > 1)
                    <label for="storeHubSelect" class="form-label small fw-semibold">Store branch</label>
                    <select name="hub_id" id="storeHubSelect" class="form-select" onchange="this.form.submit()">
                        @foreach($productHubs as $hub)
                            <option value="{{ $hub->id }}" @selected($selectedHub?->id == $hub->id)>{{ $hub->name }}</option>
                        @endforeach
                    </select>
                @else
                    <span class="d-block small text-muted mb-2">Your assigned branch</span>
                    <div class="fw-semibold py-2">{{ $selectedHub?->name ?? 'No branch assigned' }}</div>
                @endif
            </div>
            @if(auth()->user()?->role === 'sales_marketing_staff' && $displayChannelOptions->count() > 1)
            <div class="col-md-3">
                <label for="productChannel" class="form-label small fw-semibold">Sales channel</label>
                <select name="channel" id="productChannel" class="form-select" onchange="this.form.submit()">
                    @foreach($displayChannelOptions as $channelOption)
                        <option value="{{ $channelOption }}" @selected($displayChannel === $channelOption)>{{ \Illuminate\Support\Str::headline($channelOption) }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="{{ auth()->user()?->role === 'sales_marketing_staff' && $displayChannelOptions->count() > 1 ? 'col-md-3' : 'col-md-6' }}">
                <label for="productSearch" class="form-label small fw-semibold">Find a product</label>
                <input id="productSearch" type="search" name="search" class="form-control" placeholder="Name, Item ID, barcode or brand" value="{{ request('search') }}">
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary"><i class="fa-solid fa-search me-1"></i> Search</button>
                <a href="{{ route('products.index', ['hub_id' => $selectedHub?->id, 'channel' => $displayChannel]) }}" class="btn btn-outline-secondary">Clear</a>
            </div>
            <div class="col-12 mt-2 small text-muted">Use a barcode or Item ID, or combine keywords such as “brush 12”.</div>
        </form>
    </div>
    {{-- Product Table Wrapped in Bulk Action Form --}}
    <form action="{{ route('products.bulk-deactivate') }}" method="POST" id="bulkProductForm">
        @csrf

        <div class="card border-0 shadow-sm rounded-4 p-4 bg-white">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold text-dark mb-0">
                    <i class="fa-solid fa-warehouse me-2 text-muted"></i> 
                    {{ isset($selectedHub) && $selectedHub ? strtoupper($selectedHub->name) : (in_array(auth()->user()->role, ['admin', 'inventory_staff'], true) ? 'ALL STORES' : 'NO BRANCH ASSIGNED') }}
                </h5>
                
                @can('manage-inventory')
                <div class="d-flex flex-wrap justify-content-end align-items-center gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm shadow-sm fw-semibold px-3 py-2" id="unifiedActionBtn" onclick="handleUnifiedAction()">
                        <i class="fa-solid fa-square-check me-2" id="unifiedBtnIcon"></i> <span id="unifiedBtnLabel">Select Rows Mode</span>
                    </button>
                    <button type="button" class="btn btn-outline-success btn-sm shadow-sm fw-semibold px-3 py-2 d-none" id="bulkActivateBtn" onclick="confirmBulkActivate()" disabled>
                        <i class="fa-solid fa-toggle-on me-2"></i><span id="bulkActivateLabel">Activate Selected</span>
                    </button>
                    <button type="button" class="btn btn-outline-warning btn-sm shadow-sm fw-semibold px-3 py-2 d-none" id="bulkDeactivateBtn" onclick="confirmBulkDeactivate()" disabled>
                        <i class="fa-solid fa-toggle-off me-2"></i><span id="bulkDeactivateLabel">Deactivate Selected</span>
                    </button>
                    @can('full-access')
                    <button type="button" class="btn btn-danger btn-sm shadow-sm fw-semibold px-3 py-2 d-none" id="bulkDeleteBtn" onclick="confirmBulkDelete()" disabled>
                        <i class="fa-solid fa-trash-can me-2"></i><span id="bulkDeleteLabel">Delete Selected</span>
                    </button>
                    @endcan
                </div>
                @endcan
            </div>

            <div class="product-scroll-hint" aria-hidden="true">
                <i class="fa-solid fa-arrow-left-long"></i>
                <span>Swipe left to view all product details</span>
                <i class="fa-solid fa-arrow-right-long"></i>
            </div>
            <div class="table-responsive product-list-scroll" tabindex="0" role="region" aria-label="Scrollable product details. Swipe horizontally to view all columns.">
                <table class="table table-hover align-middle mb-0 product-list-table">
                    <thead class="table-light">
                        <tr class="small text-uppercase text-muted fw-bold" style="font-size: 11px;">
                            <th>Product</th>
                            <th>Item ID</th>
                            <th>Barcode</th>
                            <th>Brand</th>
                            <th>Retail Department</th>
                            <th>Unit</th>
                            <th class="text-end">{{ $usesWholesalePricing ? 'Wholesale Price' : 'Retail Price' }}</th>
                            @if($canViewConditionStock)
                                <th class="text-center">Good Items</th>
                                <th class="text-center">Damaged Items</th>
                                <th class="text-center">Total Physical Stock</th>
                            @endif
                            @if($displayChannel)<th class="text-center">{{ $displayChannelLabel }}</th>@endif
                            @if(!$canViewConditionStock && !$displayChannel)<th class="text-center">Allocated Stock</th>@endif
                            @can('manage-inventory')
                            <th class="text-end action-header-text" style="width: 9%;">Actions</th>
                            <th class="text-center select-col-header" style="display: none; width: 50px;">
                               <input type="checkbox" id="selectAllCheckbox" class="form-check-input" title="Select All">
                            </th>
                            @endcan
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($products as $product)
                            <tr>
                                <td class="product-name-cell">{{ $product->name }}</td>
                                <td class="text-nowrap">{{ $product->item_id }}</td>
                                <td class="text-nowrap">{{ $product->barcode ?? '-' }}</td>
                                <td>
                                    @php
                                        $brandData = json_decode($product->brand);
                                        $displayBrand = is_object($brandData) ? ($brandData->brand_name ?? $brandData->name ?? $product->brand) : $product->brand;
                                    @endphp
                                    {{ $displayBrand }}
                                </td>
                                <td>{{ $product->retail_department ?: '-' }}</td>
                                <td class="text-nowrap">{{ $product->unit_type ?? '-' }}</td>
                                <td class="text-end product-price-cell">&#8369;{{ number_format($usesWholesalePricing ? $product->wholesale_price : $product->sales_price, 2) }}</td>
                                @if($canViewConditionStock)
                                    <td class="text-center product-stock-cell">{{ number_format($product->stock ?? 0) }}</td>
                                    <td class="text-center fw-bold text-danger">{{ number_format($product->damaged_stock ?? 0) }}</td>
                                    <td class="text-center fw-bold product-total-physical-stock">{{ number_format(($product->stock ?? 0) + ($product->damaged_stock ?? 0)) }}</td>
                                @endif
                                @if($displayChannel)<td class="text-center product-stock-cell">{{ $product->allocated_available_stock ?? 0 }}</td>@endif
                                @if(!$canViewConditionStock && !$displayChannel)<td class="text-center product-stock-cell">0</td>@endif
                                
                                @can('manage-inventory')
                                <td class="text-end standard-actions-col">
                                    <div class="d-flex justify-content-end gap-2">
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editProductModal{{ $product->id }}">
                                            <i class="fa-solid fa-edit"></i>
                                        </button>
                                        <button type="button" class="btn btn-sm {{ $product->status == 'active' ? 'btn-outline-danger' : 'btn-outline-success' }}" title="Toggle Status" onclick="document.getElementById('toggle-form-{{ $product->id }}').submit();">
                                            <i class="fa-solid {{ $product->status == 'active' ? 'fa-toggle-on' : 'fa-toggle-off' }}"></i>
                                        </button>
                                        @can('full-access')
                                        <button type="button" class="btn btn-sm btn-danger shadow-sm" title="Delete Product" onclick="confirmSingleDelete({{ $product->id }})">
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                        @endcan
                                    </div>
                                </td>

                                @can('manage-inventory')
                                <td class="text-center select-col" style="display: none;">
                                   <input type="checkbox" name="product_ids[]" value="{{ $product->id }}" class="form-check-input product-checkbox" onchange="updateUnifiedButtonState()">
                                </td>
                                @endcan
                                @endcan
                            </tr>
                        @empty
                            <tr><td colspan="13" class="text-center py-5 text-muted">No products found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Pagination Links Container --}}
            <div class="mt-4 pt-3 border-top">
                <div class="w-100">
                    {{ $products->appends(request()->query())->links() }}
                </div>
            </div>
        </div>
    </form>
</div>

{{-- ISOLATED NON-NESTED FORMS FOR ROW ACTIONS --}}
@foreach($products as $product)
    <form id="toggle-form-{{ $product->id }}" action="{{ route('products.toggle', $product->id) }}" method="POST" class="d-none">
        @csrf @method('PATCH')
    </form>

    <form id="delete-form-{{ $product->id }}" action="{{ route('products.destroy', $product->id) }}" method="POST" class="d-none">
        @csrf @method('DELETE')
    </form>
@endforeach

{{-- EDIT PRODUCT MODALS (MOVED OUTSIDE OF ANY TABLES OR FORMS TO PREVENT INTERACTION LOCKS) --}}
@foreach($products as $product)
<div class="modal fade" id="editProductModal{{ $product->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form action="{{ route('products.update', $product->id) }}" method="POST" class="modal-content border-0 shadow-lg">
            @csrf @method('PUT')
            <div class="modal-header bg-white border-bottom p-4">
                <h5 class="modal-title fw-bold">Edit Product: {{ $product->name }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-white" style="max-height: 70vh; overflow-y: auto;">
                <div class="alert alert-info small">Item ID, name, description, barcode, brand and classification are shared across branches. Editing them updates the shared catalog. Prices apply only to this branch.</div>
                <div class="row g-4">
                    <div class="col-12">
                        
                        {{-- General Information --}}
                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-body">
                                <h6 class="text-primary fw-bold mb-3"><i class="fa-solid fa-circle-info me-2"></i>General Information</h6>
                                <div class="row g-3">
                                    <!-- Row 1: Item ID & Product Name -->
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Item ID</label>
                                        <input type="text" name="item_id" class="form-control" value="{{ $product->item_id }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Product Name</label>
                                        <input type="text" name="name" class="form-control" value="{{ $product->name }}">
                                    </div>

                                    <!-- Description (Full Width) -->
                                    <div class="col-12">
                                        <label class="small fw-bold text-muted">Description</label>
                                        <textarea name="description" class="form-control" rows="2">{{ $product->description }}</textarea>
                                    </div>

                                    <!-- Row 2: Barcode & Brand Name -->
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Barcode</label>
                                        <input type="text" name="barcode" class="form-control" value="{{ $product->barcode }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted">Brand Name</label>
                                        <select name="brand" class="form-select">
                                            <option value="">-- Select Brand --</option>
                                            @foreach($brands as $brand)
                                                @php $brandName = $brand->brand_name ?? $brand->name; @endphp
                                                <option value="{{ $brandName }}" {{ strcasecmp(trim($product->brand ?? ''), trim($brandName)) == 0 ? 'selected' : '' }}>
                                                    {{ $brandName }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <!-- Row 3: Retail Group & Retail Dept & Unit Type -->
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Retail Group</label>
                                        <select name="retail_group" class="form-select">
                                            <option value="">-- Select Group --</option>
                                            @foreach($groups as $group)
                                                <option value="{{ $group->name }}" {{ strcasecmp(trim($product->retail_group ?? ''), trim($group->name)) == 0 ? 'selected' : '' }}>
                                                    {{ $group->name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Retail Dept</label>
                                        <select name="retail_department" class="form-select">
                                            <option value="">-- Select Department --</option>
                                            @foreach($departments as $dept)
                                                <option value="{{ $dept->name }}" {{ strcasecmp(trim($product->retail_department ?? ''), trim($dept->name)) == 0 ? 'selected' : '' }}>
                                                    {{ $dept->name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Unit Type</label>
                                        <select name="unit_type" class="form-select">
                                            <option value="">-- Select Unit Type --</option>
                                            @foreach($unitTypes as $unitType)
                                                @php $code = $unitType->abbreviation; @endphp
                                                <option value="{{ $code }}" {{ (isset($product) && strcasecmp(trim($product->unit_type), trim($code)) == 0) ? 'selected' : '' }}>
                                                    {{ $code }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Pricing Details -->
                        <div class="card border-0 shadow-sm mt-3">
                            <div class="card-body">
                                <h6 class="text-primary fw-bold mb-3"><i class="fa-solid fa-tag me-2"></i>Pricing Details</h6>
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Cost Price</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light text-muted">₱</span>
                                            <input type="text" name="cost_price" value="{{ old('cost_price', $product->cost_price) }}" class="form-control">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Sales Price</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light text-muted">₱</span>
                                            <input type="text" name="sales_price" value="{{ old('sales_price', $product->sales_price) }}" class="form-control">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Wholesale</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light text-muted">₱</span>
                                            <input type="text" name="wholesale_price" value="{{ old('wholesale_price', $product->wholesale_price) }}" class="form-control">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Shopee</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light text-muted">₱</span>
                                            <input type="text" name="shopee_price" value="{{ old('shopee_price', $product->shopee_price) }}" class="form-control">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="small fw-bold text-muted">Lazada</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light text-muted">₱</span>
                                            <input type="text" name="lazada_price" value="{{ old('lazada_price', $product->lazada_price) }}" class="form-control">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
            <div class="modal-footer p-4">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Update Changes</button>
            </div>
        </form>
    </div>
</div>
@endforeach

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    let isSelectionMode = false;

    function confirmSingleDelete(productId) {
        Swal.fire({
            title: 'Confirm Deletion',
            text: 'Are you sure? This action cannot be undone.',
            icon: 'none',
            showCancelButton: true,
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-4 shadow-sm border p-4',
                title: 'fs-5 fw-bold text-dark',
                htmlContainer: 'text-muted small mb-4',
                actions: 'gap-2 w-100 justify-content-center m-0',
                confirmButton: 'btn btn-danger px-4 py-2 rounded-2 fw-semibold',
                cancelButton: 'btn btn-secondary px-4 py-2 rounded-2 fw-semibold'
            },
            confirmButtonText: 'Yes, Delete It',
            cancelButtonText: 'No, Keep It',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('delete-form-' + productId).submit();
            }
        });
    }

    function handleUnifiedAction() {
        isSelectionMode = !isSelectionMode;
        
        const standardCols = document.querySelectorAll('.standard-actions-col');
        const selectCols = document.querySelectorAll('.select-col');
        const actionHeaderText = document.querySelector('.action-header-text');
        const selectColHeader = document.querySelector('.select-col-header');
        const btn = document.getElementById('unifiedActionBtn');
        const btnIcon = document.getElementById('unifiedBtnIcon');
        const btnLabel = document.getElementById('unifiedBtnLabel');
        const bulkActivateBtn = document.getElementById('bulkActivateBtn');
        const bulkDeactivateBtn = document.getElementById('bulkDeactivateBtn');
        const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');

        standardCols.forEach(col => col.style.display = isSelectionMode ? 'none' : '');
        selectCols.forEach(col => col.style.display = isSelectionMode ? '' : 'none');

        if (isSelectionMode) {
            if (actionHeaderText) actionHeaderText.style.display = 'none';
            if (selectColHeader) selectColHeader.style.display = '';
            btn.className = 'btn btn-outline-secondary btn-sm shadow-sm fw-semibold px-3 py-2';
            btnIcon.className = 'fa-solid fa-square-xmark me-2';
            btnLabel.textContent = 'Exit Selection Mode';
            bulkActivateBtn?.classList.remove('d-none');
            bulkDeactivateBtn?.classList.remove('d-none');
            bulkDeleteBtn?.classList.remove('d-none');
        } else {
            if (actionHeaderText) actionHeaderText.style.display = '';
            if (selectColHeader) selectColHeader.style.display = 'none';
            btn.className = 'btn btn-outline-secondary btn-sm shadow-sm fw-semibold px-3 py-2';
            btnIcon.className = 'fa-solid fa-square-check me-2';
            btnLabel.textContent = 'Select Rows Mode';
            bulkActivateBtn?.classList.add('d-none');
            bulkDeactivateBtn?.classList.add('d-none');
            bulkDeleteBtn?.classList.add('d-none');
            
            document.querySelectorAll('.product-checkbox, #selectAllCheckbox').forEach(cb => cb.checked = false);
        }

        updateUnifiedButtonState();
    }

    function updateUnifiedButtonState() {
        if (!isSelectionMode) return;

        const checkedCount = document.querySelectorAll('.product-checkbox:checked').length;
        const bulkActivateBtn = document.getElementById('bulkActivateBtn');
        const bulkActivateLabel = document.getElementById('bulkActivateLabel');
        const bulkDeactivateBtn = document.getElementById('bulkDeactivateBtn');
        const bulkDeactivateLabel = document.getElementById('bulkDeactivateLabel');
        const bulkDeleteBtn = document.getElementById('bulkDeleteBtn');
        const bulkDeleteLabel = document.getElementById('bulkDeleteLabel');

        if (bulkActivateBtn) bulkActivateBtn.disabled = checkedCount === 0;
        if (bulkActivateLabel) bulkActivateLabel.textContent = checkedCount > 0 ? 'Activate Selected (' + checkedCount + ')' : 'Activate Selected';
        if (bulkDeactivateBtn) bulkDeactivateBtn.disabled = checkedCount === 0;
        if (bulkDeactivateLabel) bulkDeactivateLabel.textContent = checkedCount > 0 ? 'Deactivate Selected (' + checkedCount + ')' : 'Deactivate Selected';
        if (bulkDeleteBtn) bulkDeleteBtn.disabled = checkedCount === 0;
        if (bulkDeleteLabel) bulkDeleteLabel.textContent = checkedCount > 0 ? 'Delete Selected (' + checkedCount + ')' : 'Delete Selected';
    }

    function submitBulkSelection(action) {
        const form = document.getElementById('bulkProductForm');
        form.action = action;
        form.submit();
    }

    function confirmBulkActivate() {
        const checkedCount = document.querySelectorAll('.product-checkbox:checked').length;
        if (checkedCount === 0) return;

        Swal.fire({
            title: 'Activate selected products?',
            text: checkedCount + ' selected product item(s) will be marked active and available to the applicable inventory workflows.',
            icon: 'question',
            showCancelButton: true,
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-4 shadow-sm border p-4',
                title: 'fs-5 fw-bold text-dark',
                htmlContainer: 'text-muted small mb-4',
                actions: 'gap-2 w-100 justify-content-center m-0',
                confirmButton: 'btn btn-success px-4 py-2 rounded-2 fw-semibold',
                cancelButton: 'btn btn-secondary px-4 py-2 rounded-2 fw-semibold'
            },
            confirmButtonText: 'Yes, Activate',
            cancelButtonText: 'Cancel',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) submitBulkSelection(@json(route('products.bulk-activate')));
        });
    }

    function confirmBulkDeactivate() {
        const checkedCount = document.querySelectorAll('.product-checkbox:checked').length;
        if (checkedCount === 0) return;

        Swal.fire({
            title: 'Deactivate selected products?',
            text: checkedCount + ' selected product item(s) will be marked inactive. You can reactivate them later using the row toggle.',
            icon: 'warning',
            showCancelButton: true,
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-4 shadow-sm border p-4',
                title: 'fs-5 fw-bold text-dark',
                htmlContainer: 'text-muted small mb-4',
                actions: 'gap-2 w-100 justify-content-center m-0',
                confirmButton: 'btn btn-warning px-4 py-2 rounded-2 fw-semibold',
                cancelButton: 'btn btn-secondary px-4 py-2 rounded-2 fw-semibold'
            },
            confirmButtonText: 'Yes, Deactivate',
            cancelButtonText: 'Cancel',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) submitBulkSelection(@json(route('products.bulk-deactivate')));
        });
    }

    function confirmBulkDelete() {
        const checkedCount = document.querySelectorAll('.product-checkbox:checked').length;
        if (checkedCount === 0) return;

        Swal.fire({
            title: 'Confirm Deletion',
            text: 'Are you sure you want to delete ' + checkedCount + ' selected item(s)? This cannot be undone.',
            icon: 'none',
            showCancelButton: true,
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-4 shadow-sm border p-4',
                title: 'fs-5 fw-bold text-dark',
                htmlContainer: 'text-muted small mb-4',
                actions: 'gap-2 w-100 justify-content-center m-0',
                confirmButton: 'btn btn-danger px-4 py-2 rounded-2 fw-semibold',
                cancelButton: 'btn btn-secondary px-4 py-2 rounded-2 fw-semibold'
            },
            confirmButtonText: 'Yes, Delete It',
            cancelButtonText: 'No, Keep It',
            reverseButtons: true
        }).then((result) => {
            if (result.isConfirmed) submitBulkSelection(@json(route('products.bulk-destroy')));
        });
    }

    document.getElementById('selectAllCheckbox')?.addEventListener('change', function() {
        let checkboxes = document.querySelectorAll('.product-checkbox');
        checkboxes.forEach(cb => cb.checked = this.checked);
        updateUnifiedButtonState();
    });

    document.addEventListener('hidden.bs.modal', function () {
        document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
        document.body.classList.remove('modal-open');
        document.body.style.overflow = '';
        document.body.style.paddingRight = '';
    });
</script>

@endsection
