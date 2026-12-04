# Market Research

Compares our products with competitor listings from eBay's official Browse API and keeps a history of what it saw. There is no scraping.

## How data is collected

1. `price-comparison:run --limit=8` runs hourly and queues one job per product, never-compared and oldest-compared first.
2. Each job decodes the product's SKU (see below) and searches eBay by that title, and by image when the product has one. Products whose SKU cannot be decoded are searched by name and tags.
3. Our own seller accounts are excluded. For decoded SKUs, listings whose title does not match the model, part, years, side and single/pair are discarded.
4. Search results carry no sold count, so every matching listing from the first page of results (60 per search) is looked up one by one, within an hourly budget of 160 lookups. A product that does not fit in what is left of the hour is deferred, not half ranked. The 4 listings with the most units sold are kept with their title, image, condition, shipping cost, seller feedback, location and available quantity; one seller may hold several places.
5. The latest run replaces the product's rows in `product_price_comparisons`. Every run also appends to `product_price_snapshots`.

## SKU mapper

SKU layout: `BRAND-MODEL-YEARS-PART-SIDE`. `AD-Q3-1923-L-FL` is searched as "Audi Q3 2019-2023 Front Left Liner".

- The codes are in the `sku_mappings` table, loaded by its migration from `database/data/sku_mappings.php` (from SKU-mapper-table.pdf). To add a code, insert a row into the table.
- Years are `YYyy`: `1923` is 2019 to 2023.
- A `P` before the brand code (and `PF` for Ford) means a pair or bundle.
- Anything after the side (`KIT`, `LED`, `14thG`) is not searched.
- `RB` and `RBP` (rotors and pads) are not in the PDF; they were read from existing product names.
- `OEM-...`, `NS-...` and SKUs with unknown codes fall back to the name and tag search.

Check what each product will be searched as, without calling eBay:

```
php artisan market-research:sku-preview            # coverage and samples
php artisan market-research:sku-preview --unmapped # SKUs that cannot be decoded
php artisan market-research:sku-preview AD-Q3-1923-L-FL
```

## What each figure means

| Figure | How it is computed |
|---|---|
| Units sold (est.) | eBay's `estimatedSoldQuantity`: an estimated **cumulative** total for the listing, not a monthly figure. Empty in history means eBay did not report it. |
| Median, range | From the latest run's competitor prices. Mean, population standard deviation and volatility (standard deviation / mean x 100) come from the same list. |
| Position | (our price - median) / median. Within 1% is "at", otherwise "below" or "above". |
| Margin | price - unit cost - (price x final value fee % + fixed fee) - price x ad % - price x tax % - shipping, divided by price. Shown at our price and at the median. |
| Max buy | The highest unit cost at which profit is zero. |
| Unit cost | `product_stocks.avg_cost`, weighted by quantity. With nothing in stock, the plain average. No cost shows "Cost unknown". |
| Units per day (7d, 30d) | For each listing, the rise in the sold counter divided by the days between readings, then summed over listings. Needs two readings at least 24 hours apart. A falling counter is discarded. |
| Trend | The last 15 days against the 15 before. More than 20% higher is Rising, more than 20% lower is Falling, otherwise Stable. Needs at least 10 units across both halves. |
| Demand score (0-100) | Weighted: volume 30% (90 units in 30 days = full), velocity 30% (3 a day = full), price stability 20% (50% volatility = zero), recency 20% (30 days since a sale = zero). Unknown parts are left out and the rest re-weighted. |

Velocity, trend and score are computed once a day and cached. Weights and targets are in `config/market_research.php`.

## Alerts

Set in **Settings > Market Research**. Every rule is off by default.

| Rule | Fires when |
|---|---|
| Cheaper competitor | The cheapest competitor is more than X% below our price (default 5%). |
| Competitor price drop | A listing fell by more than X% since its previous reading (default 10%). |
| Demand falling | The score fell by more than X points against the one about a week earlier (default 15). |
| Low margin | Margin at our price is below the minimum (default 10%). |

