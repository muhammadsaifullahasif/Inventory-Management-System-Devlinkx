<?php

namespace App\Services\MarketResearch;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Demand velocity, trend and score, computed ONLY from our own snapshots of eBay's estimated
 * cumulative sold counts (product_price_snapshots). Pure: no database, no HTTP, no clock
 * (the caller passes "now"), no framework.
 *
 * Snapshot shape (per tracked listing, i.e. per channel_item_id):
 *   ['captured_at' => DateTimeInterface|int(unix)|string, 'sold_quantity' => ?int, 'price' => ?numeric]
 * Timestamps are compared as instants, so wall-clock zones and DST never shift a result. A string
 * without an explicit offset is read as UTC; strings with one ("...-08:00", "...Z") are honoured.
 *
 * UNITS PER DAY (7 and 30 day windows)
 *   Snapshots with a null sold_quantity are ignored. Inside the window, a drop in the counter (reset
 *   or replaced listing) ends the current run of snapshots; the pair across the drop is discarded,
 *   never extrapolated. Per listing: rate = sum(latest - earliest of each run) / sum(days of each run),
 *   using only runs spanning at least 24 hours. No such run => null ("Not enough history yet"), never 0.
 *   A product's rate is the sum over its tracked listings that have a rate.
 *
 * TREND (30 day window, two 15 day halves)
 *   Units are attributed to the time between two consecutive snapshots in proportion to the overlap,
 *   then scaled to a full half. Each half needs at least 24 hours of observed coverage and the two halves
 *   together at least trend_min_units units, otherwise null. Recent > earlier by more than
 *   trend_threshold_pct => rising; lower by more than that => falling; otherwise stable.
 *
 * DEMAND SCORE (0-100) = 100 x weighted average of four components, each scaled 0..1:
 *   volume          (30%)  min(1, estimated units / 30 days / volume_target_units_30d)
 *   velocity        (30%)  min(1, units per day (7d, else 30d) / velocity_target_per_day)
 *   price stability (20%)  1 - min(1, average per-listing price volatility % / volatility_cap_pct)
 *   recency         (20%)  1 - min(1, days since the last observed sale / recency_days)
 *   A component that cannot be known (for example price stability with fewer than two price readings)
 *   is left out and the remaining weights are re-scaled, so unknown data never counts as zero.
 *   No velocity at all => score null. Weights and targets come from config/market_research.php.
 */
class DemandMetrics
{
    public const TREND_RISING = 'rising';
    public const TREND_FALLING = 'falling';
    public const TREND_STABLE = 'stable';

    public const DAY = 86400;
    public const MIN_SPAN_SECONDS = 86400;   // "at least 24 hours apart"
    public const TREND_WINDOW_DAYS = 30;

    public const DEFAULTS = [
        'weights' => ['volume' => 30, 'velocity' => 30, 'price_stability' => 20, 'recency' => 20],
        'volume_target_units_30d' => 90,
        'velocity_target_per_day' => 3.0,
        'volatility_cap_pct' => 50,
        'recency_days' => 30,
        'trend_min_units' => 10,
        'trend_threshold_pct' => 20,
    ];

    private array $cfg;

    public function __construct(?array $config = null, private ?PriceStatistics $statistics = null)
    {
        $this->cfg = array_replace_recursive(self::DEFAULTS, $config ?? []);
        $this->statistics ??= new PriceStatistics();
    }

