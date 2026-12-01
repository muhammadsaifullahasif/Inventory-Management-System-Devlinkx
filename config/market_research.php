<?php

return [
    // How long product_price_snapshots rows are kept (days). Used by price-snapshots:prune.
    'snapshot_retention_days' => (int) env('MARKET_RESEARCH_SNAPSHOT_RETENTION_DAYS', 400),

    // Demand velocity / trend / score (see App\Services\MarketResearch\DemandMetrics for the formulas).
    'demand' => [
        // Relative weights of the four score components; they are re-scaled if one is unknown.
        'weights' => ['volume' => 30, 'velocity' => 30, 'price_stability' => 20, 'recency' => 20],
        'volume_target_units_30d' => 90,   // estimated units in 30 days that earns full volume points
        'velocity_target_per_day' => 3.0,  // units per day that earns full velocity points
        'volatility_cap_pct' => 50,        // price volatility % that earns zero stability points
        'recency_days' => 30,              // days since the last observed sale that earns zero recency points
        'trend_min_units' => 10,           // fewer units than this across both halves => no trend is shown
        'trend_threshold_pct' => 20,       // recent vs earlier half must differ by more than this to be rising/falling
    ],
];
