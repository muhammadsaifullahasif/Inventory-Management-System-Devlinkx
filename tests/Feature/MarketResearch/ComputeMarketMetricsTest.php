<?php

namespace Tests\Feature\MarketResearch;

use App\Models\ProductMarketMetric;
use App\Models\ProductPriceSnapshot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesMessagingTables;
use Tests\TestCase;

/**
 * Phase 4: the daily command turns snapshots into cached metrics. The page only reads them.
 */
class ComputeMarketMetricsTest extends TestCase
{
    use CreatesMessagingTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMessagingTables();
        Schema::table('products', function (Blueprint $t) {
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_02_100000_create_product_price_snapshots_table.php'))->up();
        (require database_path('migrations/2026_12_02_120000_create_product_market_metrics_table.php'))->up();
        (require database_path('migrations/2026_12_02_130100_create_product_demand_scores_table.php'))->up();

        Carbon::setTestNow('2026-06-30 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(): int
    {
        return DB::table('products')->insertGetId(['name' => 'Part']);
    }

    private function snapshot(int $productId, string $item, int $daysAgo, ?int $sold, string $price = '10.00'): void
    {
        ProductPriceSnapshot::create([
            'product_id' => $productId, 'competitor_seller' => 'seller-' . $item, 'channel_item_id' => $item,
            'price' => $price, 'currency' => 'USD', 'sold_quantity' => $sold, 'rank' => 1,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_it_caches_velocity_and_score_per_product(): void
    {
        $id = $this->product();
        $this->snapshot($id, 'A', 6, 100);
        $this->snapshot($id, 'A', 0, 160);
        $this->snapshot($id, 'B', 4, 0);
        $this->snapshot($id, 'B', 0, 20);

        $this->artisan('market-metrics:compute')->assertSuccessful();

        $m = ProductMarketMetric::where('product_id', $id)->firstOrFail();
        $this->assertSame('15.00', $m->units_per_day_7d);
        $this->assertSame('15.00', $m->units_per_day_30d);
        $this->assertSame(2, $m->listings_tracked);
        $this->assertGreaterThan(0, $m->demand_score);
        $this->assertLessThanOrEqual(100, $m->demand_score);
        $this->assertSame('2026-06-30 12:00:00', $m->last_sale_at->toDateTimeString());
        $this->assertSame('2026-06-30 12:00:00', $m->computed_at->toDateTimeString());
    }

    public function test_running_again_updates_the_row_instead_of_adding_one(): void
    {
        $id = $this->product();
        $this->snapshot($id, 'A', 6, 100);
        $this->snapshot($id, 'A', 0, 160);

        $this->artisan('market-metrics:compute')->assertSuccessful();
        $this->snapshot($id, 'A', 0, 220);   // another reading at the same moment, higher counter
        $this->artisan('market-metrics:compute')->assertSuccessful();

        $this->assertSame(1, ProductMarketMetric::count());
    }

    public function test_not_enough_history_is_stored_as_null_not_zero(): void
    {
        $id = $this->product();
        $this->snapshot($id, 'A', 0, 100);                 // a single reading
        $this->snapshot($id, 'B', 3, null);                // eBay reported no sold count
        $this->snapshot($id, 'B', 0, null);

        $this->artisan('market-metrics:compute')->assertSuccessful();

        $m = ProductMarketMetric::where('product_id', $id)->firstOrFail();
        $this->assertNull($m->units_per_day_7d);
        $this->assertNull($m->units_per_day_30d);
        $this->assertNull($m->trend);
        $this->assertNull($m->demand_score);
    }

    public function test_metrics_of_products_whose_snapshots_aged_out_are_reset(): void
    {
        $id = $this->product();
        $this->snapshot($id, 'A', 6, 100);
        $this->snapshot($id, 'A', 0, 160);
        $this->artisan('market-metrics:compute')->assertSuccessful();
        $this->assertNotNull(ProductMarketMetric::first()->units_per_day_7d);

        Carbon::setTestNow('2026-09-30 12:00:00');         // 3 months later, nothing newer than 30 days
        $this->artisan('market-metrics:compute')->assertSuccessful();

        $m = ProductMarketMetric::first();
        $this->assertNull($m->units_per_day_7d);
        $this->assertNull($m->demand_score);
        $this->assertSame('2026-09-30 12:00:00', $m->computed_at->toDateTimeString());
    }

    public function test_a_single_product_can_be_computed(): void
    {
        $a = $this->product();
        $b = $this->product();
        foreach ([$a, $b] as $id) {
            $this->snapshot($id, "I{$id}", 6, 0);
            $this->snapshot($id, "I{$id}", 0, 60);
        }

        $this->artisan('market-metrics:compute', ['--product' => $a])->assertSuccessful();

        $this->assertSame([$a], ProductMarketMetric::pluck('product_id')->all());
    }

    public function test_it_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command, 'market-metrics:compute'));

        $this->assertCount(1, $events);
        $this->assertSame('0 5 * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }
}
