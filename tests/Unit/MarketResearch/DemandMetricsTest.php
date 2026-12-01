<?php

namespace Tests\Unit\MarketResearch;

use App\Services\MarketResearch\DemandMetrics;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class DemandMetricsTest extends TestCase
{
    private const NOW = '2026-06-30 12:00:00'; // UTC

    /** A snapshot $daysAgo days before NOW (fractions allowed). */
    private function snap(float $daysAgo, ?int $sold, $price = 10): array
    {
        $at = (new DateTimeImmutable(self::NOW, new DateTimeZone('UTC')))->getTimestamp() - (int) round($daysAgo * 86400);

        return ['captured_at' => $at, 'sold_quantity' => $sold, 'price' => $price];
    }

    private function metrics(array $config = []): DemandMetrics
    {
        return new DemandMetrics($config);
    }

    // --------------------------------------------------------- units per day

    public function test_units_per_day_is_latest_minus_earliest_over_the_days_between(): void
    {
        $m = $this->metrics();
        $snaps = [$this->snap(6, 100), $this->snap(3, 130), $this->snap(0, 160)];

        $this->assertSame(10.0, $m->listingUnitsPerDay($snaps, self::NOW, 7));
        $this->assertSame(10.0, $m->listingUnitsPerDay($snaps, self::NOW, 30));
    }

    public function test_only_snapshots_inside_the_window_count_and_the_edge_is_inclusive(): void
    {
        $m = $this->metrics();
        $snaps = [$this->snap(20, 0), $this->snap(7, 70), $this->snap(0, 140)];

        // 7 day window starts exactly at the second snapshot: 70 units in 7 days
        $this->assertSame(10.0, $m->listingUnitsPerDay($snaps, self::NOW, 7));
        // 30 day window: 140 units in 20 days
        $this->assertSame(7.0, $m->listingUnitsPerDay($snaps, self::NOW, 30));
    }

    public function test_input_order_does_not_matter(): void
    {
        $snaps = [$this->snap(0, 160), $this->snap(6, 100), $this->snap(3, 130)];

        $this->assertSame(10.0, $this->metrics()->listingUnitsPerDay($snaps, self::NOW, 7));
    }

    public function test_null_sold_quantities_are_ignored_not_treated_as_zero(): void
    {
        $m = $this->metrics();

        $this->assertSame(10.0, $m->listingUnitsPerDay([$this->snap(6, 100), $this->snap(3, null), $this->snap(0, 160)], self::NOW, 7));
        // a null at the start must not look like "0 sold" and inflate the rate
        $this->assertSame(10.0, $m->listingUnitsPerDay([$this->snap(6, null), $this->snap(5, 100), $this->snap(0, 150)], self::NOW, 7));
        $this->assertNull($m->listingUnitsPerDay([$this->snap(6, null), $this->snap(0, null)], self::NOW, 7));
    }

    public function test_a_zero_rate_is_reported_as_zero_when_history_proves_it(): void
    {
        $this->assertSame(0.0, $this->metrics()->listingUnitsPerDay([$this->snap(5, 80), $this->snap(0, 80)], self::NOW, 7));
    }

    public function test_a_counter_reset_discards_the_pair_and_is_not_extrapolated(): void
    {
        $m = $this->metrics();
        // 100 -> 130 over 2 days, reset to 5, then 5 -> 25 over 2 days: (30 + 20) / 4 days
        $snaps = [$this->snap(6, 100), $this->snap(4, 130), $this->snap(3, 5), $this->snap(1, 25)];

        $this->assertSame(12.5, $m->listingUnitsPerDay($snaps, self::NOW, 7));
    }

    public function test_a_run_shorter_than_24_hours_after_a_reset_is_not_used(): void
    {
        $snaps = [$this->snap(6, 100), $this->snap(4, 130), $this->snap(3, 5), $this->snap(2.5, 9)];

        $this->assertSame(15.0, $this->metrics()->listingUnitsPerDay($snaps, self::NOW, 7)); // only the first run: 30 / 2
    }

    public function test_only_resets_means_no_rate(): void
    {
        $snaps = [$this->snap(6, 100), $this->snap(4, 50), $this->snap(2, 10), $this->snap(0, 1)];

        $this->assertNull($this->metrics()->listingUnitsPerDay($snaps, self::NOW, 7));
    }

    // ------------------------------------------------------ insufficient data

    public function test_insufficient_history_is_null_never_zero(): void
    {
        $m = $this->metrics();

        $this->assertNull($m->listingUnitsPerDay([], self::NOW, 7));
        $this->assertNull($m->listingUnitsPerDay([$this->snap(0, 100)], self::NOW, 7));
        $this->assertNull($m->listingUnitsPerDay([$this->snap(1 - 1 / 24 / 60, 100), $this->snap(0, 150)], self::NOW, 7), '23h59m apart');
        $this->assertSame(50.0, $m->listingUnitsPerDay([$this->snap(1, 100), $this->snap(0, 150)], self::NOW, 7), 'exactly 24h apart');
    }

    public function test_a_product_with_no_usable_listing_has_all_nulls(): void
    {
        $r = $this->metrics()->forProduct(['a' => [$this->snap(0, 100)], 'b' => []], self::NOW);

        $this->assertNull($r['units_per_day_7d']);
        $this->assertNull($r['units_per_day_30d']);
        $this->assertNull($r['units_30d']);
        $this->assertNull($r['trend']);
        $this->assertNull($r['demand_score']);
        $this->assertNull($r['last_sale_at']);
        $this->assertSame(1, $r['listings_tracked']);
    }

    public function test_a_product_sums_its_listings_and_skips_those_without_a_rate(): void
    {
        $r = $this->metrics()->forProduct([
            'a' => [$this->snap(6, 100), $this->snap(0, 160)],   // 10/day
            'b' => [$this->snap(4, 0), $this->snap(0, 20)],      // 5/day
            'c' => [$this->snap(0, 500)],                        // not enough history
        ], self::NOW);

        $this->assertSame(15.0, $r['units_per_day_7d']);
        $this->assertSame(450.0, $r['units_30d']);
        $this->assertSame(3, $r['listings_tracked']);
    }

    // ------------------------------------------------------------------ trend

    /** Snapshots at -30d, -15d and now with the given cumulative counters. */
    private function halves(int $start, int $mid, int $end): array
    {
        return [$this->snap(30, $start), $this->snap(15, $mid), $this->snap(0, $end)];
    }

    public function test_trend_directions(): void
    {
        $m = $this->metrics();

        $this->assertSame('rising', $m->listingTrend($this->halves(0, 10, 40), self::NOW));   // 10 -> 30
        $this->assertSame('falling', $m->listingTrend($this->halves(0, 30, 40), self::NOW));  // 30 -> 10
        $this->assertSame('stable', $m->listingTrend($this->halves(0, 10, 20), self::NOW));   // 10 -> 10
    }

    public function test_trend_thresholds_are_strictly_more_than_20_percent(): void
    {
        $m = $this->metrics();

        $this->assertSame('stable', $m->listingTrend($this->halves(0, 10, 22), self::NOW));  // +20% exactly
        $this->assertSame('rising', $m->listingTrend($this->halves(0, 10, 23), self::NOW));  // +30%
        $this->assertSame('stable', $m->listingTrend($this->halves(0, 10, 18), self::NOW));  // -20% exactly
        $this->assertSame('falling', $m->listingTrend($this->halves(0, 10, 17), self::NOW)); // -30%
    }

    public function test_trend_needs_a_minimum_number_of_units(): void
    {
        $this->assertNull($this->metrics()->listingTrend($this->halves(0, 2, 7), self::NOW), '7 units is below the default of 10');
        $this->assertSame('rising', $this->metrics(['trend_min_units' => 5])->listingTrend($this->halves(0, 2, 7), self::NOW));
        $this->assertNull($this->metrics()->listingTrend($this->halves(5, 5, 5), self::NOW), 'no sales at all is not a trend');
    }

    public function test_trend_needs_24_hours_of_data_in_each_half(): void
    {
        $m = $this->metrics();

        $this->assertNull($m->listingTrend([$this->snap(14, 0), $this->snap(0, 50)], self::NOW), 'nothing in the earlier half');
        $this->assertNull($m->listingTrend([$this->snap(30, 0), $this->snap(15.5, 40)], self::NOW), 'nothing in the recent half');
        $this->assertNull($m->listingTrend([$this->snap(30, null), $this->snap(0, null)], self::NOW));
    }

    public function test_trend_ignores_a_counter_reset_pair(): void
    {
        // earlier half: 0 -> 20; reset at the midpoint; recent half: 0 -> 20 => stable, not falling
        $snaps = [$this->snap(30, 0), $this->snap(15.5, 20), $this->snap(14.5, 0), $this->snap(0, 20)];

        $this->assertSame('stable', $this->metrics()->listingTrend($snaps, self::NOW));
    }

    // ------------------------------------------------------------------ score

    public function test_score_formula_with_all_four_components(): void
    {
        // 1.5/day: velocity .5, volume (45/90) .5, recency 1, stability 1 => (15 + 15 + 20 + 20) / 100
        $r = $this->metrics()->forProduct(['a' => [$this->snap(6, 0), $this->snap(0, 9)]], self::NOW);

        $this->assertSame(1.5, $r['units_per_day_7d']);
        $this->assertSame(70, $r['demand_score']);
    }

    public function test_an_unknown_component_is_left_out_and_the_weights_are_rescaled(): void
    {
        // no prices => no stability: (15 + 15 + 20) / 80 = 62.5%
        $r = $this->metrics()->forProduct(['a' => [$this->snap(6, 0, null), $this->snap(0, 9, null)]], self::NOW);

        $this->assertNull($r['price_volatility_pct']);
        $this->assertSame(63, $r['demand_score']);
    }

    public function test_recency_decays_with_the_days_since_the_last_observed_sale(): void
    {
        // last sale 10 days ago; no 7-day data so 30-day rate 0.5/day: velocity .1667, volume .1667, recency .6667, stability 1
        $r = $this->metrics()->forProduct(['a' => [$this->snap(20, 0), $this->snap(10, 10), $this->snap(0, 10)]], self::NOW);

        $this->assertNull($r['units_per_day_7d']);
        $this->assertSame(0.5, $r['units_per_day_30d']);
        $this->assertSame(43, $r['demand_score']);
        $this->assertSame((new DateTimeImmutable('2026-06-20 12:00:00', new DateTimeZone('UTC')))->getTimestamp(), $r['last_sale_at']);
    }

    public function test_volatile_prices_lower_the_score(): void
    {
        $steady = $this->metrics()->forProduct(['a' => [$this->snap(6, 0, 10), $this->snap(0, 9, 10)]], self::NOW);
        $jumpy = $this->metrics()->forProduct(['a' => [$this->snap(6, 0, 5), $this->snap(0, 9, 15)]], self::NOW);

        $this->assertGreaterThan($jumpy['demand_score'], $steady['demand_score']);
        $this->assertSame(50.0, $jumpy['price_volatility_pct']);
    }

    public function test_the_score_always_stays_between_0_and_100(): void
    {
        $cases = [
            [$this->snap(6, 0), $this->snap(0, 1_000_000)],            // enormous demand
            [$this->snap(6, 0, 1), $this->snap(0, 0, 1000)],           // no sales, wild prices
            [$this->snap(29, 5, 0), $this->snap(0, 5, 0)],             // zero prices
            [$this->snap(6, 3), $this->snap(0, 4, 1e9)],
        ];
        foreach ($cases as $snaps) {
            $score = $this->metrics()->forProduct(['a' => $snaps], self::NOW)['demand_score'];
            $this->assertNotNull($score);
            $this->assertGreaterThanOrEqual(0, $score);
            $this->assertLessThanOrEqual(100, $score);
        }

        $this->assertSame(100, $this->metrics()->forProduct(['a' => [$this->snap(6, 0), $this->snap(0, 1_000_000)]], self::NOW)['demand_score']);
        $this->assertSame(0, $this->metrics()->forProduct(['a' => [$this->snap(6, 0, 1), $this->snap(0, 0, 1000)]], self::NOW)['demand_score']);
    }

    public function test_odd_weights_still_give_a_bounded_score_and_all_zero_weights_give_null(): void
    {
        $snaps = ['a' => [$this->snap(6, 0), $this->snap(0, 9)]];

        $score = $this->metrics(['weights' => ['volume' => 500, 'velocity' => 0, 'price_stability' => 0, 'recency' => 0]])
            ->forProduct($snaps, self::NOW)['demand_score'];
        $this->assertSame(50, $score);

        $this->assertNull($this->metrics(['weights' => ['volume' => 0, 'velocity' => 0, 'price_stability' => 0, 'recency' => 0]])
            ->forProduct($snaps, self::NOW)['demand_score']);
    }

    // -------------------------------------------------- time zones, day edges

    public function test_the_same_instants_in_any_time_zone_give_the_same_result(): void
    {
        $utc = [
            ['captured_at' => '2026-06-24 12:00:00', 'sold_quantity' => 100],
            ['captured_at' => '2026-06-30T12:00:00Z', 'sold_quantity' => 160],
        ];
        $mixed = [
            ['captured_at' => '2026-06-24 05:00:00-07:00', 'sold_quantity' => 100],       // Los Angeles
            ['captured_at' => '2026-07-01 00:00:00+12:00', 'sold_quantity' => 160],       // Auckland
        ];
        $objects = [
            ['captured_at' => new DateTimeImmutable('2026-06-24 08:00:00', new DateTimeZone('America/New_York')), 'sold_quantity' => 100],
            ['captured_at' => new DateTimeImmutable('2026-06-30 21:00:00', new DateTimeZone('Asia/Tokyo')), 'sold_quantity' => 160],
        ];
        $now = new DateTimeImmutable('2026-06-30 05:00:00', new DateTimeZone('America/Los_Angeles'));

        $m = $this->metrics();
        $this->assertSame(10.0, $m->listingUnitsPerDay($utc, $now, 7));
        $this->assertSame(10.0, $m->listingUnitsPerDay($mixed, $now, 7));
        $this->assertSame(10.0, $m->listingUnitsPerDay($objects, $now, 7));
        $this->assertSame(10.0, $m->listingUnitsPerDay($utc, '2026-06-30 12:00:00', 7));
    }

    public function test_24_hours_is_measured_in_elapsed_time_across_a_dst_change(): void
    {
        // Los Angeles springs forward on 2026-03-08: 12:00 PST on the 7th to 13:00 PDT on the 8th is exactly 24h
        $now = '2026-03-08 21:00:00';
        $exact = [
            ['captured_at' => '2026-03-07 12:00:00-08:00', 'sold_quantity' => 10],
            ['captured_at' => '2026-03-08 13:00:00-07:00', 'sold_quantity' => 40],
        ];
        $short = [
            ['captured_at' => '2026-03-07 12:00:00-08:00', 'sold_quantity' => 10],
            ['captured_at' => '2026-03-08 12:59:00-07:00', 'sold_quantity' => 40],  // 23h59m elapsed, though the dates differ
        ];

        $this->assertSame(30.0, $this->metrics()->listingUnitsPerDay($exact, $now, 7));
        $this->assertNull($this->metrics()->listingUnitsPerDay($short, $now, 7));
    }

    public function test_snapshots_after_now_are_ignored(): void
    {
        $snaps = [$this->snap(6, 100), $this->snap(0, 160), $this->snap(-1, 9999)];

        $this->assertSame(10.0, $this->metrics()->listingUnitsPerDay($snaps, self::NOW, 7));
    }
}
