@extends('layouts.app')

@section('content')
<style>
.marketing-dashboard{color:#17345d}.marketing-dashboard .panel{border:1px solid #e2e8f0;border-radius:16px;background:#fff;box-shadow:0 8px 24px rgba(15,23,42,.04)}
.marketing-dashboard .summary-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:.85rem}.marketing-dashboard .summary-card{padding:1rem}
.marketing-dashboard .eyebrow{color:#64748b;font-size:.66rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase}.marketing-dashboard .number{margin-top:.25rem;font-size:1.65rem;font-weight:850}
.marketing-dashboard .summary-icon{display:grid;width:2.4rem;height:2.4rem;place-items:center;border-radius:12px;color:var(--card-color);background:color-mix(in srgb,var(--card-color) 12%,white)}
.marketing-dashboard .section-title{margin:0;font-size:1rem;font-weight:800}.marketing-dashboard .section-help{color:#64748b;font-size:.75rem}
.marketing-dashboard .completeness-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.8rem}.marketing-dashboard .health-tile{display:block;padding:1rem;border:1px solid var(--tile-border);border-left:4px solid var(--tile-color);border-radius:13px;color:inherit;background:var(--tile-bg);text-decoration:none}
.marketing-dashboard .chart-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1rem}.marketing-dashboard .chart-card{min-height:330px;padding:1rem}.marketing-dashboard .chart-wrap{position:relative;height:260px}
.marketing-dashboard .record-layout{display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:1rem}.marketing-dashboard .data-table{min-width:950px}.marketing-dashboard .data-table th{color:#52627a;background:#f8fafc;font-size:.68rem;font-weight:800;text-transform:uppercase;white-space:nowrap}.marketing-dashboard .data-table td{font-size:.76rem;vertical-align:middle}
.marketing-dashboard .badge-status{display:inline-flex;padding:.22rem .55rem;border-radius:999px;font-size:.65rem;font-weight:800}.badge-available{color:#166534;background:#dcfce7}.badge-unavailable{color:#991b1b;background:#fee2e2}.badge-details{color:#1d4ed8;background:#dbeafe}.badge-needs{color:#854d0e;background:#fef3c7}
.marketing-dashboard .attention-list{margin:0;padding:0;list-style:none}.marketing-dashboard .attention-list li{padding:.6rem 0;border-bottom:1px solid #eef2f7;font-size:.73rem}.marketing-dashboard .empty-state{padding:2.5rem 1rem!important;color:#64748b;text-align:center}
.marketing-dashboard .chart-empty{display:none;align-items:center;justify-content:center;height:260px;color:#64748b;font-size:.85rem;text-align:center}
@media(max-width:1199.98px){.marketing-dashboard .summary-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.marketing-dashboard .record-layout{grid-template-columns:1fr}}
@media(max-width:767.98px){.marketing-dashboard .summary-grid,.marketing-dashboard .completeness-grid,.marketing-dashboard .chart-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:479.98px){.marketing-dashboard .summary-grid,.marketing-dashboard .completeness-grid,.marketing-dashboard .chart-grid{grid-template-columns:1fr}}
</style>

@php
$queryBase=request()->except(['page','export']);
$sortUrl=fn($key)=>route('marketing.dashboard',array_merge(request()->query(),['sort'=>$key,'direction'=>request('sort')===$key&&request('direction')==='asc'?'desc':'asc']));
@endphp

<div class="marketing-dashboard">
<x-page-header class="mb-4" eyebrow="Channel product records" :title="'Marketing Dashboard – '.$channelMeta['label']" description="Read-only product information for the selected channel" icon="fa-bullhorn">
<x-slot:actions><span class="badge rounded-pill text-bg-primary px-3 py-2"><i class="{{ $channelMeta['icon'] }} me-1"></i>{{ $channelMeta['label'] }}</span></x-slot:actions>
</x-page-header>

<section class="panel p-3 mb-4">
<form method="GET" action="{{ route('marketing.dashboard') }}" class="row g-3 align-items-end">
@if($channels->count()>1)<div class="col-12 col-lg-3"><label class="eyebrow mb-1">Sales Channel</label><select name="channel" class="form-select">@foreach($channels as $option)<option value="{{ $option }}" @selected($option==$channel)>{{ \Illuminate\Support\Str::headline($option) }}</option>@endforeach</select></div>@else<input type="hidden" name="channel" value="{{ $channel }}">@endif
<div class="col-6 col-lg-2"><label class="eyebrow mb-1">Category</label><select name="category" class="form-select"><option value="">All Categories</option>@foreach($categories as $category)<option @selected(request('category')==$category)>{{ $category }}</option>@endforeach</select></div>
<div class="col-6 col-lg-2"><label class="eyebrow mb-1">Brand</label><select name="brand" class="form-select"><option value="">All Brands</option>@foreach($brands as $brand)<option @selected(request('brand')==$brand)>{{ $brand }}</option>@endforeach</select></div>
<div class="col-6 col-lg-2"><label class="eyebrow mb-1">Status</label><select name="status" class="form-select"><option value="">All Statuses</option><option value="active" @selected(request('status')=='active')>Active</option><option value="inactive" @selected(request('status')=='inactive')>Inactive</option></select></div>
<div class="col-6 col-lg-2"><label class="eyebrow mb-1">Date Added / Updated From</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="form-control" required></div>
<div class="col-6 col-lg-2"><label class="eyebrow mb-1">Date Added / Updated To</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="form-control" required></div>
<div class="col-12 col-lg-1"><button class="btn btn-primary w-100"><i class="fa-solid fa-filter"></i></button></div>
</form>
</section>

<div class="summary-grid mb-4">
@foreach([
['Products in Channel',$summary['products_in_channel'],'fa-list-check','#2563eb'],
['Ready to Promote',$summary['ready_to_promote'],'fa-bullhorn','#16a34a'],
['Needs Details',$summary['needs_details'],'fa-circle-info','#f59e0b'],
['New This Period',$summary['new_this_period'],'fa-sparkles','#0891b2'],
['Currently Available',$summary['currently_available']?'Available':'Unavailable','fa-box-open','#7c3aed']
] as [$label,$value,$icon,$color])
<section class="panel summary-card" style="--card-color:{{ $color }}"><div class="d-flex justify-content-between gap-2"><div><div class="eyebrow">{{ $label }}</div><div class="number">{{ is_numeric($value)?number_format($value):$value }}</div></div><span class="summary-icon"><i class="fa-solid {{ $icon }}"></i></span></div></section>
@endforeach
</div>

<section class="panel p-3 p-lg-4 mb-4">
<div class="d-flex justify-content-between mb-3"><div><h2 class="section-title">Product Details Completeness</h2><p class="section-help mb-0">{{ $completenessPercent }}% of products have complete details</p></div></div>
<div class="progress mb-3" style="height:8px"><div class="progress-bar" style="width:{{ $completenessPercent }}%"></div></div>
<div class="completeness-grid">
@foreach([
['missing_description','Missing Description',$completeness['missing_description'],'#991b1b','#fff7f7','#fecaca'],
['missing_category','Missing Category',$completeness['missing_category'],'#e11d48','#fff1f2','#fecdd3'],
['missing_brand','Missing Brand',$completeness['missing_brand'],'#f59e0b','#fffbeb','#fde68a'],
['complete','Complete Records',$completeness['complete'],'#16a34a','#f0fdf4','#bbf7d0']
] as [$key,$label,$count,$color,$bg,$border])
<a class="health-tile" style="--tile-color:{{ $color }};--tile-bg:{{ $bg }};--tile-border:{{ $border }}" href="{{ route('marketing.dashboard',array_merge($queryBase,['details_status'=>$key==='complete'? 'complete':$key])) }}"><div class="eyebrow">{{ $label }}</div><div class="number">{{ number_format($count) }}</div></a>
@endforeach
</div>
</section>

<div class="chart-grid mb-4">
@foreach([['completenessChart','Details Completeness'],['categoryChart','Products by Category'],['brandChart','Products by Brand'],['trendChart','New Products Added Over Time']] as [$id,$title])
<section class="panel chart-card"><h2 class="section-title">{{ $title }}</h2><div class="chart-wrap" @if($id==='trendChart'&&!$chartData['trendHasData']) hidden @endif><canvas id="{{ $id }}"></canvas></div><div class="chart-empty" @if($id==='trendChart'&&!$chartData['trendHasData']) style="display:flex" @endif>{{ $id==='trendChart'?'Not enough data yet':'No data available.' }}</div></section>
@endforeach
</div>

<div class="record-layout">
<section class="panel p-3 p-lg-4">
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><div><h2 class="section-title">Product Records</h2><p class="section-help mb-0">Channel-scoped, read-only product list.</p></div><a class="btn btn-sm btn-outline-primary" href="{{ route('marketing.dashboard',array_merge(request()->query(),['export'=>'csv'])) }}"><i class="fa-solid fa-file-csv me-1"></i>Export CSV</a></div>
<form method="GET" action="{{ route('marketing.dashboard') }}" class="row g-2 mb-3">
<input type="hidden" name="channel" value="{{ $channel }}"><input type="hidden" name="from" value="{{ $from->toDateString() }}"><input type="hidden" name="to" value="{{ $to->toDateString() }}">
<div class="col-12 col-lg-4"><input type="search" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Search name or SKU"></div>
<div class="col-6 col-lg-2"><select name="availability" class="form-select form-select-sm"><option value="">Availability</option><option value="available" @selected(request('availability')=='available')>Available</option><option value="unavailable" @selected(request('availability')=='unavailable')>Unavailable</option></select></div>
<div class="col-6 col-lg-3"><select name="details_status" class="form-select form-select-sm"><option value="">Details Status</option><option value="complete" @selected(request('details_status')=='complete')>Complete</option><option value="missing_description" @selected(request('details_status')=='missing_description')>Needs Description</option><option value="missing_category" @selected(request('details_status')=='missing_category')>Needs Category</option><option value="missing_brand" @selected(request('details_status')=='missing_brand')>Needs Brand</option></select></div>
<div class="col-12 col-lg-1"><button class="btn btn-sm btn-primary w-100"><i class="fa-solid fa-search"></i></button></div>
</form>
<div class="table-responsive"><table class="table data-table align-middle mb-0"><thead><tr><th><a href="{{ $sortUrl('name') }}">Name</a></th><th><a href="{{ $sortUrl('sku') }}">SKU</a></th><th><a href="{{ $sortUrl('category') }}">Category</a></th><th><a href="{{ $sortUrl('brand') }}">Brand</a></th><th><a href="{{ $sortUrl('availability') }}">Availability</a></th><th>Details Status</th><th><a href="{{ $sortUrl('date_added') }}">Date Added</a></th><th><a href="{{ $sortUrl('last_updated') }}">Last Updated</a></th></tr></thead><tbody>
@forelse($productRecords as $product)
<tr class="product-row" role="button" data-bs-toggle="offcanvas" data-bs-target="#productDetailDrawer" data-product="{{ json_encode($product) }}"><td class="fw-semibold">{{ $product['name'] }}</td><td>{{ $product['sku'] }}</td><td>{{ $product['category'] }}</td><td>{{ $product['brand'] }}</td><td><span class="badge-status badge-{{ $product['availability'] }}">{{ ucfirst($product['availability']) }}</span></td><td><span class="badge-status {{ $product['details_status']=='complete'?'badge-details':'badge-needs' }}">{{ $product['details_status_label'] }}</span></td><td>{{ $product['date_added'] }}</td><td>{{ $product['last_updated'] }}</td></tr>
@empty<tr><td colspan="8" class="empty-state">No products match the selected filters.</td></tr>@endforelse
</tbody></table></div>
@if($productRecords->hasPages())<div class="mt-3">{{ $productRecords->onEachSide(1)->links() }}</div>@endif
</section>

<aside class="panel p-3">
<h2 class="section-title mb-3">Attention</h2>
@foreach([['missing_description','Products missing descriptions',$attention['missing_description']],['missing_category_brand','Missing category or brand',$attention['missing_category_brand']],['new_missing_details','Newly added awaiting details',$attention['new_missing_details']]] as [$key,$title,$section])
<div class="mb-4"><div class="d-flex justify-content-between"><div class="eyebrow">{{ $title }}</div><span class="badge text-bg-light">{{ $section['count'] }}</span></div><ul class="attention-list">@forelse($section['rows'] as $product)<li><span class="d-block text-truncate">{{ $product['name'] }}</span></li>@empty<li class="text-muted">No products in this list.</li>@endforelse</ul>@if($section['count']>5)<a href="{{ route('marketing.dashboard',array_merge($queryBase,['details_status'=>$key==='missing_description'?'missing_description':($key==='missing_category_brand'?'missing_category':'missing_description')])) }}">View all</a>@endif</div>
@endforeach
</aside>
</div>
</div>

<div class="offcanvas offcanvas-end" tabindex="-1" id="productDetailDrawer"><div class="offcanvas-header"><h5 class="offcanvas-title">Product Details</h5><button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button></div><div class="offcanvas-body" id="productDetailContent"></div></div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script>
window.marketingDashboardData=@json($chartData);
</script>
<script src="{{ asset('js/marketing-dashboard.js') }}"></script>
@endpush
