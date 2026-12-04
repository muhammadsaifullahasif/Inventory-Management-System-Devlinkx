<?php

return [
    // How long product_price_snapshots rows are kept (days). Used by price-snapshots:prune.
    'snapshot_retention_days' => (int) env('MARKET_RESEARCH_SNAPSHOT_RETENTION_DAYS', 400),

    // eBay's search results carry no sold counts, so the matching listings are fetched one by one
    // (Browse API getItem) to find the best sellers. Those calls share the API's daily quota (commonly 5,000)
    // with the searches (up to 5 per product). Every matching listing is looked up; a product that does not fit
    // in what is left of the hour is deferred, not half ranked. 160 lookups an hour plus 8 products an hour
    // uses at most about 4,800 calls a day.
    'sold_lookup' => [
        'enabled' => (bool) env('MARKET_RESEARCH_SOLD_LOOKUP', true),
        'max_per_product' => (int) env('MARKET_RESEARCH_SOLD_LOOKUPS_PER_PRODUCT', 120),
        'calls_per_hour' => (int) env('MARKET_RESEARCH_SOLD_LOOKUPS_PER_HOUR', 160),
    ],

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
