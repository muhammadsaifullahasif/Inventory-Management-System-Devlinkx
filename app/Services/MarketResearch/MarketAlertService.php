<?php

namespace App\Services\MarketResearch;

use App\Models\MarketResearchAlert;
use App\Models\MarketResearchSetting;
use App\Models\Product;
use App\Models\ProductDemandScore;
use App\Models\ProductPriceSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Evaluates the enabled alert rules against stored data and records new alerts.
 * Never calls eBay. One alert per product and rule within the cooldown period.
 */
class MarketAlertService
{
    private const CHUNK = 200;

    /** Prices from a run older than this are too stale to raise an alert about. */
    private const MAX_DATA_AGE_DAYS = 30;

    /** The demand score is compared with one recorded 7 days earlier (up to 14 if days were missed). */
    private const DEMAND_GAP_DAYS = 7;
    private const DEMAND_MAX_GAP_DAYS = 14;

    public function __construct(
        private AlertRules $rules,
        private ProductMarketSummary $summary,
        private ProductCostResolver $costs,
    ) {
    }

    /** @return Collection<int, MarketResearchAlert> the alerts created by this run */
    public function run(MarketResearchSetting $settings): Collection
    {
        $created = collect();

        if (!$settings->hasEnabledAlerts()) {
            return $created;
        }

        $now = now();

        Product::query()
            ->where('active_status', '1')
            ->where('delete_status', '0')
            ->whereHas('priceComparisons')
            ->with('priceComparisons')
            ->chunkById(self::CHUNK, function ($products) use ($settings, $now, $created) {
                $ids = $products->modelKeys();
                $costs = $this->costs->forProducts($ids);
                $history = $settings->alert_price_drop_enabled ? $this->snapshots($ids, $now) : collect();
                $scores = $settings->alert_demand_drop_enabled ? $this->scores($ids, $now) : collect();
                $recent = $this->inCooldown($ids, (int) $settings->alert_cooldown_hours, $now);

                foreach ($products as $product) {
                    $found = $this->evaluate(
                        $product,
                        $settings,
                        $costs[$product->id] ?? null,
                        $history[$product->id] ?? collect(),
                        $scores[$product->id] ?? collect(),
                        $now
                    );

                    foreach ($found as $rule => [$message, $capturedAt]) {
                        if (isset($recent[$product->id . ':' . $rule]) || $this->alreadyReported($product->id, $rule, $capturedAt)) {
                            continue;
                        }

                        $created->push(MarketResearchAlert::create([
                            'product_id' => $product->id,
                            'rule' => $rule,
                            'message' => $message,
                            'data_captured_at' => $capturedAt,
                            'triggered_at' => $now,
                        ]));
                    }
                }
            });

        return $created;
    }

    /** @return array<string, array{0:string, 1:?Carbon}> rule => [message, run the price drop came from] */
    private function evaluate(
        Product $product,
        MarketResearchSetting $settings,
        ?float $cost,
        Collection $snapshots,
        Collection $scores,
        Carbon $now
    ): array {
        $found = [];
        $name = (string) $product->name;
        $latestRun = $product->priceComparisons->max('captured_at');
        $fresh = $latestRun && $latestRun >= $now->copy()->subDays(self::MAX_DATA_AGE_DAYS);

        if ($fresh) {
            $summary = $this->summary->forProduct($product, $cost, $settings->toCalculatorSettings());
            $ours = $summary['our_price'];
            $cheapest = $summary['cheapest'];

            if ($settings->alert_competitor_cheaper_enabled && $cheapest) {
                $pct = $this->rules->competitorCheaper($ours, $cheapest['price'], (float) $settings->alert_competitor_cheaper_pct);
                if ($pct !== null) {
                    $found[MarketResearchAlert::COMPETITOR_CHEAPER] = [sprintf(
                        '%s: %s sells at $%s, %s%% cheaper than our $%s',
                        $name, $cheapest['seller'], number_format($cheapest['price'], 2), number_format($pct, 1), number_format($ours, 2)
                    ), null];
                }
            }

            $margin = $summary['margin']['current'];
            if ($settings->alert_low_margin_enabled
                && $this->rules->lowMargin($margin['margin_pct'], (float) $settings->alert_min_margin_pct)) {
                $found[MarketResearchAlert::LOW_MARGIN] = [sprintf(
                    '%s: margin at our price is %s%%, below the %s%% minimum',
                    $name, number_format($margin['margin_pct'], 1), number_format((float) $settings->alert_min_margin_pct, 1)
                ), null];
            }

            if ($settings->alert_price_drop_enabled && ($drop = $this->largestDrop($snapshots, $latestRun, (float) $settings->alert_price_drop_pct))) {
                $found[MarketResearchAlert::PRICE_DROP] = [sprintf(
                    '%s: %s dropped from $%s to $%s (-%s%%)',
                    $name, $drop['seller'], number_format($drop['from'], 2), number_format($drop['to'], 2), number_format($drop['pct'], 1)
                ), $latestRun];
            }
        }

        if ($settings->alert_demand_drop_enabled && ($pair = $this->scorePair($scores, $now))) {
            [$before, $after] = $pair;
            if ($this->rules->demandDrop($before, $after, (float) $settings->alert_demand_drop_points) !== null) {
                $found[MarketResearchAlert::DEMAND_DROP] = ["{$name}: demand score fell from {$before} to {$after} in a week", null];
            }
        }

        return $found;
    }

