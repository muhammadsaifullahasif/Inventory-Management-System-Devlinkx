<?php

namespace App\Http\Controllers;

use App\Exports\ReportExport;
use App\Models\Brand;
use App\Models\Category;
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
        $this->middleware(PermissionMiddleware::using('export market-research'), ['only' => ['export']]);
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

    public function export(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $rows = $this->buildQuery($request)->get();

        $data = $rows->map(fn ($row) => [
            'product_name' => $row->name,
            'our_price' => $row->price,
            'competitor_seller' => $row->competitor_seller,
            'competitor_price' => $row->competitor_price,
            'currency' => $row->currency,
            'items_sold_last_month' => $row->items_sold_last_month,
            'rank' => $row->rank,
            'captured_at' => $row->captured_at,
        ])->toArray();

        $columns = [
            'product_name' => ['label' => 'Product'],
            'our_price' => ['label' => 'Our Price', 'format' => 'currency'],
            'competitor_seller' => ['label' => 'Competitor'],
            'competitor_price' => ['label' => 'Competitor Price', 'format' => 'currency'],
            'items_sold_last_month' => ['label' => 'Units Sold'],
            'rank' => ['label' => 'Rank'],
            'captured_at' => ['label' => 'Captured At', 'format' => 'date'],
        ];

        $export = new ReportExport($data, $columns, array_keys($columns), 'Market Research');

        return Excel::download($export, 'market-research_' . date('Y-m-d_His') . '.xlsx');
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