    /**
     * Everything for one product.
     *
     * @param  array<string, array>  $listings  channel_item_id => snapshots
     * @return array{
     *   units_per_day_7d:?float, units_per_day_30d:?float, units_30d:?float,
     *   trend:?string, trend_recent_units:?float, trend_earlier_units:?float,
     *   price_volatility_pct:?float, last_sale_at:?int, listings_tracked:int, demand_score:?int
     * }
     */
    public function forProduct(array $listings, DateTimeInterface|int|string $now): array
    {
        $now = $this->timestamp($now);

        $rate7 = $rate30 = null;
        $recent = $earlier = null;
        $volatilities = [];
        $lastSale = null;
        $tracked = 0;

        foreach ($listings as $snapshots) {
            $points = $this->points($snapshots);
            if (!$points) {
                continue;
            }
            $tracked++;

            $rate7 = $this->add($rate7, $this->unitsPerDay($points, $now, 7));
            $rate30 = $this->add($rate30, $this->unitsPerDay($points, $now, 30));

            $trend = $this->halves($points, $now);
            if ($trend) {
                $recent = ($recent ?? 0.0) + $trend['recent'];
                $earlier = ($earlier ?? 0.0) + $trend['earlier'];
            }

            if (($sale = $this->lastSale($points, $now)) !== null) {
                $lastSale = max($lastSale ?? 0, $sale);
            }

            if (($vol = $this->volatility($points, $now)) !== null) {
                $volatilities[] = $vol;
            }
        }

        $volatility = $volatilities ? round(array_sum($volatilities) / count($volatilities), 2) : null;
        $units30 = $rate30 !== null ? round($rate30 * 30, 2) : null;

        return [
            'units_per_day_7d' => $rate7 !== null ? round($rate7, 2) : null,
            'units_per_day_30d' => $rate30 !== null ? round($rate30, 2) : null,
            'units_30d' => $units30,
            'trend' => $this->classify($recent, $earlier),
            'trend_recent_units' => $recent !== null ? round($recent, 2) : null,
            'trend_earlier_units' => $earlier !== null ? round($earlier, 2) : null,
            'price_volatility_pct' => $volatility,
            'last_sale_at' => $lastSale,
            'listings_tracked' => $tracked,
            'demand_score' => $this->score($rate7, $rate30, $volatility, $lastSale, $now),
        ];
    }

    /**
     * Units per day over the last $windowDays for ONE listing, or null when there is not enough history.
     */
    public function listingUnitsPerDay(array $snapshots, DateTimeInterface|int|string $now, int $windowDays): ?float
    {
        $rate = $this->unitsPerDay($this->points($snapshots), $this->timestamp($now), $windowDays);

        return $rate === null ? null : round($rate, 2);
    }

    /**
     * Trend for ONE listing: rising / falling / stable, or null when there is not enough data or too few units.
     */
    public function listingTrend(array $snapshots, DateTimeInterface|int|string $now): ?string
    {
        $halves = $this->halves($this->points($snapshots), $this->timestamp($now));

        return $halves ? $this->classify($halves['recent'], $halves['earlier']) : null;
    }

    // ------------------------------------------------------------------ internals

    /** @return list<array{t:int, sold:int, price:?float}> usable points, oldest first */
    private function points(array $snapshots): array
    {
        $points = [];
        foreach ($snapshots as $snap) {
            $sold = $snap['sold_quantity'] ?? null;
            if ($sold === null || !is_numeric($sold) || $sold < 0 || !isset($snap['captured_at'])) {
                continue; // null = eBay did not report it; not the same as 0
            }
            $price = $snap['price'] ?? null;
            $points[] = [
                't' => $this->timestamp($snap['captured_at']),
                'sold' => (int) $sold,
                'price' => is_numeric($price) ? (float) $price : null,
            ];
        }
        usort($points, fn ($a, $b) => $a['t'] <=> $b['t']);

        return $points;
    }

