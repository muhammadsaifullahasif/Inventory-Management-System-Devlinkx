<?php

namespace Tests\Feature\MarketResearch;

use App\Models\Product;
use App\Models\ProductPriceComparison;
use App\Models\ProductPriceSnapshot;
use App\Services\Ebay\EbayBrowseClient;
use App\Services\Ebay\PriceComparisonService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesMessagingTables;
use Tests\TestCase;

/**
 * Phase 1 of Market Research: every comparison run appends snapshots while the
 * "latest" table keeps behaving as before. The eBay API is always faked.
 */
class PriceSnapshotTest extends TestCase
{
    use CreatesMessagingTables;

    protected function setUp(): void
    {
        parent::setUp();

        // Stand-ins for products / product_metas / sales_channels (the full migration set targets MySQL).
        $this->createMessagingTables();

        Schema::table('products', function (Blueprint $t) {
            $t->timestamp('price_last_compared_at')->nullable();
            $t->timestamps();
        });

        Schema::create('product_price_comparisons', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('competitor_seller');
            $t->decimal('competitor_price', 10, 2);
            $t->string('currency', 10)->default('USD');
            $t->unsignedInteger('items_sold_last_month')->default(0);
            $t->string('channel_item_id')->nullable();
            $t->text('listing_url')->nullable();
            $t->unsignedTinyInteger('rank');
            $t->timestamp('captured_at');
            $t->timestamps();
            $t->unique(['product_id', 'rank']);
        });

