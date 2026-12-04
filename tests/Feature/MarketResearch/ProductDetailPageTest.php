<?php

namespace Tests\Feature\MarketResearch;

use App\Models\ProductPriceComparison;
use App\Models\ProductPriceSnapshot;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesMessagingTables;
use Tests\TestCase;

/**
 * Phase 5: the product detail page (access, 404s, ranges, charts data, escaping, query count).
 */
class ProductDetailPageTest extends TestCase
{
    use CreatesMessagingTables;

    private User $viewer;
    private User $nobody;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMessagingTables();
        $this->createAuthTables();
        Schema::table('permissions', fn (Blueprint $t) => $t->string('category')->nullable());
        Schema::table('products', function (Blueprint $t) {
            $t->timestamp('price_last_compared_at')->nullable();
            $t->string('delete_status')->default('0');
            $t->unsignedBigInteger('category_id')->nullable();
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->timestamps();
        });
        Schema::create('product_price_comparisons', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->string('competitor_seller');
            $t->decimal('competitor_price', 10, 2);
            $t->string('currency', 10)->default('USD');
            $t->unsignedInteger('items_sold_last_month')->default(0);
            $t->string('channel_item_id')->nullable();
            $t->text('listing_url')->nullable();
            $t->unsignedTinyInteger('rank');
            $t->timestamp('captured_at');
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_04_110000_add_listing_details_to_product_price_comparisons_table.php'))->up();
        Schema::create('product_stocks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->decimal('quantity', 15, 4)->default(0);
            $t->decimal('avg_cost', 15, 4)->default(0);
        });
        (require database_path('migrations/2026_12_02_100000_create_product_price_snapshots_table.php'))->up();
        (require database_path('migrations/2026_12_02_110000_create_market_research_settings_table.php'))->up();
        (require database_path('migrations/2026_12_02_120000_create_product_market_metrics_table.php'))->up();
        (require database_path('migrations/2026_12_02_130200_create_market_research_alerts_table.php'))->up();

        Carbon::setTestNow('2026-06-30 12:00:00');