- A value exactly on a threshold does not fire. An unknown value never fires.
- Price and margin rules ignore comparisons older than 30 days.
- The same rule for the same product is not repeated within the cooldown (default 72 hours). One price drop is never reported twice.
- Admins and superadmins get one summary per check in the notification bell, and by email if switched on. The page lists the 10 most recent alerts.

## Exports

- **List export:** one row per competitor. The product-level columns (median, position, margin, velocity, trend, score) repeat on each of the product's rows.
- **Product history export** (detail page): every stored reading, for the selected range or all retained history.

## Permissions

| Permission | Allows |
|---|---|
| `view market-research` | List and detail pages |
| `export market-research` | Both exports |
| `manage market-research-settings` | Profit assumptions and alert rules |

Created by `ModulePermissionsSeeder`.

## Commands and schedule

Times are in the app time zone (`config/app.php`).

| Command | Schedule | Purpose |
|---|---|---|
| `price-comparison:run --limit=25` | hourly | Queue comparisons |
| `market-alerts:check` | hourly at :45 | Raise alerts from stored data |
| `market-research:sku-preview` | manual | Show how SKUs decode |
| `price-snapshots:prune` | daily 04:30 | Delete snapshots, scores and alerts past retention |
| `market-metrics:compute` | daily 05:00 | Velocity, trend, score and score history |
| `price-comparison:probe-item {item_id}` | manual | Check whether eBay reports a sold count for an item |

## Environment settings

| Variable | Default |
|---|---|
| `MARKET_RESEARCH_SNAPSHOT_RETENTION_DAYS` | 400 (minimum 30) |
| `MARKET_RESEARCH_SOLD_LOOKUP` | true |
| `MARKET_RESEARCH_SOLD_LOOKUPS_PER_PRODUCT` | 120 |
| `MARKET_RESEARCH_SOLD_LOOKUPS_PER_HOUR` | 160 |

Keep the `--limit` of `price-comparison:run` at or below lookups per hour / lookups per product.

## When eBay fails

Messages go to the `ebay-price-comparison` log channel.

- **Search error:** nothing is written and the previous run stays.
- **Rate limit (429):** comparisons pause for 15 minutes. During sold lookups, prices are still saved and the missing counts stay empty.
- **Authentication failure:** the job is dropped with a warning.
- A run is stored in one transaction, and only one comparison per product can be queued at a time.

## Limitations

- Sold counts are eBay's estimates. Velocity and score are estimates built on them.
- History starts when recording started. The demand alert needs at least 7 days of saved scores.
- **Cadence depends on catalogue size:** The lookup budget is about 3,800 a day. At 30 to 60 matching listings per product that is roughly 60 to 130 products a day, so with 1,000 products each is read every 8 to 16 days and 7-day velocity will usually be empty. A higher eBay API quota would allow a higher rate.
- A product with no competitors found goes to the back of the queue. If eBay returned listings but none matched its SKU, its latest rows are removed (history stays).
- Matching reads listing titles only. A wrongly titled listing can slip through or be rejected.
- Only the first page of each search is read, so a best seller on a later page is missed. At most 120 listings per product are looked up.
- Only the top 4 listings of each run are recorded, so a listing can drop in and out of the history.
- Prices are compared as numbers; there is no currency conversion. Searches are limited to eBay US.
- Profit assumptions are global, not per sales channel.
- The list page shows "0 sold" when eBay reported no count. The detail page shows "not reported".
- Alerts are saved before the notification is sent. If sending fails, they appear on the page but are not re-sent.
- The list export is built in memory: about 360 MB for 20,000 rows against a 512 MB limit.

## Measured performance

SQLite on a development PC with 5,000 products, 4 competitors and 90 days of daily readings (1.8 million snapshots). MySQL on the server will differ.

| Operation | Time |
|---|---|
| Detail page history queries | under 0.1 s |
| `market-metrics:compute` | 63 s |
| `market-alerts:check` | 57 s when most products alert, 16 s when all are in cooldown |
| List export (20,000 rows) | 32 s |

All measured query plans used an existing index, so none were added.

## Deploying

```
php artisan migrate
php artisan db:seed --class=ModulePermissionsSeeder   # only if the permissions are missing
```

Restart any long-running queue workers so they load the new job code.