    /**
     * The biggest drop above the threshold among the latest run's listings, each compared with
     * the previous reading of the SAME listing in the same currency.
     */
    private function largestDrop(Collection $snapshots, Carbon $latestRun, float $thresholdPct): ?array
    {
        $largest = null;
        $run = $latestRun->format('Y-m-d H:i:s'); // plain rows: captured_at is the stored string

        foreach ($snapshots->whereNotNull('channel_item_id')->groupBy('channel_item_id') as $readings) {
            $current = $previous = null;
            foreach ($readings as $reading) {
                if ($reading->captured_at === $run) {
                    $current = $reading;
                } elseif ($reading->captured_at < $run && (!$previous || $reading->captured_at > $previous->captured_at)) {
                    $previous = $reading;
                }
            }

            if (!$current || !$previous || $current->currency !== $previous->currency) {
                continue;
            }

            $pct = $this->rules->priceDrop((float) $previous->price, (float) $current->price, $thresholdPct);
            if ($pct !== null && ($largest === null || $pct > $largest['pct'])) {
                $largest = [
                    'seller' => $current->competitor_seller,
                    'from' => (float) $previous->price,
                    'to' => (float) $current->price,
                    'pct' => $pct,
                ];
            }
        }

        return $largest;
    }

    /** @return ?array{0:int, 1:int} [score a week earlier, current score] */
    private function scorePair(Collection $scores, Carbon $now): ?array
    {
        $current = $scores->sortByDesc('recorded_on')->first();

        // A score that stopped being recorded is not "current".
        if (!$current || $current->recorded_on < $now->copy()->subDay()->toDateString()) {
            return null;
        }

        $day = Carbon::parse($current->recorded_on);
        $latest = $day->copy()->subDays(self::DEMAND_GAP_DAYS)->toDateString();
        $earliest = $day->copy()->subDays(self::DEMAND_MAX_GAP_DAYS)->toDateString();

        $before = $scores
            ->filter(fn ($s) => $s->recorded_on <= $latest && $s->recorded_on >= $earliest)
            ->sortByDesc('recorded_on')
            ->first();

        return $before ? [$before->score, $current->score] : null;
    }

    private function snapshots(array $productIds, Carbon $now): Collection
    {
        // Reaches back further than the freshness limit so the oldest fresh run still has a predecessor.
        // toBase(): this can be tens of thousands of rows per chunk, and building models made the check minutes long.
        return ProductPriceSnapshot::query()
            ->whereIn('product_id', $productIds)
            ->where('captured_at', '>=', $now->copy()->subDays(self::MAX_DATA_AGE_DAYS * 2))
            ->toBase()
            ->get(['product_id', 'competitor_seller', 'channel_item_id', 'price', 'currency', 'captured_at'])
            ->groupBy('product_id');
    }

    private function scores(array $productIds, Carbon $now): Collection
    {
        return ProductDemandScore::query()
            ->whereIn('product_id', $productIds)
            ->where('recorded_on', '>=', $now->copy()->subDays(self::DEMAND_MAX_GAP_DAYS + 1)->toDateString())
            ->get(['product_id', 'recorded_on', 'score'])
            ->groupBy('product_id');
    }

    /** @return array<string, true> "productId:rule" pairs alerted within the cooldown */
    private function inCooldown(array $productIds, int $hours, Carbon $now): array
    {
        if ($hours <= 0) {
            return [];
        }

        return MarketResearchAlert::query()
            ->whereIn('product_id', $productIds)
            ->where('triggered_at', '>', $now->copy()->subHours($hours))
            ->get(['product_id', 'rule'])
            ->mapWithKeys(fn ($a) => [$a->product_id . ':' . $a->rule => true])
            ->all();
    }

    private function alreadyReported(int $productId, string $rule, ?Carbon $capturedAt): bool
    {
        return $capturedAt !== null && MarketResearchAlert::query()
            ->where('product_id', $productId)
            ->where('rule', $rule)
            ->where('data_captured_at', $capturedAt)
            ->exists();
    }
}
