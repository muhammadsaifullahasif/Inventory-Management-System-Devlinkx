<?php

namespace App\Services\MarketResearch;

/**
 * The four Market Research alert conditions. Pure: no DB, no framework.
 * Every comparison is strict ("more than X", "below the minimum"), so a value exactly on the
 * threshold does not fire. Unknown input never fires.
 */
class AlertRules
{
    /** How far (% of our price) the competitor is below us, if that is more than $thresholdPct. */
    public function competitorCheaper(?float $ourPrice, ?float $competitorPrice, float $thresholdPct): ?float
    {
        return $this->percentBelow($ourPrice, $competitorPrice, $thresholdPct);
    }

    /** How far (% of the previous price) a listing's price fell, if that is more than $thresholdPct. */
    public function priceDrop(?float $previous, ?float $current, float $thresholdPct): ?float
    {
        return $this->percentBelow($previous, $current, $thresholdPct);
    }

    /** Points the demand score lost, if that is more than $thresholdPoints. */
    public function demandDrop(?int $previous, ?int $current, float $thresholdPoints): ?int
    {
        if ($previous === null || $current === null) {
            return null;
        }

        return $previous - $current > $thresholdPoints ? $previous - $current : null;
    }

    /** A null margin means the cost or price is unknown. */
    public function lowMargin(?float $marginPct, float $minimumPct): bool
    {
        return $marginPct !== null && round($marginPct, 2) < round($minimumPct, 2);
    }

    private function percentBelow(?float $base, ?float $value, float $thresholdPct): ?float
    {
        if ($base === null || $value === null || $base <= 0 || $value <= 0) {
            return null;
        }

        $pct = round(($base - $value) / $base * 100, 4);

        return $pct > $thresholdPct ? round($pct, 2) : null;
    }
}
