@extends('layouts.app')

@section('header')
    <div class="page-header">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Market Research</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                <li class="breadcrumb-item"><a href="{{ route('market-research.index') }}">Market Research</a></li>
                <li class="breadcrumb-item">{{ \Illuminate\Support\Str::limit($product->name, 40) }}</li>
            </ul>
        </div>
        <div class="page-header-right ms-auto d-flex gap-2">
            @can('export market-research')
                <a href="{{ route('market-research.export-history', ['product' => $product->id, 'range' => $range]) }}" class="btn btn-success btn-sm">
                    <i class="feather-download me-2"></i>Export last {{ $range }} days
                </a>
                <a href="{{ route('market-research.export-history', $product) }}" class="btn btn-light-brand btn-sm">Export all history</a>
            @endcan
            <a href="{{ route('market-research.index') }}" class="btn btn-light-brand btn-sm">
                <i class="feather-arrow-left me-2"></i>Back to list
            </a>
        </div>
    </div>
@endsection

@section('content')
    @php
        $stats = $summary['stats'];
        $hasComparisons = $stats['count'] > 0;
        $margin = $summary['margin'];
        $positionBadge = ['below' => 'bg-soft-success text-success', 'at' => 'bg-soft-warning text-warning', 'above' => 'bg-soft-danger text-danger'];
        $trendView = [
            'rising' => ['feather-trending-up', 'text-success', 'Rising'],
            'falling' => ['feather-trending-down', 'text-danger', 'Falling'],
            'stable' => ['feather-minus', 'text-muted', 'Stable'],
        ];
        $hasVelocity = $metric && ($metric->units_per_day_7d !== null || $metric->units_per_day_30d !== null);
    @endphp

    <!-- Product header + range filter -->
    <div class="col-12">
        <div class="card">
            <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <h5 class="mb-1"><a href="{{ route('products.show', $product->id) }}">{{ $product->name }}</a></h5>
                    <div class="text-muted fs-12">
                        {{ $product->sku }}
                        @if($product->brand) &middot; {{ $product->brand->name }} @endif
                        @if($product->category) &middot; {{ $product->category->name }} @endif
                        &middot; Last compared {{ $product->price_last_compared_at ? $product->price_last_compared_at->format('M d, Y H:i') : 'never' }}
                    </div>
                </div>
                <div class="btn-group" role="group" aria-label="Date range">
                    @foreach($ranges as $days)
                        <a href="{{ route('market-research.show', ['product' => $product->id, 'range' => $days]) }}"
                           class="btn btn-sm {{ $range === $days ? 'btn-primary' : 'btn-light-brand' }}">Last {{ $days }} days</a>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    <!-- Summary cards -->
    <div class="col-12">
        <div class="row g-3">
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted fs-12">Median competitor price</div>
                    @if($hasComparisons)
                        <div class="fs-4 fw-bold">${{ number_format($stats['median'], 2) }}</div>
                        <div class="text-muted fs-11">${{ number_format($stats['min'], 2) }} &ndash; ${{ number_format($stats['max'], 2) }} &middot; {{ $stats['count'] }} sellers</div>
                    @else
                        <div class="text-muted">No data yet</div>
                    @endif
                </div></div>
            </div>
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted fs-12">Our price</div>
                    <div class="fs-4 fw-bold">{{ $summary['our_price'] !== null ? '$' . number_format($summary['our_price'], 2) : '-' }}</div>
                    @if($summary['position'])
                        <span class="badge {{ $positionBadge[$summary['position']] }}">
                            {{ ucfirst($summary['position']) }} median
                            ({{ $summary['difference_pct'] > 0 ? '+' : '' }}{{ number_format($summary['difference_pct'], 1) }}%)
                        </span>
                    @endif
                </div></div>
            </div>
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted fs-12">Margin</div>
                    @if($margin && $margin['current']['cost_known'])
                        <div class="fs-4 fw-bold {{ ($margin['current']['profit'] ?? 0) < 0 ? 'text-danger' : '' }}">
                            {{ $margin['current']['margin_pct'] !== null ? number_format($margin['current']['margin_pct'], 1) . '%' : '-' }}
                        </div>
                        <div class="text-muted fs-11">
                            At median: {{ $margin['at_median']['margin_pct'] !== null ? number_format($margin['at_median']['margin_pct'], 1) . '%' : '-' }}
                            &middot; Max buy ${{ number_format($margin['at_median']['max_purchase_price'] ?? 0, 2) }}
                        </div>
                    @else
                        <div class="text-muted">Cost unknown</div>
                    @endif
                </div></div>
            </div>
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted fs-12">Velocity <i class="feather-info fs-11" data-bs-toggle="tooltip" title="Estimated from eBay-reported sold counts"></i></div>
                    @if($hasVelocity)
                        <div class="fs-4 fw-bold">{{ $metric->units_per_day_7d !== null ? number_format($metric->units_per_day_7d, 2) : '-' }}<span class="fs-12 fw-normal">/day (7d)</span></div>
                        <div class="text-muted fs-11">{{ $metric->units_per_day_30d !== null ? number_format($metric->units_per_day_30d, 2) : '-' }}/day (30d)</div>
                    @else
                        <div class="text-muted">Not enough history yet</div>
                    @endif
                </div></div>
            </div>
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted fs-12">Trend</div>
                    @if($metric && $metric->trend)
                        @php
                            [$trendIcon, $trendColor, $trendWord] = $trendView[$metric->trend];
                        @endphp
                        <div class="fs-4 fw-bold {{ $trendColor }}"><i class="{{ $trendIcon }}"></i> {{ $trendWord }}</div>
                        <div class="text-muted fs-11">{{ number_format($metric->trend_recent_units, 1) }} vs {{ number_format($metric->trend_earlier_units, 1) }} units (last vs previous 15 days)</div>
                    @else
                        <div class="text-muted">No trend yet</div>
                    @endif
                </div></div>
            </div>
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted fs-12">Demand score
                        <i class="feather-info fs-11" data-bs-toggle="tooltip" data-bs-html="true"
                           title="Weighted average: volume {{ $demandWeights['volume'] }}%, velocity {{ $demandWeights['velocity'] }}%, price stability {{ $demandWeights['price_stability'] }}%, recency of last observed sale {{ $demandWeights['recency'] }}%. Unknown parts are left out. Estimated from eBay-reported sold counts."></i>
                    </div>
                    @if($metric && $metric->demand_score !== null)
                        <div class="fs-4 fw-bold">{{ $metric->demand_score }}<span class="fs-12 fw-normal">/100</span></div>
                    @else
                        <div class="text-muted">Not enough history yet</div>
                    @endif
                </div></div>
            </div>
        </div>
        @if($metric)
            <div class="text-muted fs-11 mt-2">Velocity, trend and score are computed daily from the last 30 days (updated {{ $metric->computed_at->format('M d, Y H:i') }}); the charts below follow the range you picked.</div>
        @endif
    </div>

    <!-- Charts -->
    <div class="col-lg-7 mt-3">
        <div class="card h-100">
            <div class="card-header"><h5 class="card-title mb-0">Competitor price history</h5></div>
            <div class="card-body">
                @if(count($charts['price']) > 0)
                    <div id="priceChart"></div>
                @else
                    <div class="text-center text-muted py-5">No price readings in the last {{ $range }} days.</div>
                @endif
            </div>
        </div>
    </div>
    <div class="col-lg-5 mt-3">
        <div class="card h-100">
            <div class="card-header"><h5 class="card-title mb-0">Estimated units sold per day</h5></div>
            <div class="card-body">
                @if($charts['has_units'])
                    <div id="unitsChart"></div>
                    <div class="text-muted fs-11">Estimated from eBay-reported sold counts, summed over the tracked listings. Days with no usable pair of readings are left empty, not zero.</div>
                @else
                    <div class="text-center text-muted py-5">Not enough history yet. Two readings on different days with sold counts are needed.</div>
                @endif
            </div>
        </div>
    </div>

    <!-- Latest competitors -->
    <div class="col-12 mt-3">
        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Latest competitors (ranked by units sold)</h5></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>Rank</th><th>Product</th><th>Seller</th><th>Price</th><th>Units sold (est.)</th><th>Captured</th><th>Listing</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($product->priceComparisons as $comparison)
                                <tr>
                                    <td>{{ $comparison->rank }}</td>
                                    <td style="min-width: 280px;">
                                        <div class="d-flex gap-2">
                                            @if($comparison->image_url && preg_match('#^https?://#i', $comparison->image_url))
                                                <img src="{{ $comparison->image_url }}" alt="" width="56" height="56" class="rounded" style="object-fit: cover;" loading="lazy" referrerpolicy="no-referrer">
                                            @endif
                                            <div>
                                                <div class="fs-12 fw-semibold text-wrap">{{ $comparison->listing_title ?? '-' }}</div>
                                                <div class="text-muted fs-11">
                                                    {{ implode(' · ', array_filter([
                                                        $comparison->item_condition,
                                                        $comparison->shipping_cost === null ? null : ((float) $comparison->shipping_cost > 0 ? 'Shipping $' . number_format($comparison->shipping_cost, 2) : 'Free shipping'),
                                                        $comparison->available_quantity === null ? null : $comparison->available_quantity . ' available',
                                                        $comparison->item_location,
                                                    ])) }}
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        {{ $comparison->competitor_seller }}
                                        @if($comparison->seller_feedback_pct !== null)
                                            <div class="text-muted fs-11">{{ (float) $comparison->seller_feedback_pct }}% positive{{ $comparison->seller_feedback_score === null ? '' : ' (' . number_format($comparison->seller_feedback_score) . ')' }}</div>
                                        @endif
                                    </td>
                                    <td>${{ number_format($comparison->competitor_price, 2) }} <span class="text-muted fs-11">{{ $comparison->currency }}</span></td>
                                    <td>{{ $soldByRank[$comparison->rank] ?? 'not reported' }}</td>
                                    <td>{{ $comparison->captured_at ? $comparison->captured_at->format('M d, Y H:i') : '-' }}</td>
                                    <td>
                                        @if($comparison->listing_url && preg_match('#^https?://#i', $comparison->listing_url))
                                            <a href="{{ $comparison->listing_url }}" target="_blank" rel="noopener noreferrer">Open on eBay</a>
                                        @else
                                            <span class="text-muted">-</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center py-4 text-muted">No competitor prices captured yet for this product.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Reading history (paginated) -->
    <div class="col-12 mt-3 mb-4">
        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Reading history (last {{ $range }} days)</h5></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>Captured</th><th>Rank</th><th>Seller</th><th>Price</th><th>Units sold (est.)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($readings as $reading)
                                <tr>
                                    <td>{{ $reading->captured_at->format('M d, Y H:i') }}</td>
                                    <td>{{ $reading->rank }}</td>
                                    <td>{{ $reading->competitor_seller }}</td>
                                    <td>${{ number_format($reading->price, 2) }} <span class="text-muted fs-11">{{ $reading->currency }}</span></td>
                                    <td>{{ $reading->sold_quantity ?? 'not reported' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center py-4 text-muted">No readings in the last {{ $range }} days.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer d-flex align-items-center justify-content-between">
                <div class="text-muted fs-12">
                    Showing {{ $readings->firstItem() ?? 0 }} to {{ $readings->lastItem() ?? 0 }} of {{ $readings->total() }} readings
                </div>
                <div>{{ $readings->links('pagination::bootstrap-5') }}</div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        var labels = {{ \Illuminate\Support\Js::from($charts['labels']) }};
        var priceSeries = {{ \Illuminate\Support\Js::from($charts['price']) }};
        var unitsData = {{ \Illuminate\Support\Js::from($charts['units']) }};
        var ourPrice = {{ \Illuminate\Support\Js::from($summary['our_price']) }};

        if (document.getElementById('priceChart') && priceSeries.length) {
            var series = priceSeries.slice();
            if (ourPrice !== null) {
                series.push({ name: 'Our price (current)', data: labels.map(function () { return ourPrice; }) });
            }
            new ApexCharts(document.getElementById('priceChart'), {
                chart: { type: 'line', height: 320, toolbar: { show: false }, zoom: { enabled: false } },
                series: series,
                xaxis: { categories: labels, tickAmount: Math.min(labels.length, 8), labels: { rotate: -45 } },
                yaxis: { labels: { formatter: function (v) { return v === null ? '' : '$' + Number(v).toFixed(2); } } },
                stroke: { width: 2, curve: 'straight', dashArray: series.map(function (s, i) { return (ourPrice !== null && i === series.length - 1) ? 6 : 0; }) },
                markers: { size: 3 },
                tooltip: { y: { formatter: function (v) { return v === null ? 'no reading' : '$' + Number(v).toFixed(2); } } },
                legend: { position: 'bottom' },
                noData: { text: 'No data' }
            }).render();
        }

        if (document.getElementById('unitsChart')) {
            new ApexCharts(document.getElementById('unitsChart'), {
                chart: { type: 'bar', height: 320, toolbar: { show: false } },
                series: [{ name: 'Units per day (est.)', data: unitsData }],
                xaxis: { categories: labels, tickAmount: Math.min(labels.length, 8), labels: { rotate: -45 } },
                yaxis: { labels: { formatter: function (v) { return Number(v).toFixed(1); } } },
                dataLabels: { enabled: false },
                tooltip: { y: { formatter: function (v) { return v === null ? 'unknown' : Number(v).toFixed(2) + ' units'; } } }
            }).render();
        }
    });
</script>
@endpush