    private function timestamp(DateTimeInterface|int|string $value): int
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->getTimestamp(),
            is_int($value) => $value,
            default => (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp(),
        };
    }

    private function add(?float $total, ?float $value): ?float
    {
        return $value === null ? $total : ($total ?? 0.0) + $value;
    }

    /** Points whose time is inside [now - days, now]. */
    private function inWindow(array $points, int $now, int $days): array
    {
        $from = $now - $days * self::DAY;

        return array_values(array_filter($points, fn ($p) => $p['t'] >= $from && $p['t'] <= $now));
    }

    private function unitsPerDay(array $points, int $now, int $windowDays): ?float
    {
        $units = 0;
        $seconds = 0;

        foreach ($this->runs($this->inWindow($points, $now, $windowDays)) as $run) {
            $first = $run[0];
            $last = $run[count($run) - 1];
            $span = $last['t'] - $first['t'];

            if (count($run) >= 2 && $span >= self::MIN_SPAN_SECONDS) {
                $units += $last['sold'] - $first['sold'];
                $seconds += $span;
            }
        }

        return $seconds > 0 ? $units / ($seconds / self::DAY) : null;
    }

    /**
     * Splits points into runs of a non-decreasing counter. A drop starts a new run, so the pair
     * across the drop is discarded.
     *
     * @return list<list<array>>
     */
    private function runs(array $points): array
    {
        $runs = [];
        $current = [];

        foreach ($points as $point) {
            if ($current && $point['sold'] < $current[count($current) - 1]['sold']) {
                $runs[] = $current;
                $current = [];
            }
            $current[] = $point;
        }
        if ($current) {
            $runs[] = $current;
        }

        return $runs;
    }

    /**
     * Units and observed days between $from and $to, attributing each snapshot pair's units evenly across
     * the time between the two snapshots. Pairs across a counter drop are skipped.
     *
     * @return array{units:float, days:float}
     */
    private function unitsBetween(array $points, int $from, int $to): array
    {
        $units = 0.0;
        $seconds = 0;

        for ($i = 1, $n = count($points); $i < $n; $i++) {
            [$a, $b] = [$points[$i - 1], $points[$i]];
            $span = $b['t'] - $a['t'];
            $delta = $b['sold'] - $a['sold'];
            $overlap = min($b['t'], $to) - max($a['t'], $from);

            if ($span <= 0 || $delta < 0 || $overlap <= 0) {
                continue;
            }
            $units += $delta * $overlap / $span;
            $seconds += $overlap;
        }

        return ['units' => $units, 'days' => $seconds / self::DAY];
    }

    /** @return ?array{recent:float, earlier:float} units per half, scaled to a full half */
    private function halves(array $points, int $now): ?array
    {
        $halfDays = self::TREND_WINDOW_DAYS / 2;
        $mid = $now - (int) ($halfDays * self::DAY);
        $start = $now - self::TREND_WINDOW_DAYS * self::DAY;

        $recent = $this->unitsBetween($points, $mid, $now);
        $earlier = $this->unitsBetween($points, $start, $mid);

        if ($recent['days'] < 1 || $earlier['days'] < 1) {
            return null; // less than 24 hours observed in one of the halves
        }

        return [
            'recent' => $recent['units'] / $recent['days'] * $halfDays,
            'earlier' => $earlier['units'] / $earlier['days'] * $halfDays,
        ];
    }

    private function classify(?float $recent, ?float $earlier): ?string
    {
        if ($recent === null || $earlier === null) {
            return null;
        }
        if ($recent + $earlier < (float) $this->cfg['trend_min_units']) {
            return null; // too few units to call a direction
        }

        $factor = (float) $this->cfg['trend_threshold_pct'] / 100;

        return match (true) {
            round($recent, 6) > round($earlier * (1 + $factor), 6) => self::TREND_RISING,
            round($recent, 6) < round($earlier * (1 - $factor), 6) => self::TREND_FALLING,
            default => self::TREND_STABLE,
        };
    }

    /** Time of the most recent snapshot at which the counter had gone up, inside the 30 day window. */
    private function lastSale(array $points, int $now): ?int
    {
        $points = $this->inWindow($points, $now, 30);
        $last = null;

        for ($i = 1, $n = count($points); $i < $n; $i++) {
            if ($points[$i]['sold'] > $points[$i - 1]['sold']) {
                $last = $points[$i]['t'];
            }
        }

        return $last;
    }

    /** Price volatility % of one listing's readings in the 30 day window; null with fewer than two. */
    private function volatility(array $points, int $now): ?float
    {
        $prices = array_values(array_filter(
            array_column($this->inWindow($points, $now, 30), 'price'),
            fn ($p) => $p !== null
        ));

        return count($prices) >= 2 ? $this->statistics->calculate($prices)['volatility_pct'] : null;
    }

    private function score(?float $rate7, ?float $rate30, ?float $volatility, ?int $lastSale, int $now): ?int
    {
        $velocity = $rate7 ?? $rate30;
        $volumeRate = $rate30 ?? $rate7;
        if ($velocity === null || $volumeRate === null) {
            return null;
        }

        $components = [
            'volume' => min(1.0, $volumeRate * 30 / max(1.0, (float) $this->cfg['volume_target_units_30d'])),
            'velocity' => min(1.0, $velocity / max(0.0001, (float) $this->cfg['velocity_target_per_day'])),
            'recency' => $lastSale === null
                ? 0.0
                : 1 - min(1.0, max(0.0, ($now - $lastSale) / self::DAY) / max(1.0, (float) $this->cfg['recency_days'])),
        ];
        if ($volatility !== null) {
            $components['price_stability'] = 1 - min(1.0, $volatility / max(1.0, (float) $this->cfg['volatility_cap_pct']));
        }

        $weighted = 0.0;
        $weights = 0.0;
        foreach ($components as $name => $value) {
            $w = max(0.0, (float) ($this->cfg['weights'][$name] ?? 0));
            $weighted += $w * max(0.0, min(1.0, $value));
            $weights += $w;
        }

        return $weights > 0 ? (int) max(0, min(100, round($weighted / $weights * 100))) : null;
    }
}
