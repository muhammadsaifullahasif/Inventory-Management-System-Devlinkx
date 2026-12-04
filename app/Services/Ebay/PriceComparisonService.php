<?php

namespace App\Services\Ebay;

use App\Exceptions\EbayRateLimitException;
use App\Models\Product;
use App\Models\ProductPriceComparison;
use App\Models\ProductPriceSnapshot;
use App\Models\SalesChannel;
use App\Services\MarketResearch\ListingRelevanceFilter;
use App\Services\MarketResearch\SkuProduct;
use App\Services\MarketResearch\SkuTitleBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PriceComparisonService
{
    private const TOP_LISTINGS_COUNT = 4;
    private const SEARCH_LIMIT = 60; // one page of eBay results
    private const ENOUGH_CANDIDATES = 20;

    public function __construct(
        private EbayBrowseClient $browseClient,
        private SkuTitleBuilder $skuTitles = new SkuTitleBuilder(),
        private ListingRelevanceFilter $relevance = new ListingRelevanceFilter(),
    ) {
    }

    /**
     * Records the best-selling competitor listings for a product.
     * A product whose SKU decodes through the SKU mapper is searched by that title and only listings that
     * match it are kept; any other product is searched by its name and tags, as before.
     */
    public function compareProduct(Product $product): int
    {
        $sku = $this->skuTitles->parse($product->sku);
        $queries = $sku ? $sku->searchQueries() : array_filter([$this->buildSearchKeyword($product)]);
        if (!$queries) {
            Log::channel('ebay-price-comparison')->info('Skipped, no keyword', ['product_id' => $product->id]);
            return 0;
        }

        // No lookup budget left: searching now would only use up quota for a ranking we cannot make.
        if ($this->lookupsEnabled() && $this->remainingLookups() === 0) {
            return $this->defer($product);
        }

        [$candidates, $found, $searches] = $this->findCandidates($product, $sku, $queries);

        // Ranking only some of the listings would not give the best sellers, so wait for a fresh hour.
        if ($this->lookupsNeeded($candidates) > $this->remainingLookups()) {
            return $this->defer($product);
        }

        [$candidates, $lookups] = $this->addSoldCounts($candidates);

        Log::channel('ebay-price-comparison')->info('Search results', [
            'product_id' => $product->id,
            'sku_title' => $sku?->title(),
            'searches' => $searches,
            'items_found' => $found,
            'items_matching' => count($candidates),
            'items_with_sold_quantity' => $this->countWithSold($candidates),
            'item_lookups' => $lookups,
        ]);

        $topListings = $this->rankListingsBySales($candidates);
        if (empty($topListings)) {
            Log::channel('ebay-price-comparison')->info('No sellers found', ['product_id' => $product->id]);
            $this->markNoMatch($product, $sku !== null && $found > 0);
            return 0;
        }

        $this->storeComparisons($product, $topListings);

        return count($topListings);
    }

    /** Left unmarked, so a later run picks the product up again. */
    private function defer(Product $product): int
    {
        Log::channel('ebay-price-comparison')->info('Deferred, not enough sold-count lookups left this hour', ['product_id' => $product->id]);

        return 0;
    }

    private function lookupsEnabled(): bool
    {
        return (bool) config('market_research.sold_lookup.enabled', false);
    }

    private function lookupCounterKey(): string
    {
        return 'ebay-sold-lookups:' . now()->format('YmdH');
    }

    private function remainingLookups(): int
    {
        return max(0, (int) config('market_research.sold_lookup.calls_per_hour', 0) - (int) Cache::get($this->lookupCounterKey(), 0));
    }

    /** Lookups a full ranking of these listings takes, never more than a fresh hour can give. */
    private function lookupsNeeded(array $candidates): int
    {
        if (!$this->lookupsEnabled()) {
            return 0;
        }

        return min(
            count($candidates) - $this->countWithSold($candidates),
            max(0, (int) config('market_research.sold_lookup.max_per_product', 0)),
            max(0, (int) config('market_research.sold_lookup.calls_per_hour', 0)),
        );
    }

    /**
     * Runs the keyword and image searches and merges them by item id. Only listings we could rank are kept:
     * priced, from another seller and, for a decoded SKU, matching it.
     *
     * @return array{0: array, 1: int, 2: int} candidates, distinct listings found, searches made
     */
    private function findCandidates(Product $product, ?SkuProduct $sku, array $queries): array
    {
        $ours = $this->ourSellerUsernames();
        $seen = [];
        $candidates = [];
        $searches = 0;

        $collect = function (array $items) use ($sku, $ours, &$seen, &$candidates, &$searches) {
            $searches++;
            foreach ($items as $item) {
                $key = $item['itemId'] ?? json_encode($item);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $seller = strtolower((string) ($item['seller']['username'] ?? ''));
                // Skip our own listings, and unpriced ones (they would be stored as $0.00).
                if ($seller === '' || in_array($seller, $ours, true) || (float) ($item['price']['value'] ?? 0) <= 0) {
                    continue;
                }
                if ($sku && !$this->relevance->matches($sku, (string) ($item['title'] ?? ''))) {
                    continue;
                }
                $candidates[] = $item;
            }
        };

        // The whole first page of the title search, then of the image search: first in line for lookups.
        $collect($this->browseClient->searchActiveListings(array_shift($queries), self::SEARCH_LIMIT));

        $imageBase64 = $this->fetchProductImageBase64($product);
        if ($imageBase64) {
            $title = $sku ? $sku->title() : $this->buildSearchKeyword($product);
            $collect($this->browseClient->searchByImage($imageBase64, $title, self::SEARCH_LIMIT));
        }

        foreach ($queries as $query) {
            // Broader queries only while there are not yet enough matches to choose from.
            if (count($candidates) >= self::ENOUGH_CANDIDATES) {
                break;
            }
            $collect($this->browseClient->searchActiveListings($query, self::SEARCH_LIMIT));
        }

        // The product's first tag as an extra keyword; safe only because the results are filtered by the SKU.
        $tag = $sku ? ($this->extractTags($product)[0] ?? null) : null;
        if ($tag !== null && count($candidates) < self::ENOUGH_CANDIDATES) {
            $collect($this->browseClient->searchActiveListings($tag, self::SEARCH_LIMIT));
        }

        return [$candidates, count($seen), $searches];
    }

    /**
     * Moves the product to the back of the queue so it cannot block the hourly run. When eBay did return
     * listings but none is this product, the previous (wrong) latest rows are removed too; history is kept.
     */
    private function markNoMatch(Product $product, bool $clearLatest): void
    {
        DB::transaction(function () use ($product, $clearLatest) {
            if ($clearLatest) {
                ProductPriceComparison::where('product_id', $product->id)->delete();
            }
            $product->forceFill(['price_last_compared_at' => now()])->save();
        });
    }

    private function countWithSold(array $itemSummaries): int
    {
        return count(array_filter($itemSummaries, fn ($item) => isset($item['estimatedAvailabilities'][0]['estimatedSoldQuantity'])));
    }

    /**
     * eBay's search results do not carry sold counts (confirmed in production); only the single-item call does.
     * Fetches it for each candidate that lacks one, so the ranking is by real sales. Calls are capped per
     * product and per hour (config market_research.sold_lookup), because they share the Browse API's daily
     * quota with the searches.
     *
     * @return array{0: array, 1: int} the item summaries and the number of getItem calls made
     */
    protected function addSoldCounts(array $itemSummaries): array
    {
        $config = config('market_research.sold_lookup');
        if (!($config['enabled'] ?? false)) {
            return [$itemSummaries, 0];
        }

        $perProduct = max(0, (int) ($config['max_per_product'] ?? 0));
        $perHour = max(0, (int) ($config['calls_per_hour'] ?? 0));
        $hourKey = $this->lookupCounterKey();
        Cache::add($hourKey, 0, 7200);

        $calls = 0;

        foreach ($itemSummaries as $index => $item) {
            if ($calls >= $perProduct) {
                break;
            }

            $itemId = $item['itemId'] ?? null;
            if (!$itemId || isset($item['estimatedAvailabilities'][0]['estimatedSoldQuantity'])) {
                continue;
            }

            // The counter only ever counts real getItem calls, so it can be compared with the log's item_lookups.
            $used = (int) Cache::get($hourKey, 0);
            if ($used >= $perHour) {
                Log::channel('ebay-price-comparison')->info('Sold-count lookups skipped, hourly budget used up', [
                    'budget' => $perHour,
                    'counter' => $used,
                    'key' => $hourKey,
                    'cache_store' => config('cache.default'),
                ]);
                break;
            }
            Cache::increment($hourKey);

            try {
                $details = $this->browseClient->getItem($itemId);
            } catch (EbayRateLimitException $e) {
                // Keep the search prices; the remaining sold counts stay unknown (NULL), not zero.
                $calls++;
                break;
            } catch (\Throwable $e) {
                Log::channel('ebay-price-comparison')->warning('Sold-count lookup failed', ['item_id' => $itemId, 'error' => $e->getMessage()]);
                $details = null;
            }
            $calls++;

            if (isset($details['estimatedAvailabilities'])) {
                $itemSummaries[$index]['estimatedAvailabilities'] = $details['estimatedAvailabilities'];
            }

            usleep(250000); // same courtesy delay the job uses between eBay calls
        }

        return [$itemSummaries, $calls];
    }

    private const MAX_TAG_TERMS = 5; // cap tags appended to query — too many terms over-narrows eBay's match

    protected function buildSearchKeyword(Product $product): string
    {
        // SKU/barcode are internal-only identifiers, not listed on eBay — searching them returns zero results.
        $name = trim($product->name ?? '');
        if (empty($name)) {
            return '';
        }

        $tags = $this->extractTags($product);
        if (empty($tags)) {
            return $name;
        }

        return trim($name . ' ' . implode(' ', $tags));
    }

    /**
     * Product tags (stored as a comma-separated meta value) used to widen/sharpen
     * the eBay search query alongside the product name.
     */
    protected function extractTags(Product $product): array
    {
        $raw = $product->product_meta['tags'] ?? null;
        if (empty($raw)) {
            return [];
        }

        $tags = array_values(array_filter(array_map('trim', explode(',', $raw))));

        return array_slice($tags, 0, self::MAX_TAG_TERMS);
    }

    protected function fetchProductImageBase64(Product $product): ?string
    {
        $url = $product->getImageUrl();
        if (!$url) {
            return null;
        }

        try {
            if (filter_var($url, FILTER_VALIDATE_URL) && !str_starts_with($url, url('/'))) {
                $response = Http::timeout(30)->get($url);
                if ($response->failed()) {
                    return null;
                }
                return base64_encode($response->body());
            }

            $relativePath = str_starts_with($product->product_image, 'products/')
                ? storage_path('app/public/' . $product->product_image)
                : public_path('uploads/' . $product->product_image);

            if (!is_file($relativePath)) {
                return null;
            }

            return base64_encode(file_get_contents($relativePath));
        } catch (\Throwable $e) {
            Log::channel('ebay-price-comparison')->warning('Image fetch failed', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Our own eBay seller usernames (from connected sales channels), lowercased.
     * Excluded from competitor rankings — we're comparing against others, not ourselves.
     */
    protected function ourSellerUsernames(): array
    {
        static $usernames = null;

        if ($usernames === null) {
            $usernames = SalesChannel::query()
                ->whereNotNull('external_account_ids')
                ->orWhereNotNull('external_account_id')
                ->get(['external_account_id', 'external_account_ids'])
                ->flatMap(fn ($channel) => array_merge(
                    $channel->external_account_id ? [$channel->external_account_id] : [],
                    $channel->external_account_ids ?? []
                ))
                ->filter()
                ->map(fn ($username) => strtolower($username))
                ->unique()
                ->values()
                ->all();
        }

        return $usernames;
    }

    /** The listings with the most units sold. One seller may hold several places. */
    protected function rankListingsBySales(array $itemSummaries): array
    {
        $listings = array_map(function (array $item) {
            $soldRaw = $item['estimatedAvailabilities'][0]['estimatedSoldQuantity'] ?? null;

            return [
                'seller' => $item['seller']['username'],
                'price' => (float) $item['price']['value'],
                'currency' => $item['price']['currency'] ?? 'USD',
                'sold' => (int) ($soldRaw ?? 0),
                'sold_reported' => $soldRaw !== null, // false = eBay sent no figure (snapshot stores NULL, not 0)
                'item_id' => $item['itemId'] ?? null,
                'url' => $item['itemWebUrl'] ?? null,
                'details' => $this->listingDetails($item),
            ];
        }, $itemSummaries);

        usort($listings, fn ($a, $b) => $b['sold'] <=> $a['sold']); // rank by units sold, not price

        return array_slice($listings, 0, self::TOP_LISTINGS_COUNT);
    }

    /** What eBay said about a listing; anything it did not send stays null. */
    private function listingDetails(array $item): array
    {
        $text = fn (?string $value, int $max) => $value === null ? null : mb_substr($value, 0, $max);
        $location = implode(', ', array_filter([$item['itemLocation']['city'] ?? null, $item['itemLocation']['country'] ?? null]));

        return [
            'listing_title' => $text($item['title'] ?? null, 255),
            'image_url' => $item['image']['imageUrl'] ?? $item['thumbnailImages'][0]['imageUrl'] ?? null,
            'item_condition' => $text($item['condition'] ?? null, 100),
            'shipping_cost' => $item['shippingOptions'][0]['shippingCost']['value'] ?? null,
            'seller_feedback_pct' => $item['seller']['feedbackPercentage'] ?? null,
            'seller_feedback_score' => $item['seller']['feedbackScore'] ?? null,
            'item_location' => $text($location ?: null, 100),
            'available_quantity' => $item['estimatedAvailabilities'][0]['estimatedAvailableQuantity'] ?? null,
        ];
    }

    protected function storeComparisons(Product $product, array $topListings): void
    {
        $now = now();

        DB::transaction(function () use ($product, $topListings, $now) {
            ProductPriceComparison::where('product_id', $product->id)->delete();

            foreach ($topListings as $index => $seller) {
                ProductPriceComparison::create([
                    'product_id' => $product->id,
                    'competitor_seller' => $seller['seller'],
                    'competitor_price' => $seller['price'],
                    'currency' => $seller['currency'],
                    'items_sold_last_month' => $seller['sold'],
                    'channel_item_id' => $seller['item_id'],
                    'listing_url' => $seller['url'],
                    'rank' => $index + 1, // 1 = most units sold
                    'captured_at' => $now,
                ] + ($seller['details'] ?? []));

                // Append-only history; the table above only ever holds the latest run.
                ProductPriceSnapshot::create([
                    'product_id' => $product->id,
                    'competitor_seller' => $seller['seller'],
                    'channel_item_id' => $seller['item_id'],
                    'price' => number_format((float) $seller['price'], 2, '.', ''),
                    'currency' => $seller['currency'],
                    'sold_quantity' => ($seller['sold_reported'] ?? true) ? $seller['sold'] : null,
                    'rank' => $index + 1,
                    'captured_at' => $now,
                ]);
            }

            // Same transaction: a run is either fully recorded and marked compared, or not at all.
            $product->forceFill(['price_last_compared_at' => $now])->save();
        });
    }
}