        // The real migration, so the schema under test is the shipped one.
        (require database_path('migrations/2026_12_02_100000_create_product_price_snapshots_table.php'))->up();
        // The prune command also trims these.
        (require database_path('migrations/2026_12_02_130100_create_product_demand_scores_table.php'))->up();
        (require database_path('migrations/2026_12_02_130200_create_market_research_alerts_table.php'))->up();
    }

    private function product(): Product
    {
        // The stand-in products table has no timestamp columns, so insert directly.
        $id = DB::table('products')->insertGetId(['name' => 'Brake Pad Set']);

        return Product::find($id);
    }

    private function item(string $seller, string $price, ?int $sold, string $id): array
    {
        return [
            'itemId' => $id,
            'seller' => ['username' => $seller],
            'price' => ['value' => $price, 'currency' => 'USD'],
            'itemWebUrl' => "https://example.test/{$id}",
            'estimatedAvailabilities' => $sold === null ? [[]] : [['estimatedSoldQuantity' => $sold]],
        ];
    }

    private function service(array $items): PriceComparisonService
    {
        $browse = $this->createMock(EbayBrowseClient::class);
        $browse->method('searchActiveListings')->willReturn($items);
        $browse->method('searchByImage')->willReturn($items);

        return new PriceComparisonService($browse);
    }

    public function test_a_run_creates_one_snapshot_per_ranked_seller(): void
    {
        $product = $this->product();

        $count = $this->service([
            $this->item('alpha', '10.50', 40, '111'),
            $this->item('beta', '9.99', 90, '222'),
            $this->item('gamma', '12.00', null, '333'),
        ])->compareProduct($product);

        $this->assertSame(3, $count);
        $snapshots = ProductPriceSnapshot::where('product_id', $product->id)->orderBy('rank')->get();
        $this->assertCount(3, $snapshots);

        $this->assertSame('beta', $snapshots[0]->competitor_seller);
        $this->assertSame(1, $snapshots[0]->rank);
        $this->assertSame('9.99', $snapshots[0]->price);
        $this->assertSame(90, $snapshots[0]->sold_quantity);
        $this->assertSame('222', $snapshots[0]->channel_item_id);

        // eBay sent no sold figure for gamma: NULL, not 0.
        $gamma = $snapshots->firstWhere('competitor_seller', 'gamma');
        $this->assertNull($gamma->sold_quantity);

        $this->assertSame(
            $snapshots->first()->captured_at->toDateTimeString(),
            ProductPriceComparison::where('product_id', $product->id)->first()->captured_at->toDateTimeString()
        );
    }

    public function test_repeated_runs_accumulate_snapshots_but_replace_the_latest_table(): void
    {
        $product = $this->product();
        $service = $this->service([
            $this->item('alpha', '10.00', 5, '111'),
            $this->item('beta', '11.00', 8, '222'),
        ]);

        $service->compareProduct($product);
        $this->travel(1)->hour();
        $service->compareProduct($product);
        $this->travel(1)->hour();
        $service->compareProduct($product);

        $this->assertSame(6, ProductPriceSnapshot::where('product_id', $product->id)->count());
        $this->assertSame(3, ProductPriceSnapshot::where('competitor_seller', 'alpha')->distinct('captured_at')->count('captured_at'));
        // Latest table: still just the current run.
        $this->assertSame(2, ProductPriceComparison::where('product_id', $product->id)->count());
        $this->assertSame(3, $product->priceSnapshots()->where('rank', 1)->count());
    }

    /** A browse client whose search results carry no sold counts (as in production) and whose getItem knows them. */
    private function serviceWithItemLookups(array $items, array $soldByItemId, ?array &$calls = null): PriceComparisonService
    {
        $calls = [];
        $browse = $this->createMock(EbayBrowseClient::class);
        $browse->method('searchActiveListings')->willReturn($items);
        $browse->method('searchByImage')->willReturn($items);
        $browse->method('getItem')->willReturnCallback(function (string $id) use ($soldByItemId, &$calls) {
            $calls[] = $id;

            return isset($soldByItemId[$id]) ? ['estimatedAvailabilities' => [['estimatedSoldQuantity' => $soldByItemId[$id]]]] : null;
        });

        return new PriceComparisonService($browse);
    }

    private function searchResults(): array
    {
        return [
            $this->item('alpha', '10.00', null, 'A1'),
            $this->item('alpha', '11.00', null, 'A2'),   // second listing of the same seller: not looked up
            $this->item('beta', '12.00', null, 'B1'),
            $this->item('gamma', '13.00', null, 'C1'),
        ];
    }

    public function test_sold_counts_are_fetched_per_item_when_the_search_has_none(): void
    {
        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 4, 'calls_per_hour' => 100]]);
        $product = $this->product();

        $this->serviceWithItemLookups($this->searchResults(), ['A1' => 10, 'B1' => 40, 'C1' => 25], $calls)->compareProduct($product);

        $this->assertSame(['A1', 'B1', 'C1'], $calls, 'one call per seller, in eBay result order');

        $snapshots = ProductPriceSnapshot::where('product_id', $product->id)->orderBy('rank')->get();
        $this->assertSame(['beta', 'gamma', 'alpha'], $snapshots->pluck('competitor_seller')->all(), 'ranked by units sold');
        $this->assertSame([40, 25, 10], $snapshots->pluck('sold_quantity')->all());
        $this->assertSame(40, ProductPriceComparison::where('product_id', $product->id)->where('rank', 1)->value('items_sold_last_month'));
    }

    public function test_lookups_are_capped_per_product_and_per_hour(): void
    {
        $product = $this->product();

        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 2, 'calls_per_hour' => 100]]);
        $this->serviceWithItemLookups($this->searchResults(), ['A1' => 10, 'B1' => 40, 'C1' => 25], $calls)->compareProduct($product);
        $this->assertCount(2, $calls, 'per product');

        // 2 used above; an hourly budget of 3 leaves exactly one more call
        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 4, 'calls_per_hour' => 3]]);
        $this->serviceWithItemLookups($this->searchResults(), ['A1' => 10, 'B1' => 40, 'C1' => 25], $calls)->compareProduct($product);
        $this->assertCount(1, $calls, 'per hour');
    }

    public function test_the_hourly_counter_counts_only_real_calls(): void
    {
        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 4, 'calls_per_hour' => 3]]);
        $product = $this->product();
        $key = 'ebay-sold-lookups:' . now()->format('YmdH');

        // three products, each with three candidate sellers: only 3 calls can ever be made
        foreach (range(1, 3) as $run) {
            $this->serviceWithItemLookups($this->searchResults(), ['A1' => 1, 'B1' => 2, 'C1' => 3])->compareProduct($product);
        }

        $this->assertSame(3, (int) \Illuminate\Support\Facades\Cache::get($key), 'skipped attempts must not push the counter past the budget');
    }

    public function test_a_failed_lookup_leaves_the_sold_count_unreported_and_the_run_succeeds(): void
    {
        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 4, 'calls_per_hour' => 100]]);
        $product = $this->product();

        $count = $this->serviceWithItemLookups($this->searchResults(), ['B1' => 40], $calls)->compareProduct($product);

        $this->assertSame(3, $count);
        $snapshots = ProductPriceSnapshot::where('product_id', $product->id)->get()->keyBy('competitor_seller');
        $this->assertSame(40, $snapshots['beta']->sold_quantity);
        $this->assertNull($snapshots['alpha']->sold_quantity, 'unknown, not 0');
        $this->assertNull($snapshots['gamma']->sold_quantity);
    }

    public function test_no_lookups_when_disabled_or_when_the_search_already_has_sold_counts(): void
    {
        $product = $this->product();

        config(['market_research.sold_lookup' => ['enabled' => false, 'max_per_product' => 4, 'calls_per_hour' => 100]]);
        $this->serviceWithItemLookups($this->searchResults(), ['A1' => 10], $calls)->compareProduct($product);
        $this->assertSame([], $calls);

        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 4, 'calls_per_hour' => 100]]);
        $withCounts = [$this->item('alpha', '10.00', 5, 'A1'), $this->item('beta', '12.00', 9, 'B1')];
        $this->serviceWithItemLookups($withCounts, [], $calls)->compareProduct($product);
        $this->assertSame([], $calls);
    }

    public function test_prune_removes_only_rows_older_than_the_retention_window(): void
    {
        $product = $this->product();
        $row = fn (string $when, string $seller) => ProductPriceSnapshot::create([
            'product_id' => $product->id, 'competitor_seller' => $seller, 'price' => '5.00',
            'currency' => 'USD', 'sold_quantity' => 1, 'rank' => 1, 'captured_at' => $when,
        ]);

        $row(now()->subDays(401)->toDateTimeString(), 'old');
        $row(now()->subDays(399)->toDateTimeString(), 'recent');
        $row(now()->toDateTimeString(), 'new');

        $this->artisan('price-snapshots:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(3, ProductPriceSnapshot::count());

        $this->artisan('price-snapshots:prune')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['recent', 'new'], ProductPriceSnapshot::pluck('competitor_seller')->all());
    }

    public function test_prune_honours_a_custom_window_and_rejects_a_too_short_one(): void
    {
        $product = $this->product();
        ProductPriceSnapshot::create([
            'product_id' => $product->id, 'competitor_seller' => 'x', 'price' => '5.00',
            'currency' => 'USD', 'rank' => 1, 'captured_at' => now()->subDays(100),
        ]);

        $this->artisan('price-snapshots:prune', ['--days' => 5])->assertFailed();
        $this->assertSame(1, ProductPriceSnapshot::count());

        $this->artisan('price-snapshots:prune', ['--days' => 60])->assertSuccessful();
        $this->assertSame(0, ProductPriceSnapshot::count());
    }
}
