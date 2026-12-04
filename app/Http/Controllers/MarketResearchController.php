<?php

namespace App\Http\Controllers;

use App\Exports\ReportExport;
use App\Models\Brand;
use App\Models\Category;
use App\Models\MarketResearchAlert;
use App\Models\Product;
use App\Models\Rack;
use App\Models\SalesChannel;
use App\Models\Warehouse;
use App\Models\MarketResearchSetting;
use App\Models\ProductMarketMetric;
use App\Models\ProductPriceSnapshot;
use App\Services\MarketResearch\ProductCostResolver;
use App\Services\MarketResearch\ProductMarketHistory;
use App\Services\MarketResearch\ProductMarketSummary;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Middleware\PermissionMiddleware;

class MarketResearchController extends Controller
{
    private const PRODUCT_SORT_COLUMNS = [
        'product_name' => 'name',
        'our_price' => 'price',
        'price_last_compared_at' => 'price_last_compared_at',
    ];

    private const COMPARISON_SORT_COLUMNS = [
        'rank' => 'product_price_comparisons.rank',
        'competitor_seller' => 'product_price_comparisons.competitor_seller',
        'competitor_price' => 'product_price_comparisons.competitor_price',
        'items_sold_last_month' => 'product_price_comparisons.items_sold_last_month',
        'captured_at' => 'product_price_comparisons.captured_at',
    ];

    public function __construct()
    {
        $this->middleware(PermissionMiddleware::using('view market-research'), ['only' => ['index', 'show']]);
        $this->middleware(PermissionMiddleware::using('export market-research'), ['only' => ['export', 'exportHistory']]);
    }

    public function index(Request $request, ProductMarketSummary $summary, ProductCostResolver $costResolver)
    {
        $sortBy = self::PRODUCT_SORT_COLUMNS[$request->get('sort_by')] ?? 'price_last_compared_at';
        $sortOrder = $request->get('sort_order') === 'asc' ? 'asc' : 'desc';
        $perPage = (int) $request->get('per_page', 15);

        $products = Product::query()
            ->whereHas('priceComparisons')
            ->with(['priceComparisons' => fn ($q) => $q->orderBy('rank'), 'category', 'brand'])
            ->catalogFilter($request)
            ->orderBy($sortBy, $sortOrder)
            ->paginate($perPage)
            ->withQueryString();

        $costs = $costResolver->forProducts($products->getCollection()->pluck('id')->all());
        $profitSettings = MarketResearchSetting::current()->toCalculatorSettings();

        $summaries = $products->getCollection()
            ->mapWithKeys(fn (Product $product) => [
                $product->id => $summary->forProduct($product, $costs[$product->id] ?? null, $profitSettings),
            ]);

        return view('market-research.index', array_merge(
            [
                'products' => $products,
                'summaries' => $summaries,
                'demand' => ProductMarketMetric::query()
                    ->whereIn('product_id', $products->getCollection()->pluck('id'))->get()->keyBy('product_id'),
                'demandWeights' => config('market_research.demand.weights'),
                'recentAlerts' => MarketResearchAlert::query()
                    ->whereHas('product', fn ($q) => $q->where('delete_status', '0'))
                    ->with('product:id,name')
                    ->orderByDesc('triggered_at')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(),
                'categoryIds' => array_filter((array) $request->get('category_id', [])),
                'brandIds' => array_filter((array) $request->get('brand_id', [])),
            ],
            $this->filterOptions()
        ));
    }

