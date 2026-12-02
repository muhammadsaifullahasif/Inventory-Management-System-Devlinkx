<?php

namespace App\Console\Commands;

use App\Models\ProductDemandScore;
use App\Models\ProductMarketMetric;
use App\Models\ProductPriceSnapshot;
use App\Services\MarketResearch\DemandMetrics;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Computes the cached demand metrics (velocity, trend, demand score) for every product that has
 * recent price snapshots. The Market Research page only reads the result; it never recomputes.
 * Products whose snapshots have all aged out are refreshed too, so their metrics fall back to
 * "not enough history" rather than going stale.
 */
class ComputeMarketMetrics extends Command
{
    protected $signature = 'market-metrics:compute {--product= : Only this product id}';

    protected $description = 'Compute and cache Market Research demand metrics from price snapshots';

    private const CHUNK = 100;
    private const WINDOW_DAYS = 30;

    public function handle(): int
    {
        $metrics = new DemandMetrics(config('market_research.demand'));
        $now = now();
        $since = $now->copy()->subDays(self::WINDOW_DAYS);

        if ($only = $this->option('product')) {
            $ids = [(int) $only];
        } else {
            $ids = ProductPriceSnapshot::query()->where('captured_at', '>=', $since)->distinct()->pluck('product_id')
                ->merge(ProductMarketMetric::query()->pluck('product_id'))
                ->unique()->values()->all();
        }

        $done = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $snapshots = ProductPriceSnapshot::query()
                ->whereIn('product_id', $chunk)
                ->where('captured_at', '>=', $since)
                ->whereNotNull('channel_item_id')
                ->orderBy('captured_at')
                ->get(['product_id', 'channel_item_id', 'price', 'sold_quantity', 'captured_at'])
                ->groupBy('product_id');

            // One commit per chunk instead of one per row.
            DB::transaction(function () use ($chunk, $snapshots, $metrics, $now, &$done) {
                foreach ($chunk as $productId) {
                    $listings = ($snapshots[$productId] ?? collect())
                        ->groupBy('channel_item_id')
                        ->map(fn ($rows) => $rows->map(fn ($row) => [
                            'captured_at' => $row->captured_at, // Carbon: an exact instant, whatever the app time zone is
                            'sold_quantity' => $row->sold_quantity,
                            'price' => $row->price,
                        ])->all())
                        ->all();

                    $result = $metrics->forProduct($listings, $now);

                    ProductMarketMetric::updateOrCreate(['product_id' => $productId], [
                        'units_per_day_7d' => $result['units_per_day_7d'],
                        'units_per_day_30d' => $result['units_per_day_30d'],
                        'units_30d' => $result['units_30d'],
                        'trend' => $result['trend'],
                        'trend_recent_units' => $result['trend_recent_units'],
                        'trend_earlier_units' => $result['trend_earlier_units'],
                        'price_volatility_pct' => $result['price_volatility_pct'],
                        'demand_score' => $result['demand_score'],
                        // Carbon 3 builds timestamps in UTC; store in the app time zone like every other date.
                        'last_sale_at' => $result['last_sale_at'] !== null
                            ? Carbon::createFromTimestamp($result['last_sale_at'], config('app.timezone'))
                            : null,
                        'listings_tracked' => $result['listings_tracked'],
                        'computed_at' => $now,
                    ]);

                    // Daily history for the week-over-week demand alert.
                    if ($result['demand_score'] !== null) {
                        ProductDemandScore::updateOrCreate(
                            ['product_id' => $productId, 'recorded_on' => $now->toDateString()],
                            ['score' => $result['demand_score']]
                        );
                    }
                    $done++;
                }
            });
        }

        $this->info('[' . $now->toDateTimeString() . "] Market metrics computed for {$done} product(s).");

        return self::SUCCESS;
    }
}
