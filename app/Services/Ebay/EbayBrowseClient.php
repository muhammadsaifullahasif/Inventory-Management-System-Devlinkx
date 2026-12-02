<?php

namespace App\Services\Ebay;

use App\Exceptions\EbayRateLimitException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Wraps eBay's public Buy Browse API (item_summary/search, search_by_image).
 * Uses the app-level (client_credentials) token — no per-seller authorization needed.
 */
class EbayBrowseClient
{
    private const BASE_URL = 'https://api.ebay.com/buy/browse/v1';

    public function __construct(private EbayApiClient $apiClient)
    {
    }

    public function searchActiveListings(string $keyword, int $limit = 50): array
    {
        $token = $this->apiClient->getApplicationToken();

        $response = Http::timeout(60)->connectTimeout(30)
            ->withToken($token)
            ->withHeaders(['X-EBAY-C-MARKETPLACE-ID' => 'EBAY_US'])
            ->get(self::BASE_URL . '/item_summary/search', [
                'q' => $keyword,
                'filter' => 'buyingOptions:{FIXED_PRICE}, itemLocationCountry:US',
                'fieldgroups' => 'EXTENDED', // required to get estimatedAvailabilities.estimatedSoldQuantity
                'limit' => $limit,
            ]);

        if ($response->failed()) {
            Log::channel('ebay-price-comparison')->warning('eBay search failed', ['status' => $response->status(), 'body' => $response->body()]);
            $this->throwIfRateLimited($response);
            return [];
        }

        return $response->json('itemSummaries', []);
    }

    /**
     * One item's details. Unlike the search results, this response is where eBay documents
     * estimatedAvailabilities[].estimatedSoldQuantity. Costs one call of the Browse API's daily quota.
     * $itemId is the id as the search returns it (for example "v1|1234567890|0").
     */
    public function getItem(string $itemId): ?array
    {
        $token = $this->apiClient->getApplicationToken();

        $response = Http::timeout(60)->connectTimeout(30)
            ->withToken($token)
            ->withHeaders(['X-EBAY-C-MARKETPLACE-ID' => 'EBAY_US'])
            ->get(self::BASE_URL . '/item/' . rawurlencode($itemId));

        if ($response->failed()) {
            Log::channel('ebay-price-comparison')->warning('eBay getItem failed', [
                'item_id' => $itemId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $this->throwIfRateLimited($response);
            return null;
        }

        return $response->json();
    }

    public function searchByImage(string $base64Image, ?string $keyword, int $limit = 50): array
    {
        $token = $this->apiClient->getApplicationToken();

        $query = [
            'filter' => 'buyingOptions:{FIXED_PRICE}, itemLocationCountry:US',
            // Same as the keyword search: without it eBay leaves out estimatedAvailabilities.estimatedSoldQuantity,
            // and every product with an image (the image search path) was stored with no sold count at all.
            'fieldgroups' => 'EXTENDED',
            'limit' => $limit,
        ];
        if ($keyword) {
            $query['q'] = $keyword;
        }

        // eBay requires query params in the URL even on this POST endpoint — only `image` goes in the body.
        $response = Http::timeout(60)->connectTimeout(30)
            ->withToken($token)
            ->withHeaders(['X-EBAY-C-MARKETPLACE-ID' => 'EBAY_US'])
            ->post(self::BASE_URL . '/item_summary/search_by_image?' . http_build_query($query), [
                'image' => $base64Image,
            ]);

        if ($response->failed()) {
            Log::channel('ebay-price-comparison')->warning('eBay image search failed', ['status' => $response->status(), 'body' => $response->body()]);
            $this->throwIfRateLimited($response);
            return [];
        }

        return $response->json('itemSummaries', []);
    }

    private function throwIfRateLimited(Response $response): void
    {
        if ($response->status() === 429) {
            throw new EbayRateLimitException('eBay Browse API rate limit reached.');
        }
    }
}