    public function show(
        Request $request,
        Product $product,
        ProductMarketSummary $summary,
        ProductCostResolver $costResolver,
        ProductMarketHistory $history
    ) {
        abort_if((string) $product->delete_status === '1', 404);

        $range = ProductMarketHistory::normalizeRange($request->query('range'));

        $product->load(['priceComparisons' => fn ($q) => $q->orderBy('rank'), 'category', 'brand']);

        // The latest-competitors table stores 0 when eBay sent no sold count; the snapshot of the same run
        // keeps NULL for "not reported", so the page reads the figure from there.
        $latestRun = $product->priceComparisons->max('captured_at');
        $soldByRank = $latestRun
            ? ProductPriceSnapshot::where('product_id', $product->id)->where('captured_at', $latestRun)->pluck('sold_quantity', 'rank')
            : collect();

        return view('market-research.show', [
            'soldByRank' => $soldByRank,
            'product' => $product,
            'range' => $range,
            'ranges' => ProductMarketHistory::RANGES,
            'summary' => $summary->forProduct(
                $product,
                $costResolver->forProducts([$product->id])[$product->id] ?? null,
                MarketResearchSetting::current()->toCalculatorSettings()
            ),
            'metric' => ProductMarketMetric::where('product_id', $product->id)->first(),
            'charts' => $history->charts($product->id, $range),
            'readings' => $history->readings($product->id, $range),
            'demandWeights' => config('market_research.demand.weights'),
        ]);
    }

    /** Every stored reading for one product; ?range=7|30|90 limits it, otherwise all retained history. */
    public function exportHistory(Request $request, Product $product)
    {
        abort_if((string) $product->delete_status === '1', 404);

        $range = (int) $request->query('range');

        $data = ProductPriceSnapshot::query()
            ->where('product_id', $product->id)
            ->when(in_array($range, ProductMarketHistory::RANGES, true), fn ($q) => $q->where('captured_at', '>=', now()->startOfDay()->subDays($range - 1)))
            ->orderByDesc('captured_at')
            ->orderBy('rank')
            ->get()
            ->map(fn (ProductPriceSnapshot $row) => [
                'product_name' => $product->name,
                // Pre-formatted: ReportExport's 'date' format would drop the time of day.
                'captured_at' => $row->captured_at->format('Y-m-d H:i'),
                'rank' => $row->rank,
                'competitor_seller' => $row->competitor_seller,
                'competitor_price' => $row->price,
                'currency' => $row->currency,
                'sold_quantity' => $row->sold_quantity ?? 'not reported',
                'channel_item_id' => $row->channel_item_id,
            ])->all();

        $columns = [
            'product_name' => ['label' => 'Product'],
            'captured_at' => ['label' => 'Captured At'],
            'rank' => ['label' => 'Rank'],
            'competitor_seller' => ['label' => 'Competitor'],
            'competitor_price' => ['label' => 'Competitor Price', 'format' => 'currency'],
            'currency' => ['label' => 'Currency'],
            'sold_quantity' => ['label' => 'Units sold (est.)'],
            'channel_item_id' => ['label' => 'Item ID'],
        ];

        return Excel::download(
            new ReportExport($data, $columns, array_keys($columns), 'Market Research History'),
            'market-research-history_' . $product->id . '_' . now()->format('Y-m-d_His') . '.xlsx'
        );
    }

