@extends('layouts.app')

@section('content')
<style>
    .marketing-dashboard { color:#17345d; }
    .marketing-dashboard .panel { border:1px solid #e2e8f0; border-radius:16px; background:#fff; box-shadow:0 8px 24px rgba(15,23,42,.04); }
    .marketing-dashboard .summary-grid { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:.85rem; }
    .marketing-dashboard .summary-card { min-width:0; padding:1rem; }
    .marketing-dashboard .eyebrow { color:#64748b; font-size:.66rem; font-weight:800; letter-spacing:.05em; text-transform:uppercase; }
    .marketing-dashboard .number { margin-top:.25rem; font-size:1.65rem; font-weight:850; font-variant-numeric:tabular-nums; }
    .marketing-dashboard .summary-icon { display:grid; width:2.4rem; height:2.4rem; place-items:center; border-radius:12px; color:var(--card-color); background:color-mix(in srgb,var(--card-color) 12%,white); }
    .marketing-dashboard .health-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.8rem; }
    .marketing-dashboard .health-tile { padding:1rem; border:1px solid var(--tile-border); border-left:4px solid var(--tile-color); border-radius:13px; color:inherit; background:var(--tile-bg); text-decoration:none; }
    .marketing-dashboard .section-title { margin:0; font-size:1rem; font-weight:800; }
    .marketing-dashboard .section-help { color:#64748b; font-size:.75rem; }
    .marketing-dashboard .chart-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; }
    .marketing-dashboard .chart-card { position:relative; min-height:330px; padding:1rem; }
    .marketing-dashboard .chart-wrap { position:relative; height:260px; }
    .marketing-dashboard .skeleton { position:absolute; inset:3.5rem 1rem 1rem; border-radius:12px; background:linear-gradient(90deg,#f1f5f9 25%,#e2e8f0 37%,#f1f5f9 63%); background-size:400% 100%; animation:marketingSkeleton 1.3s ease infinite; }
    .marketing-dashboard .chart-ready .skeleton { display:none; }
    @keyframes marketingSkeleton { 0%{background-position:100% 0}100%{background-position:0 0} }
    .marketing-dashboard .record-layout { display:grid; grid-template-columns:minmax(0,1fr) 320px; gap:1rem; align-items:start; }
    .marketing-dashboard .product-avatar { display:grid; width:42px; height:42px; place-items:center; border-radius:11px; color:#64748b; background:#f1f5f9; }
    .marketing-dashboard .status-badge { display:inline-flex; margin:.1rem; padding:.22rem .55rem; border-radius:999px; font-size:.65rem; font-weight:800; }
    .marketing-dashboard .status-out_of_stock { color:#991b1b;background:#fee2e2}.marketing-dashboard .status-critical{color:#be123c;background:#ffe4e6}.marketing-dashboard .status-low{color:#854d0e;background:#fef3c7}.marketing-dashboard .status-healthy{color:#166534;background:#dcfce7}.marketing-dashboard .status-active{color:#1d4ed8;background:#dbeafe}.marketing-dashboard .status-inactive{color:#475569;background:#e2e8f0}
    .marketing-dashboard .data-table { min-width:900px; }
    .marketing-dashboard .data-table th { color:#52627a; background:#f8fafc; font-size:.68rem; font-weight:800; text-transform:uppercase; white-space:nowrap; }
    .marketing-dashboard .data-table td { color:#334155; font-size:.76rem; vertical-align:middle; }
    .marketing-dashboard .empty-state { padding:2.5rem 1rem!important; color:#64748b; text-align:center; }
    .marketing-dashboard .attention-list { margin:0; padding:0; list-style:none; }
    .marketing-dashboard .attention-list li { display:flex; justify-content:space-between; gap:.6rem; padding:.6rem 0; border-bottom:1px solid #eef2f7; font-size:.73rem; }
    @media(max-width:1199.98px){.marketing-dashboard .summary-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.marketing-dashboard .record-layout{grid-template-columns:1fr}}
    @media(max-width:767.98px){.marketing-dashboard .summary-grid,.marketing-dashboard .health-grid,.marketing-dashboard .chart-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:479.98px){.marketing-dashboard .summary-grid,.marketing-dashboard .health-grid,.marketing-dashboard .chart-grid{grid-template-columns:1fr}}
</style>

@php
    $queryBase = request()->except(['page','status','export']);
    $stockLabels = ['out_of_stock'=>'Out of Stock','critical'=>'Critical','low'=>'Low Stock','healthy'=>'Healthy'];
    $sortUrl = fn($key) => route('marketing.dashboard', array_merge(request()->query(), ['sort'=>$key,'direction'=>request('sort')===$key && request('direction')==='asc'?'desc':'asc']));
@endphp

<div class="marketing-dashboard">
    <x-page-header class="mb-4" eyebrow="Channel product records" :title="'Marketing Dashboard – '.$channelMeta['label']" :description="'Read-only stock and product activity for '.$channelMeta['label'].' only'" icon="fa-bullhorn">
        <x-slot:actions><span class="badge rounded-pill text-bg-primary px-3 py-2"><i class="{{ $channelMeta['icon'] }} me-1"></i>{{ $channelMeta['label'] }}</span></x-slot:actions>
    </x-page-header>

    <section class="panel p-3 mb-4">
        <form method="GET" action="{{ route('marketing.dashboard') }}" class="row g-3 align-items-end">
            @if($channels->count() > 1)<div class="col-12 col-md-4"><label class="eyebrow mb-1">Sales channel</label><select name="channel" class="form-select">@foreach($channels as $option)<option value="{{ $option }}" @selected($option===$channel)>{{ \Illuminate\Support\Str::headline($option) }}</option>@endforeach</select></div>@else<input type="hidden" name="channel" value="{{ $channel }}">@endif
            <div class="col-6 col-md-3"><label class="eyebrow mb-1">From</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="form-control" required></div>
            <div class="col-6 col-md-3"><label class="eyebrow mb-1">To</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="form-control" required></div>
            <div class="col-12 col-md-2"><button class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i>Apply</button></div>
        </form>
    </section>

    <div class="summary-grid mb-4">
        @foreach([
            ['Active Products',$summary['active_products'],'fa-boxes-stacked','#2563eb'],['Allocated Stock',$summary['allocated_stock'],'fa-layer-group','#7c3aed'],['Available to Sell',$summary['available_to_sell'],'fa-box-open','#16a34a'],['Out of Stock',$summary['out_of_stock'],'fa-circle-exclamation','#dc2626'],['New Products Added',$summary['new_products'],'fa-sparkles','#0891b2']
        ] as [$label,$value,$icon,$color])
            <section class="panel summary-card" style="--card-color:{{ $color }}"><div class="d-flex justify-content-between gap-2"><div><div class="eyebrow">{{ $label }}</div><div class="number">{{ number_format($value) }}</div></div><span class="summary-icon"><i class="fa-solid {{ $icon }}"></i></span></div></section>
        @endforeach
    </div>

    <section class="panel p-3 p-lg-4 mb-4"><div class="mb-3"><h2 class="section-title">Channel Stock Health</h2><p class="section-help mb-0">Click a tile to filter product records.</p></div><div class="health-grid">
        @foreach([['out_of_stock','#991b1b','#fff7f7','#fecaca'],['critical','#e11d48','#fff1f2','#fecdd3'],['low','#f59e0b','#fffbeb','#fde68a'],['healthy','#16a34a','#f0fdf4','#bbf7d0']] as [$key,$color,$bg,$border])
            <a class="health-tile" style="--tile-color:{{ $color }};--tile-bg:{{ $bg }};--tile-border:{{ $border }}" href="{{ route('marketing.dashboard',array_merge($queryBase,['status'=>$key])) }}"><div class="eyebrow">{{ $stockLabels[$key] }}</div><div class="number">{{ number_format($health[$key]) }}</div><div class="section-help">{{ $key==='out_of_stock'?'0':($key==='critical'?'1–10':($key==='low'?'11–30':'More than 30')) }} units</div></a>
        @endforeach
    </div></section>

    <div class="chart-grid mb-4">
        @foreach([['healthChart','Stock Health Donut'],['categoryChart','Products by Category'],['trendChart','Product Listing Trend'],['topChart','Top 10 Products by Units Sold']] as [$id,$title])
            <section class="panel chart-card"><h2 class="section-title">{{ $title }}</h2><div class="skeleton" aria-label="Loading chart"></div><div class="chart-wrap"><canvas id="{{ $id }}"></canvas></div></section>
        @endforeach
    </div>

    <section class="panel p-3 p-lg-4 mb-4"><div class="mb-3"><h2 class="section-title">Top 10 Sold Items</h2><p class="section-help mb-0">Ranked by quantity sold from {{ $from->format('M d, Y') }} to {{ $to->format('M d, Y') }}.</p></div><div class="table-responsive"><table class="table data-table align-middle mb-0"><thead><tr><th>Rank</th><th>Image</th><th>Product Name</th><th>SKU</th><th>Category</th><th class="text-end">Quantity Sold</th><th class="text-end">Current Stock</th><th>Status</th></tr></thead><tbody>
        @forelse($topProducts as $product)<tr><td class="fw-bold">{{ $loop->iteration }}</td><td><span class="product-avatar"><i class="fa-solid fa-image"></i></span></td><td class="fw-semibold">{{ $product['name'] }}</td><td>{{ $product['sku'] }}</td><td>{{ $product['category'] }}</td><td class="text-end fw-bold">{{ number_format($product['quantity_sold']) }}</td><td class="text-end">{{ number_format($product['current_stock']) }}</td><td><span class="status-badge status-{{ $product['stock_status'] }}">{{ $stockLabels[$product['stock_status']] }}</span></td></tr>@empty<tr><td colspan="8" class="empty-state">No sold products found in this date range.</td></tr>@endforelse
    </tbody></table></div></section>

    <div class="record-layout">
        <section class="panel p-3 p-lg-4"><div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><div><h2 class="section-title">Product Records</h2><p class="section-help mb-0">Channel-scoped, read-only product list.</p></div><a class="btn btn-sm btn-outline-primary" href="{{ route('marketing.dashboard',array_merge(request()->query(),['export'=>'csv'])) }}"><i class="fa-solid fa-file-csv me-1"></i>Export CSV</a></div>
            <form method="GET" action="{{ route('marketing.dashboard') }}" class="row g-2 mb-3"><input type="hidden" name="channel" value="{{ $channel }}"><input type="hidden" name="from" value="{{ $from->toDateString() }}"><input type="hidden" name="to" value="{{ $to->toDateString() }}"><div class="col-12 col-lg-5"><input type="search" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Search product or SKU"></div><div class="col-6 col-lg-3"><select name="category" class="form-select form-select-sm"><option value="">All categories</option>@foreach($categories as $category)<option @selected(request('category')===$category)>{{ $category }}</option>@endforeach</select></div><div class="col-6 col-lg-3"><select name="status" class="form-select form-select-sm"><option value="">All statuses</option><option value="active" @selected(request('status')==='active')>Active</option><option value="inactive" @selected(request('status')==='inactive')>Inactive</option>@foreach($stockLabels as $key=>$label)<option value="{{ $key }}" @selected(request('status')===$key)>{{ $label }}</option>@endforeach</select></div><div class="col-12 col-lg-1"><button class="btn btn-sm btn-primary w-100"><i class="fa-solid fa-search"></i></button></div></form>
            <div class="table-responsive"><table class="table data-table align-middle mb-0"><thead><tr><th>Image</th><th><a href="{{ $sortUrl('name') }}">Name</a></th><th><a href="{{ $sortUrl('sku') }}">SKU</a></th><th><a href="{{ $sortUrl('category') }}">Category</a></th><th class="text-end"><a href="{{ $sortUrl('allocated_stock') }}">Allocated</a></th><th class="text-end"><a href="{{ $sortUrl('current_stock') }}">Current</a></th><th>Status</th><th><a href="{{ $sortUrl('date_added') }}">Date Added</a></th></tr></thead><tbody>
                @forelse($productRecords as $product)<tr><td><span class="product-avatar"><i class="fa-solid fa-image"></i></span></td><td class="fw-semibold">{{ $product['name'] }}</td><td>{{ $product['sku'] }}</td><td>{{ $product['category'] }}</td><td class="text-end">{{ number_format($product['allocated_stock']) }}</td><td class="text-end fw-bold">{{ number_format($product['current_stock']) }}</td><td><span class="status-badge status-{{ $product['product_status'] }}">{{ ucfirst($product['product_status']) }}</span><span class="status-badge status-{{ $product['stock_status'] }}">{{ $stockLabels[$product['stock_status']] }}</span></td><td>{{ \Illuminate\Support\Carbon::parse($product['date_added'])->format('M d, Y') }}</td></tr>@empty<tr><td colspan="8" class="empty-state">No products match the selected filters.</td></tr>@endforelse
            </tbody></table></div>@if($productRecords->hasPages())<div class="mt-3">{{ $productRecords->onEachSide(1)->links() }}</div>@endif
        </section>

        <aside class="panel p-3"><h2 class="section-title mb-3">Attention List</h2>
            @foreach([['restock','Needs Restock','fa-triangle-exclamation','current_stock'],['missing','Missing Information','fa-circle-info',null],['slow','Slow-moving 60+ Days','fa-hourglass-half',null]] as [$key,$title,$icon,$value])
                <div class="mb-4"><div class="d-flex justify-content-between align-items-center"><div class="eyebrow"><i class="fa-solid {{ $icon }} me-1"></i>{{ $title }}</div><span class="badge text-bg-light">{{ $attention[$key]['count'] }}</span></div><ul class="attention-list">@forelse($attention[$key]['rows'] as $product)<li><span class="text-truncate">{{ $product['name'] }}</span><strong class="text-nowrap">{{ $value ? number_format($product[$value]).' units' : ($key==='slow'?($product['last_sale_on']?'Last: '.\Illuminate\Support\Carbon::parse($product['last_sale_on'])->format('M d'):'Never sold'):implode(', ', $product['missing_fields'])) }}</strong></li>@empty<li class="text-muted">No products in this list.</li>@endforelse</ul></div>
            @endforeach
        </aside>
    </div>
</div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script>
(() => {
    const data = @json($chartData);
    const colors = ['#991b1b','#e11d48','#f59e0b','#16a34a','#2563eb','#7c3aed','#0891b2','#ea580c','#4f46e5','#0f766e'];
    const options = {responsive:true,maintainAspectRatio:false,plugins:{legend:{labels:{boxWidth:12}},tooltip:{callbacks:{label:context=>`${context.label || 'Count'}: ${context.parsed.y ?? context.parsed.x ?? context.parsed}`}}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}};
    const emptyPlugin = {id:'emptyState',afterDraw(chart){if(chart.data.datasets.every(set=>!set.data.some(Number))){const {ctx,chartArea}=chart;ctx.save();ctx.fillStyle='#64748b';ctx.textAlign='center';ctx.fillText('No data for this date range.',(chartArea.left+chartArea.right)/2,(chartArea.top+chartArea.bottom)/2);ctx.restore();}}};
    new Chart(document.getElementById('healthChart'),{type:'doughnut',data:{labels:['Out of Stock','Critical','Low','Healthy'],datasets:[{data:data.health,backgroundColor:colors.slice(0,4)}]},options:{...options,scales:{}},plugins:[emptyPlugin]});
    new Chart(document.getElementById('categoryChart'),{type:'bar',data:{labels:data.categories.labels,datasets:[{label:'Products',data:data.categories.values,backgroundColor:'#2563eb'}]},options,plugins:[emptyPlugin]});
    new Chart(document.getElementById('trendChart'),{type:'line',data:{labels:data.trend.labels,datasets:[{label:'Products added',data:data.trend.values,borderColor:'#7c3aed',backgroundColor:'rgba(124,58,237,.12)',fill:true,tension:.3}]},options,plugins:[emptyPlugin]});
    new Chart(document.getElementById('topChart'),{type:'bar',data:{labels:data.top.labels,datasets:[{label:'Units sold',data:data.top.values,backgroundColor:'#0891b2'}]},options:{...options,indexAxis:'y',scales:{x:{beginAtZero:true,ticks:{precision:0}}}},plugins:[emptyPlugin]});
    document.querySelectorAll('.chart-card').forEach(card=>card.classList.add('chart-ready'));
})();
</script>
@endpush
