<?php

return [
    // How long product_price_snapshots rows are kept (days). Used by price-snapshots:prune.
    'snapshot_retention_days' => (int) env('MARKET_RESEARCH_SNAPSHOT_RETENTION_DAYS', 400),
];