    public function export(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $rows = $this->buildQuery($request)->get();

        $market = $this->marketColumns($rows->pluck('product_id')->unique()->values()->all());

        $data = $rows->map(fn ($row) => $market[$row->product_id] + [
            'product_name' => $row->name,
            'our_price' => $row->price,
            'competitor_seller' => $row->competitor_seller,
            'competitor_price' => $row->competitor_price,
            'currency' => $row->currency,
            'items_sold_last_month' => $row->items_sold_last_month,
            'rank' => $row->rank,
            'captured_at' => $row->captured_at,
            'listing_title' => $row->listing_title,
            'item_condition' => $row->item_condition,
            'shipping_cost' => $row->shipping_cost,
            'listing_url' => $row->listing_url,
        ])->toArray();

        $columns = [
            'product_name' => ['label' => 'Product'],
            'our_price' => ['label' => 'Our Price', 'format' => 'currency'],
            'competitor_seller' => ['label' => 'Competitor'],
            'competitor_price' => ['label' => 'Competitor Price', 'format' => 'currency'],
            'items_sold_last_month' => ['label' => 'Units Sold'],
            'rank' => ['label' => 'Rank'],
            'captured_at' => ['label' => 'Captured At', 'format' => 'date'],
            // Product-level figures, repeated on each of the product's competitor rows.
            'median_price' => ['label' => 'Median Price', 'format' => 'currency'],
            'position' => ['label' => 'Our Position'],
            'margin_pct' => ['label' => 'Margin % (at our price)', 'format' => 'decimal'],
            'velocity_7d' => ['label' => 'Units/Day 7d (est.)', 'format' => 'decimal'],
            'velocity_30d' => ['label' => 'Units/Day 30d (est.)', 'format' => 'decimal'],
            'trend' => ['label' => 'Trend'],
            'demand_score' => ['label' => 'Demand Score'],
            'listing_title' => ['label' => 'Listing Title'],
            'item_condition' => ['label' => 'Condition'],
            'shipping_cost' => ['label' => 'Shipping Cost'],
            'listing_url' => ['label' => 'Listing URL'],
        ];

        $export = new ReportExport($data, $columns, array_keys($columns), 'Market Research');

        return Excel::download($export, 'market-research_' . date('Y-m-d_His') . '.xlsx');
    }

    /** @return array<int, array> product id => the market columns of the export */
    private function marketColumns(array $productIds): array
    {
        $summary = app(ProductMarketSummary::class);
        $profitSettings = MarketResearchSetting::current()->toCalculatorSettings();
        $unknown = 'Not enough history yet';
        $columns = [];

        foreach (array_chunk($productIds, 500) as $chunk) {
            $costs = app(ProductCostResolver::class)->forProducts($chunk);
            $metrics = ProductMarketMetric::query()->whereIn('product_id', $chunk)->get()->keyBy('product_id');

            foreach (Product::query()->with('priceComparisons')->whereIn('id', $chunk)->get() as $product) {
                $result = $summary->forProduct($product, $costs[$product->id] ?? null, $profitSettings);
                $margin = $result['margin']['current'];
                $metric = $metrics[$product->id] ?? null;

                $columns[$product->id] = [
                    'median_price' => $result['stats']['median'],
                    'position' => $result['position'] ? ucfirst($result['position']) . ' median' : null,
                    'margin_pct' => $margin['cost_known'] ? $margin['margin_pct'] : 'Cost unknown',
                    'velocity_7d' => $metric?->units_per_day_7d ?? $unknown,
                    'velocity_30d' => $metric?->units_per_day_30d ?? $unknown,
                    'trend' => $metric?->trend ? ucfirst($metric->trend) : 'No trend yet',
                    'demand_score' => $metric?->demand_score ?? $unknown,
                ];
            }
        }

        return $columns;
    }

    private function buildQuery(Request $request)
    {
        $sortKey = $request->get('sort_by');

        $query = Product::query()
            ->join('product_price_comparisons', 'products.id', '=', 'product_price_comparisons.product_id')
            ->select('products.*', 'product_price_comparisons.*')
            ->catalogFilter($request);

        if (isset(self::COMPARISON_SORT_COLUMNS[$sortKey])) {
            $query->orderBy(self::COMPARISON_SORT_COLUMNS[$sortKey], $request->get('sort_order', 'desc'));
        } else {
            $query->orderBy(self::PRODUCT_SORT_COLUMNS[$sortKey] ?? 'price_last_compared_at', $request->get('sort_order', 'desc'));
        }

        return $query->orderBy('product_price_comparisons.rank');
    }

    private function filterOptions(): array
    {
        return [
            'categories' => Category::orderBy('name')->get(),
            'brands' => Brand::orderBy('name')->get(),
            'salesChannels' => SalesChannel::where('active_status', 1)->orderBy('name')->get(),
            'warehouses' => Warehouse::orderBy('name')->get(),
            'racks' => Rack::with('warehouse')->orderBy('name')->get(),
        ];
    }
}
