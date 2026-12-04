<?php

namespace Tests\Feature\MarketResearch;

use App\Jobs\CompareProductPriceJob;
use App\Models\Product;
use App\Models\ProductPriceComparison;
use App\Models\ProductPriceSnapshot;
use App\Services\Ebay\EbayApiClient;
use App\Services\Ebay\EbayBrowseClient;
use App\Services\Ebay\PriceComparisonService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesMessagingTables;
use Tests\TestCase;

/**
 * Phase 7: eBay failures never damage stored data. The eBay API is always faked.
 */
class ComparisonHardeningTest extends TestCase
{
    use CreatesMessagingTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMessagingTables();
        Schema::table('products', function (Blueprint $t) {
            $t->timestamp('price_last_compared_at')->nullable();
            $t->timestamps();
        });
        Schema::create('product_price_comparisons', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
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
        (require database_path('migrations/2026_12_04_110000_add_listing_details_to_product_price_comparisons_table.php'))->up();
        (require database_path('migrations/2026_12_02_100000_create_product_price_snapshots_table.php'))->up();

        $api = $this->createMock(EbayApiClient::class);
        $api->method('getApplicationToken')->willReturn('token');
        $this->app->instance(EbayBrowseClient::class, new EbayBrowseClient($api));
    }

    private function productId(): int
    {
        return DB::table('products')->insertGetId(['name' => 'Brake Pad Set']);
    }

    private function item(string $seller, ?string $price): array
    {
        return [
            'itemId' => "v1|{$seller}|0",
            'seller' => ['username' => $seller],
            'price' => $price === null ? [] : ['value' => $price, 'currency' => 'USD'],
        ];
    }

    private function run_job(int $productId): void
    {
        (new CompareProductPriceJob($productId))->handle($this->app->make(PriceComparisonService::class));
    }

    public function test_a_rate_limited_search_stores_nothing_and_pauses_later_jobs(): void
    {
        Http::fake(['*' => Http::response(['errors' => []], 429)]);
        $id = $this->productId();

        $this->run_job($id);
        $this->run_job($id);

        Http::assertSentCount(1);
        $this->assertTrue(Cache::has(CompareProductPriceJob::RATE_LIMIT_PAUSE_KEY));
        $this->assertSame(0, ProductPriceSnapshot::count());
        $this->assertNull(Product::find($id)->price_last_compared_at);
    }

    public function test_a_failed_search_leaves_the_previous_run_untouched(): void
    {
        Http::fake(['*item_summary/search*' => Http::sequence()
            ->push(['itemSummaries' => [$this->item('alpha', '10.00')]])
            ->push(['errors' => []], 500),
            '*' => Http::response([], 404),
        ]);
        $id = $this->productId();

        $this->run_job($id);
        $this->run_job($id);

        $this->assertSame(1, ProductPriceComparison::count());
        $this->assertSame(1, ProductPriceSnapshot::count());
    }

    public function test_a_rate_limit_during_sold_lookups_keeps_prices_and_leaves_sold_unknown(): void
    {
        config(['market_research.sold_lookup' => ['enabled' => true, 'max_per_product' => 4, 'calls_per_hour' => 100]]);
        Http::fake([
            '*item_summary/search*' => Http::response(['itemSummaries' => [$this->item('alpha', '10.00'), $this->item('beta', '11.00')]]),
            '*' => Http::response(['errors' => []], 429),
        ]);

        $this->run_job($this->productId());

        Http::assertSentCount(2); // the search and one lookup, then it stops
        $this->assertSame([null, null], ProductPriceSnapshot::pluck('sold_quantity')->all());
    }

    public function test_listings_without_a_price_are_not_recorded(): void
    {
        config(['market_research.sold_lookup.enabled' => false]);
        Http::fake(['*' => Http::response(['itemSummaries' => [$this->item('alpha', null), $this->item('beta', '11.00')]])]);

        $this->run_job($this->productId());

        $this->assertSame(['beta'], ProductPriceSnapshot::pluck('competitor_seller')->all());
    }

    public function test_the_job_is_unique_per_product(): void
    {
        $job = new CompareProductPriceJob(7);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('7', $job->uniqueId());
    }
}
