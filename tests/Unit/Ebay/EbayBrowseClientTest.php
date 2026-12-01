<?php

namespace Tests\Unit\Ebay;

use App\Services\Ebay\EbayApiClient;
use App\Services\Ebay\EbayBrowseClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * eBay only includes estimatedAvailabilities.estimatedSoldQuantity in search results when asked for the
 * EXTENDED field group. Both search paths must ask, or no sold count is ever stored.
 */
class EbayBrowseClientTest extends TestCase
{
    private function client(): EbayBrowseClient
    {
        $api = $this->createMock(EbayApiClient::class);
        $api->method('getApplicationToken')->willReturn('token');

        return new EbayBrowseClient($api);
    }

    public function test_the_keyword_search_asks_for_the_extended_field_group(): void
    {
        Http::fake(['*' => Http::response(['itemSummaries' => []])]);

        $this->client()->searchActiveListings('brake pad');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/item_summary/search?') && ($r->data()['fieldgroups'] ?? null) === 'EXTENDED');
    }

    public function test_the_image_search_asks_for_the_extended_field_group(): void
    {
        Http::fake(['*' => Http::response(['itemSummaries' => []])]);

        $this->client()->searchByImage('aGVsbG8=', 'brake pad');

        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return str_contains($r->url(), '/item_summary/search_by_image?') && ($query['fieldgroups'] ?? null) === 'EXTENDED';
        });
    }
}
