<?php

namespace App\Services\MarketResearch;

use App\Models\ProductPriceSnapshot;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read-side history for one product's detail page, built from product_price_snapshots.
 * Everything is aggregated in SQL (one query per listing and day), so the page cost does not depend
 * on how many readings there are. Days are the app time zone's calendar days, as the snapshots are stored.
 */
class ProductMarketHistory
{
    public const RANGES = [7, 30, 90];
    public const DEFAULT_RANGE = 30;
    public const MAX_PRICE_LINES = 8;
    public const READINGS_PER_PAGE = 15;

    public static function normalizeRange(mixed $value): int
    {
        return in_array((int) $value, self::RANGES, true) ? (int) $value : self::DEFAULT_RANGE;
    }

    /**
     * Chart data for the last $days days (including today).
     *
     * @return array{
     *   labels: list<string>,
     *   has_history: bool,
     *   price: list<array{name:string, data:list<?float>}>,
     *   units: list<?float>,
     *   has_units: bool
     * }
     *   price: one line per listing (the most-observed ones), the day's average price, null on days without a reading.
     *   units: estimated units sold per day, summed over listings; null on days no listing covers (unknown, not zero).
     */
    public function charts(int $productId, int $days): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $from = $today->subDays($days - 1);

        $labels = [];
        for ($d = $from; $d <= $today; $d = $d->addDay()) {
            $labels[] = $d->toDateString();
        }

        // One row per listing and day. A listing without an item id is identified by its seller.
        $rows = ProductPriceSnapshot::query()
            ->where('product_id', $productId)
            ->where('captured_at', '>=', $from)
            ->selectRaw('COALESCE(channel_item_id, competitor_seller) AS listing_key')
            ->selectRaw('MAX(competitor_seller) AS seller')
            ->selectRaw('DATE(captured_at) AS day')
            ->selectRaw('AVG(price) AS avg_price')
            ->selectRaw('MAX(sold_quantity) AS sold')
            ->groupByRaw('COALESCE(channel_item_id, competitor_seller), DATE(captured_at)')
            ->orderBy('day')
            ->get();

        $byListing = $rows->groupBy('listing_key');

        return [
            'labels' => $labels,
            'has_history' => $rows->isNotEmpty(),
            'price' => $this->priceSeries($byListing, $labels),
            'units' => $units = $this->unitsPerDay($byListing, $labels),
            'has_units' => count(array_filter($units, fn ($v) => $v !== null)) > 0,
        ];
    }

    /** Raw readings in the range, newest first. */
    public function readings(int $productId, int $days): LengthAwarePaginator
    {
        $from = CarbonImmutable::now()->startOfDay()->subDays($days - 1);

        return ProductPriceSnapshot::query()
            ->where('product_id', $productId)
            ->where('captured_at', '>=', $from)
            ->orderByDesc('captured_at')
            ->orderBy('rank')
            ->paginate(self::READINGS_PER_PAGE, ['id', 'competitor_seller', 'channel_item_id', 'price', 'currency', 'sold_quantity', 'rank', 'captured_at'], 'readings_page')
            ->withQueryString();
    }

    private function priceSeries($byListing, array $labels): array
    {
        $series = [];

        $top = $byListing->sortByDesc(fn ($rows) => $rows->count())->take(self::MAX_PRICE_LINES);
        $sellerCounts = $top->map(fn ($rows) => $rows->first()->seller)->countBy();

        foreach ($top as $key => $rows) {
            $seller = (string) $rows->first()->seller;
            // Two listings by one seller would share a name; tell them apart by the end of the item id.
            $name = $sellerCounts[$seller] > 1 ? $seller . ' …' . substr((string) $key, -4) : $seller;

            $perDay = $rows->mapWithKeys(fn ($r) => [$r->day => round((float) $r->avg_price, 2)]);

            $series[] = [
                'name' => $name,
                'data' => array_map(fn ($day) => $perDay[$day] ?? null, $labels),
            ];
        }

        return $series;
    }

    /**
     * Between two observation days of one listing the counter rose by N over G days: N / G units per day
     * are credited to each of those G days. A drop (reset or replaced listing) discards that pair.
     */
    private function unitsPerDay($byListing, array $labels): array
    {
        $totals = array_fill_keys($labels, null);

        foreach ($byListing as $rows) {
            $observed = $rows->filter(fn ($r) => $r->sold !== null)->values();

            for ($i = 1, $n = $observed->count(); $i < $n; $i++) {
                $a = $observed[$i - 1];
                $b = $observed[$i];
                $delta = (int) $b->sold - (int) $a->sold;
                $gap = CarbonImmutable::parse($a->day)->diffInDays(CarbonImmutable::parse($b->day));

                if ($delta < 0 || $gap < 1) {
                    continue;
                }

                $perDay = $delta / $gap;
                for ($step = 1; $step <= $gap; $step++) {
                    $day = CarbonImmutable::parse($a->day)->addDays($step)->toDateString();
                    if (array_key_exists($day, $totals)) {
                        $totals[$day] = ($totals[$day] ?? 0.0) + $perDay;
                    }
                }
            }
        }

        return array_map(fn ($v) => $v === null ? null : round($v, 2), array_values($totals));
    }
}