        // Users are created before any request: creating one afterwards would write an audit log row.
        $this->viewer = User::forceCreate(['name' => 'Viewer']);
        $this->viewer->givePermissionTo(Permission::findOrCreate('view market-research', 'web'));
        $this->nobody = User::forceCreate(['name' => 'Nobody']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(array $attrs = []): int
    {
        return DB::table('products')->insertGetId($attrs + ['name' => 'Brake Pad Set', 'sku' => 'BP-1', 'price' => '20.00']);
    }

    private function snap(int $productId, int $daysAgo, ?int $sold, string $price = '10.00', string $item = 'ITEM1', string $seller = 'alpha', int $hour = 9): ProductPriceSnapshot
    {
        return ProductPriceSnapshot::create([
            'product_id' => $productId, 'competitor_seller' => $seller, 'channel_item_id' => $item,
            'price' => $price, 'currency' => 'USD', 'sold_quantity' => $sold, 'rank' => 1,
            'captured_at' => now()->subDays($daysAgo)->setTime($hour, 0),
        ]);
    }

    private function page(int $productId, array $query = [])
    {
        return $this->actingAs($this->viewer)->get("/market-research/{$productId}" . ($query ? '?' . http_build_query($query) : ''));
    }

    // -------------------------------------------------------------- access

    public function test_guests_are_sent_to_login_and_users_without_the_permission_are_refused(): void
    {
        $id = $this->product();

        $this->get("/market-research/{$id}")->assertRedirect();
        $this->actingAs($this->nobody)->get("/market-research/{$id}")->assertForbidden();
        $this->actingAs($this->viewer)->get("/market-research/{$id}")->assertOk()->assertSee('Brake Pad Set');
    }

    public function test_missing_deleted_and_non_numeric_products_are_404(): void
    {
        $deleted = $this->product(['delete_status' => '1']);

        $this->actingAs($this->viewer)->get('/market-research/99999')->assertNotFound();
        $this->actingAs($this->viewer)->get("/market-research/{$deleted}")->assertNotFound();
        $this->actingAs($this->viewer)->get('/market-research/abc')->assertNotFound();
    }

    public function test_the_export_route_is_not_captured_by_the_detail_route(): void
    {
        // the viewer has no "export market-research" permission: 403 from the export route, not a 404 or a detail page
        $this->actingAs($this->viewer)->get('/market-research/export')->assertForbidden();
    }

    // -------------------------------------------------------------- ranges

    private function history(int $id): void
    {
        $this->snap($id, 60, 100, '10.00');
        $this->snap($id, 20, 160, '12.00');
        $this->snap($id, 3, 190, '14.00');
    }

    public function test_each_range_returns_its_own_window_of_data(): void
    {
        $id = $this->product();
        $this->history($id);

        foreach ([7 => 1, 30 => 2, 90 => 3] as $range => $expectedReadings) {
            $response = $this->page($id, ['range' => $range])->assertOk();

            $this->assertSame($range, $response->viewData('range'));
            $this->assertCount($range, $response->viewData('charts')['labels'], "labels for {$range} days");
            $this->assertSame($expectedReadings, $response->viewData('readings')->total(), "readings for {$range} days");
        }
    }

    public function test_the_price_chart_has_the_daily_average_per_listing(): void
    {
        $id = $this->product();
        $this->history($id);
        $this->snap($id, 3, 190, '16.00', hour: 15);   // second reading the same day: average 15.00

        $charts = $this->page($id, ['range' => 30])->viewData('charts');
        $labels = $charts['labels'];

        $this->assertSame('2026-06-01', $labels[0]);
        $this->assertSame('2026-06-30', $labels[29]);
        $this->assertCount(1, $charts['price']);
        $this->assertSame('alpha', $charts['price'][0]['name']);
        $this->assertSame(12.0, $charts['price'][0]['data'][array_search('2026-06-10', $labels)]);
        $this->assertSame(15.0, $charts['price'][0]['data'][array_search('2026-06-27', $labels)]);
        $this->assertNull($charts['price'][0]['data'][array_search('2026-06-15', $labels)], 'no reading that day');
    }

    public function test_units_per_day_follow_the_range_and_skip_unknown_days(): void
    {
        $id = $this->product();
        $this->history($id);

        // 90 days: 100 -> 160 over 40 days (1.5/day), 160 -> 190 over 17 days (30/17 per day)
        $units90 = $this->page($id, ['range' => 90])->viewData('charts');
        $labels = $units90['labels'];
        $this->assertSame(1.5, $units90['units'][array_search('2026-05-12', $labels)]);   // 40 days before 06-20 .. 06-10
        $this->assertSame(1.76, $units90['units'][array_search('2026-06-27', $labels)]);
        $this->assertNull($units90['units'][array_search('2026-06-29', $labels)], 'after the last reading: unknown, not 0');
        $this->assertNull($units90['units'][0], 'before the first reading');
        $this->assertTrue($units90['has_units']);

        // 30 days: the 60-day-old reading is out of range, so only the 20 -> 3 days pair remains
        $units30 = $this->page($id, ['range' => 30])->viewData('charts');
        $this->assertSame(17, count(array_filter($units30['units'], fn ($v) => $v !== null)));

        // 7 days: a single reading is not enough for a rate
        $units7 = $this->page($id, ['range' => 7])->viewData('charts');
        $this->assertFalse($units7['has_units']);
        $this->assertCount(1, $units7['price']);
    }

    public function test_a_counter_reset_is_not_charted_and_null_sold_counts_are_ignored(): void
    {
        $id = $this->product();
        $this->snap($id, 10, 500);
        $this->snap($id, 6, 20);     // reset: the pair is dropped
        $this->snap($id, 4, null);   // not reported: ignored
        $this->snap($id, 2, 30);     // 20 -> 30 over 4 days

        $units = $this->page($id, ['range' => 30])->viewData('charts');
        $labels = $units['labels'];

        $this->assertSame(2.5, $units['units'][array_search('2026-06-28', $labels)]);
        $this->assertNull($units['units'][array_search('2026-06-22', $labels)], 'the reset pair is discarded');
        foreach ($units['units'] as $v) {
            $this->assertTrue($v === null || $v >= 0);
        }
    }

    public function test_an_invalid_range_falls_back_to_30_days(): void
    {
        $id = $this->product();

        foreach (['5', 'abc', '365', '-1', ''] as $bad) {
            $this->assertSame(30, $this->page($id, ['range' => $bad])->viewData('range'), "range={$bad}");
        }
        $this->assertSame(30, $this->page($id)->viewData('range'));
    }

    public function test_a_product_with_no_history_shows_empty_states(): void
    {
        $id = $this->product();

        $this->page($id)->assertOk()
            ->assertSee('No price readings in the last 30 days.')
            ->assertSee('Not enough history yet')
            ->assertSee('No competitor prices captured yet for this product.')
            ->assertSee('No readings in the last 30 days.')
            ->assertSee('Cost unknown');
    }

    // ------------------------------------------------------------- content

    public function test_the_latest_competitors_and_summary_cards_show_real_data(): void
    {
        $id = $this->product(['price' => '18.00']);
        DB::table('product_stocks')->insert(['product_id' => $id, 'quantity' => 5, 'avg_cost' => 8]);
        foreach ([[1, 'alpha', '20.00', 40], [2, 'beta', '30.00', 10]] as [$rank, $seller, $price, $sold]) {
            ProductPriceComparison::create([
                'product_id' => $id, 'competitor_seller' => $seller, 'competitor_price' => $price, 'currency' => 'USD',
                'items_sold_last_month' => $sold, 'channel_item_id' => "I{$rank}", 'listing_url' => "https://www.ebay.com/itm/{$rank}",
                'rank' => $rank, 'captured_at' => now(),
            ]);
        }

        $response = $this->page($id)->assertOk();
        $summary = $response->viewData('summary');

        $this->assertSame(25.0, $summary['stats']['median']);
        $this->assertSame('below', $summary['position']);
        $this->assertSame(8.0, $summary['unit_cost']);
        $response->assertSee('https://www.ebay.com/itm/1')->assertSee('alpha')->assertSee('beta')->assertSee('Below median');
    }

    public function test_the_latest_table_says_not_reported_instead_of_showing_a_made_up_zero(): void
    {
        $id = $this->product();
        $at = now();
        foreach ([[1, 'alpha', 42], [2, 'beta', null], [3, 'gamma', 0]] as [$rank, $seller, $sold]) {
            ProductPriceComparison::create([
                'product_id' => $id, 'competitor_seller' => $seller, 'competitor_price' => '9.00', 'currency' => 'USD',
                'items_sold_last_month' => (int) $sold, 'channel_item_id' => "I{$rank}", 'rank' => $rank, 'captured_at' => $at,
            ]);
            ProductPriceSnapshot::create([
                'product_id' => $id, 'competitor_seller' => $seller, 'channel_item_id' => "I{$rank}", 'price' => '9.00',
                'currency' => 'USD', 'sold_quantity' => $sold, 'rank' => $rank, 'captured_at' => $at,
            ]);
        }

        $html = $this->page($id)->assertOk()->getContent();
        $latest = substr($html, strpos($html, 'Latest competitors'), strpos($html, 'Reading history') - strpos($html, 'Latest competitors'));

        $this->assertMatchesRegularExpression('/alpha.*?<td>42<\/td>/s', $latest);
        $this->assertMatchesRegularExpression('/beta.*?<td>not reported<\/td>/s', $latest);
        $this->assertMatchesRegularExpression('/gamma.*?<td>0<\/td>/s', $latest, 'a reported zero stays 0');
    }

    public function test_output_is_escaped_and_unsafe_links_are_not_rendered(): void
    {
        $id = $this->product(['name' => '<b>Pad</b>']);
        $this->snap($id, 2, 10, seller: '<script>alert(1)</script>');
        ProductPriceComparison::create([
            'product_id' => $id, 'competitor_seller' => '<script>alert(2)</script>', 'competitor_price' => '9.00', 'currency' => 'USD',
            'items_sold_last_month' => 1, 'channel_item_id' => 'X', 'listing_url' => 'javascript:alert(3)',
            'rank' => 1, 'captured_at' => now(),
        ]);

        $this->page($id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<script>alert(2)</script>', false)
            ->assertDontSee('<b>Pad</b>', false)
            ->assertDontSee('javascript:alert(3)', false)
            ->assertSee('&lt;b&gt;Pad&lt;/b&gt;', false);
    }

    public function test_the_reading_table_is_paginated_and_keeps_the_range(): void
    {
        $id = $this->product();
        foreach (range(0, 39) as $i) {
            $this->snap($id, 1 + intdiv($i, 4), $i, hour: 1 + ($i % 4));
        }

        $first = $this->page($id, ['range' => 90])->viewData('readings');
        $this->assertSame(40, $first->total());
        $this->assertCount(15, $first);

        $third = $this->page($id, ['range' => 90, 'readings_page' => 3])->viewData('readings');
        $this->assertCount(10, $third);
        $this->assertStringContainsString('range=90', $third->url(2));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_amount_of_history(): void
    {
        $small = $this->product();
        $this->snap($small, 5, 10);
        $this->snap($small, 1, 20);

        $big = $this->product();
        foreach (range(1, 10) as $listing) {
            foreach (range(1, 20) as $day) {
                $this->snap($big, $day, $day * 3, '10.00', "L{$listing}", "seller{$listing}");
            }
        }

        $count = function (int $id): int {
            $this->page($id, ['range' => 90])->assertOk();   // warm-up: permission and settings caches
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page($id, ['range' => 90])->assertOk();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            return count($queries);
        };

        $this->assertSame($count($small), $count($big));
    }
}
