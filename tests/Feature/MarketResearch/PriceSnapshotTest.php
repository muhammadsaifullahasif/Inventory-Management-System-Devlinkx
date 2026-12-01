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
