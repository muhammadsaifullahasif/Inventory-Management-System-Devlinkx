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

    public function test_get_item_encodes_the_item_id_and_returns_the_body(): void
    {
        Http::fake(['*' => Http::response(['title' => 'Pad', 'estimatedAvailabilities' => [['estimatedSoldQuantity' => 12]]])]);

        $item = $this->client()->getItem('v1|1234567890|0');

        $this->assertSame(12, $item['estimatedAvailabilities'][0]['estimatedSoldQuantity']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/buy/browse/v1/item/v1%7C1234567890%7C0'));
    }

    public function test_get_item_returns_null_when_ebay_refuses(): void
    {
        Http::fake(['*' => Http::response(['errors' => []], 404)]);

        $this->assertNull($this->client()->getItem('v1|1|0'));
    }

    public function test_the_probe_command_reports_a_sold_count_or_its_absence(): void
    {
        $this->app->instance(EbayBrowseClient::class, new class($this->createMock(EbayApiClient::class)) extends EbayBrowseClient {
            public function getItem(string $itemId): ?array
            {
                return $itemId === 'with' ? ['estimatedAvailabilities' => [['estimatedSoldQuantity' => 7]]] : ['estimatedAvailabilities' => [[]]];
            }
        });

        $this->artisan('price-comparison:probe-item', ['item_id' => 'with'])->expectsOutputToContain('estimatedSoldQuantity = 7')->assertSuccessful();
        $this->artisan('price-comparison:probe-item', ['item_id' => 'without'])->expectsOutputToContain('No estimatedSoldQuantity')->assertFailed();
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
