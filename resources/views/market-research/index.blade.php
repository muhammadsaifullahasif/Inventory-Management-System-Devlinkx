@extends('layouts.app')

@section('header')
    <div class="page-header">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Market Research</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                <li class="breadcrumb-item">Market Research</li>
            </ul>
        </div>
        <div class="page-header-right ms-auto">
            <div class="page-header-right-items">
                <div class="d-flex d-md-none">
                    <a href="javascript:void(0)" class="page-header-right-close-toggle">
                        <i class="feather-arrow-left me-2"></i>
                        <span>Back</span>
                    </a>
                </div>
                <div class="d-flex align-items-center gap-2 page-header-right-items-wrapper">
                    <a href="{{ route('market-research.export', request()->query()) }}" class="btn btn-success">
                        <i class="feather-download me-2"></i>
                        <span>Export Excel</span>
                    </a>
                </div>
            </div>
            <div class="d-md-none d-flex align-items-center">
                <a href="javascript:void(0)" class="page-header-right-open-toggle">
                    <i class="feather-align-right fs-20"></i>
                </a>
            </div>
        </div>
    </div>
@endsection

@section('content')
    <!-- Filters Card -->
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h5 class="card-title"><i class="feather-filter me-2"></i>Filters</h5>
                <a href="javascript:void(0);" class="avatar-text avatar-md text-primary" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
                    <i class="feather-minus toggle-icon"></i>
                </a>
            </div>
            <div class="collapse show" id="filterCollapse">
                <div class="card-body py-3">
                    <form action="{{ route('market-research.index') }}" method="GET" id="filterForm">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">Search</label>
                                <input type="text" name="search" class="form-control form-control-sm" placeholder="Name, SKU, Barcode..." value="{{ request('search') }}">
                            </div>
                            @include('partials.filters.multi-select-dropdown', ['name' => 'category_id', 'label' => 'Category', 'items' => $categories, 'selectedIds' => $categoryIds, 'idPrefix' => 'market_research_category'])
                            @include('partials.filters.multi-select-dropdown', ['name' => 'brand_id', 'label' => 'Brand', 'items' => $brands, 'selectedIds' => $brandIds, 'idPrefix' => 'market_research_brand'])
                            <div class="col-md-2">
                                <label class="form-label">Sales Channel</label>
                                <select name="sales_channel_id" class="form-select form-select-sm">
                                    <option value="">All Channels</option>
                                    @foreach($salesChannels as $channel)
                                        <option value="{{ $channel->id }}" {{ request('sales_channel_id') == $channel->id ? 'selected' : '' }}>{{ $channel->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Stock Status</label>
                                <select name="stock_status" class="form-select form-select-sm">
                                    <option value="">All</option>
                                    <option value="in_stock" {{ request('stock_status') == 'in_stock' ? 'selected' : '' }}>In Stock</option>
                                    <option value="out_of_stock" {{ request('stock_status') == 'out_of_stock' ? 'selected' : '' }}>Out of Stock</option>
                                </select>
                            </div>
                        </div>
                        <div class="row g-3 mt-1">
                            <div class="col-md-2">
                                <label class="form-label">Warehouse</label>
                                <select name="warehouse_id" id="warehouse_id" class="form-select form-select-sm">
                                    <option value="">All Warehouses</option>
                                    @foreach($warehouses as $warehouse)
                                        <option value="{{ $warehouse->id }}" {{ request('warehouse_id') == $warehouse->id ? 'selected' : '' }}>{{ $warehouse->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Rack</label>
                                <select name="rack_id" id="rack_id" class="form-select form-select-sm">
                                    <option value="">All Racks</option>
                                    @foreach($racks as $rack)
                                        <option value="{{ $rack->id }}" data-warehouse="{{ $rack->warehouse_id }}" {{ request('rack_id') == $rack->id ? 'selected' : '' }}>{{ $rack->name }} ({{ $rack->warehouse->name }})</option>
                                    @endforeach
                                </select>
                            </div>
                            @include('partials.filters.date-range')
                            <div class="col-md-2 d-flex align-items-end gap-2">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="feather-search me-2"></i>Filter
                                </button>
                                <a href="{{ route('market-research.index') }}" class="btn btn-light-brand btn-sm">
                                    <i class="feather-x me-2"></i>Clear
                                </a>
                            </div>
                            <div class="col-md-6 d-flex align-items-end justify-content-end">
                                <span class="text-muted fs-12">{{ $products->total() }} products with comparisons</span>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent alerts -->
    @if($recentAlerts->isNotEmpty())
        <div class="col-12">
            <div class="card">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <h5 class="card-title"><i class="feather-bell me-2"></i>Recent alerts</h5>
                    <a href="javascript:void(0);" class="avatar-text avatar-md text-primary" data-bs-toggle="collapse" data-bs-target="#alertsCollapse">
                        <i class="feather-minus toggle-icon"></i>
                    </a>
                </div>
                <div class="collapse show" id="alertsCollapse">
                    <div class="card-body p-0">
                        <ul class="list-group list-group-flush">
                            @foreach($recentAlerts as $alert)
                                <li class="list-group-item d-flex flex-wrap align-items-center gap-2 fs-12">
                                    <span class="badge bg-soft-warning text-warning">{{ \App\Models\MarketResearchAlert::LABELS[$alert->rule] ?? $alert->rule }}</span>
                                    <a href="{{ route('market-research.show', $alert->product_id) }}" class="flex-grow-1 text-dark text-decoration-none">{{ $alert->message }}</a>
                                    <span class="text-muted fs-11">{{ $alert->triggered_at->format('M d, Y H:i') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <!-- Market Research Table -->
    <div class="col-12">
        <div class="card">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-top mb-0">
                        <thead>
                            <tr>
                                <th style="width: 70px;">Image</th>
                                @php
                                    $currentSort = request('sort_by', 'price_last_compared_at');
                                    $currentOrder = request('sort_order', 'desc');
                                    $sortableColumns = [
                                        'product_name' => 'Product',
                                        'our_price' => 'Our Price',
                                        'price_last_compared_at' => 'Last Compared',
                                    ];
                                @endphp
                                @foreach($sortableColumns as $key => $label)
                                    @php
                                        $isActive = $currentSort === $key;
                                        $nextOrder = ($isActive && $currentOrder === 'asc') ? 'desc' : 'asc';
                                        $sortUrl = request()->fullUrlWithQuery(['sort_by' => $key, 'sort_order' => $nextOrder]);
                                    @endphp
                                    <th>
                                        <a href="{{ $sortUrl }}" class="d-flex align-items-center text-dark text-decoration-none">
                                            {{ $label }}
                                            <span class="ms-1">
                                                @if($isActive)
                                                    @if($currentOrder === 'asc')
                                                        <i class="feather-arrow-up fs-12"></i>
                                                    @else
                                                        <i class="feather-arrow-down fs-12"></i>
                                                    @endif
                                                @else
                                                    <i class="feather-chevrons-up fs-10 text-muted opacity-50"></i>
                                                @endif
                                            </span>
                                        </a>
                                    </th>
                                    @if($key === 'product_name')
                                        <th>Brand</th>
                                        <th>Category</th>
                                    @endif
                                @endforeach
                                <th>Market Summary</th>
                                <th>
                                    Demand
                                    <i class="feather-info fs-12 text-muted" data-bs-toggle="tooltip" data-bs-html="true"
                                       title="Estimated from eBay-reported sold counts we record over time.<br>Score 0&ndash;100 = weighted average of: volume {{ $demandWeights['volume'] }}% (est. units in 30 days), velocity {{ $demandWeights['velocity'] }}% (units per day), price stability {{ $demandWeights['price_stability'] }}% (low price volatility), recency {{ $demandWeights['recency'] }}% (days since the last observed sale). Unknown parts are left out, not counted as zero.<br>Trend compares the last 15 days with the 15 before (more than 20% = rising or falling)."></i>
                                </th>
                                <th>Competitors (ranked by units sold)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($products as $product)
                                <tr>
                                    <td>
                                        @if($product->getImageUrl() && env('APP_ENV') === 'production')
                                            <img src="{{ $product->getImageUrl() }}" alt="{{ $product->name }}" class="rounded" style="width:36px;height:36px;object-fit:cover;">
                                        @else
                                            <div class="bg-light rounded d-flex align-items-center justify-content-center" style="width: 50px; height: 50px;">
                                                <i class="feather-image text-muted"></i>
                                            </div>
                                        @endif
                                    </td>
                                    <td style="max-width: 260px;">
                                        <div style="white-space: normal; width: 260px; display: block;" class="fw-medium">{{ $product->name }}</div>
                                        <div class="text-muted fs-12">{{ $product->sku }}</div>
                                        <a href="{{ route('market-research.show', $product) }}" class="fs-12">View details &amp; charts</a>
                                    </td>
                                    <td>{{ $product->brand->name ?? '-' }}</td>
                                    <td>{{ $product->category->name ?? '-' }}</td>
                                    <td>${{ number_format($product->price, 2) }}</td>
                                    <td>
                                        {{ $product->price_last_compared_at ? $product->price_last_compared_at->format('M d, Y H:i') : 'Never' }}
                                    </td>
                                    <td style="min-width: 150px;">
                                        @php
                                            $summary = $summaries[$product->id] ?? null;
                                            $stats = $summary['stats'] ?? null;
                                            $badge = ['below' => 'bg-soft-success text-success', 'at' => 'bg-soft-warning text-warning', 'above' => 'bg-soft-danger text-danger'];
                                        @endphp
                                        @if($stats && $stats['count'] > 0)
                                            <div class="fs-12">Median <span class="fw-semibold">${{ number_format($stats['median'], 2) }}</span></div>
                                            <div class="text-muted fs-11">Range ${{ number_format($stats['min'], 2) }} &ndash; ${{ number_format($stats['max'], 2) }}</div>
                                            @if($summary['position'])
                                                <span class="badge {{ $badge[$summary['position']] }} mt-1">
                                                    {{ ucfirst($summary['position']) }} median
                                                    ({{ $summary['difference_pct'] > 0 ? '+' : '' }}{{ number_format($summary['difference_pct'], 1) }}%)
                                                </span>
                                            @endif
                                            @if($summary['margin'])
                                                @php
                                                    $m = $summary['margin'];
                                                @endphp
                                                <div class="fs-11 mt-1">
                                                    @if($m['current']['cost_known'])
                                                        <div>Margin now:
                                                            <span class="fw-semibold {{ ($m['current']['profit'] ?? 0) < 0 ? 'text-danger' : '' }}">{{ $m['current']['margin_pct'] !== null ? number_format($m['current']['margin_pct'], 1) . '%' : '-' }}</span>
                                                        </div>
                                                        <div>At median:
                                                            <span class="fw-semibold {{ ($m['at_median']['profit'] ?? 0) < 0 ? 'text-danger' : '' }}">{{ $m['at_median']['margin_pct'] !== null ? number_format($m['at_median']['margin_pct'], 1) . '%' : '-' }}</span>
                                                        </div>
                                                        <div class="text-muted">Max buy ${{ number_format($m['at_median']['max_purchase_price'] ?? 0, 2) }}</div>
                                                    @else
                                                        <span class="text-muted">Cost unknown</span>
                                                    @endif
                                                </div>
                                            @endif
                                        @else
                                            <span class="text-muted fs-12">-</span>
                                        @endif
                                    </td>
                                    <td style="min-width: 150px;" title="Estimated from eBay-reported sold counts" data-bs-toggle="tooltip">
                                        @php
                                            $d = $demand[$product->id] ?? null;
                                            $arrows = ['rising' => ['feather-trending-up', 'text-success', 'Rising'], 'falling' => ['feather-trending-down', 'text-danger', 'Falling'], 'stable' => ['feather-minus', 'text-muted', 'Stable']];
                                        @endphp
                                        @if($d && ($d->units_per_day_7d !== null || $d->units_per_day_30d !== null))
                                            <div class="fs-12">
                                                @if($d->units_per_day_7d !== null)
                                                    <span class="fw-semibold">{{ number_format($d->units_per_day_7d, 2) }}</span>/day <span class="text-muted fs-11">(7d)</span>
                                                @endif
                                            </div>
                                            @if($d->units_per_day_30d !== null)
                                                <div class="text-muted fs-11">{{ number_format($d->units_per_day_30d, 2) }}/day (30d)</div>
                                            @endif
                                            <div class="mt-1">
                                                @if($d->trend)
                                                    @php
                                                        [$icon, $color, $word] = $arrows[$d->trend];
                                                    @endphp
                                                    <span class="{{ $color }} fs-12"><i class="{{ $icon }}"></i> {{ $word }}</span>
                                                @else
                                                    <span class="text-muted fs-11">No trend yet</span>
                                                @endif
                                                @if($d->demand_score !== null)
                                                    <span class="badge bg-soft-primary text-primary ms-1">Score {{ $d->demand_score }}</span>
                                                @endif
                                            </div>
                                        @else
                                            <span class="text-muted fs-12">Not enough history yet</span>
                                        @endif
                                    </td>
                                    <td>
                                        @forelse ($product->priceComparisons as $comparison)
                                            <div class="mb-1">
                                                @if($comparison->listing_url)
                                                    <a href="{{ $comparison->listing_url }}" target="_blank" class="fw-semibold text-decoration-none">${{ number_format($comparison->competitor_price, 2) }}</a>
                                                @else
                                                    <span class="fw-semibold">${{ number_format($comparison->competitor_price, 2) }}</span>
                                                @endif
                                                <span class="text-muted fs-11">{{ $comparison->competitor_seller }} ({{ $comparison->items_sold_last_month }} sold)</span>
                                                @if($comparison->listing_title)
                                                    <div class="text-muted fs-11 text-truncate" style="max-width: 320px;" title="{{ $comparison->listing_title }}">{{ $comparison->listing_title }}</div>
                                                @endif
                                            </div>
                                        @empty
                                            <span class="text-muted fs-12">-</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="text-center py-4 text-muted">No price comparisons captured yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer d-flex align-items-center justify-content-between">
                <div class="text-muted fs-12">
                    Showing {{ $products->firstItem() ?? 0 }} to {{ $products->lastItem() ?? 0 }} of {{ $products->total() }} results
                </div>
                <div>
                    {{ $products->links('pagination::bootstrap-5') }}
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        function filterRacksByWarehouse() {
            var warehouseId = $('#warehouse_id').val();
            $('#rack_id option').each(function () {
                var $option = $(this);
                if (!$option.val()) return;
                var optionWarehouse = $option.data('warehouse') ? String($option.data('warehouse')) : '';
                $option.toggle(!warehouseId || optionWarehouse === String(warehouseId));
            });
        }

        $('#warehouse_id').on('change', function () {
            $('#rack_id').val('');
            filterRacksByWarehouse();
        });

        filterRacksByWarehouse();
    });
</script>
@endpush
