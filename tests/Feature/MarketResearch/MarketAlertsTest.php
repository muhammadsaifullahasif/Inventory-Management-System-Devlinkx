<?php

namespace Tests\Feature\MarketResearch;

use App\Models\MarketResearchAlert;
use App\Models\MarketResearchSetting;
use App\Models\ProductDemandScore;
use App\Models\ProductPriceComparison;
use App\Models\ProductPriceSnapshot;
use App\Models\User;
use App\Notifications\MarketResearchAlertNotification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesMessagingTables;
use Tests\TestCase;

/**
 * Phase 6: alert rules against stored data, dedupe and cooldown, delivery and the exports.
 */
class MarketAlertsTest extends TestCase
{
    use CreatesMessagingTables;

    private User $admin;
    private User $exporter;
    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMessagingTables();
        $this->createAuthTables();
        Schema::table('permissions', fn (Blueprint $t) => $t->string('category')->nullable());
        Schema::table('products', function (Blueprint $t) {
            $t->timestamp('price_last_compared_at')->nullable();
            $t->string('active_status')->default('1');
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
        foreach ([
            '100000_create_product_price_snapshots_table',
            '110000_create_market_research_settings_table',
            '120000_create_product_market_metrics_table',
            '130000_add_alert_settings_to_market_research_settings_table',
            '130100_create_product_demand_scores_table',
            '130200_create_market_research_alerts_table',
        ] as $migration) {
            (require database_path("migrations/2026_12_02_{$migration}.php"))->up();
        }

        Carbon::setTestNow('2026-06-30 12:00:00');

        Role::findOrCreate('superadmin', 'web');
        $this->admin = User::forceCreate(['name' => 'Admin']);
        $this->admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->exporter = User::forceCreate(['name' => 'Exporter']);
        $this->exporter->givePermissionTo(Permission::findOrCreate('export market-research', 'web'));
        $this->viewer = User::forceCreate(['name' => 'Viewer']);
        $this->viewer->givePermissionTo(Permission::findOrCreate('view market-research', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function settings(array $values): void
    {
        MarketResearchSetting::query()->firstOrFail()->fill($values)->save();
    }

    private function product(string $price = '100.00'): int
    {
        return DB::table('products')->insertGetId(['name' => 'Brake Pad Set', 'sku' => 'BP-1', 'price' => $price]);
    }

    private function competitor(int $productId, string $price, int $hoursAgo = 1): void
    {
        ProductPriceComparison::where('product_id', $productId)->delete();
        $at = now()->subHours($hoursAgo);
        ProductPriceComparison::create([
            'product_id' => $productId, 'competitor_seller' => 'alpha', 'competitor_price' => $price,
            'currency' => 'USD', 'channel_item_id' => 'ITEM1', 'rank' => 1, 'captured_at' => $at,
        ]);
        ProductPriceSnapshot::create([
            'product_id' => $productId, 'competitor_seller' => 'alpha', 'channel_item_id' => 'ITEM1',
            'price' => $price, 'currency' => 'USD', 'sold_quantity' => null, 'rank' => 1, 'captured_at' => $at,
        ]);
    }

    private function check(): void
    {
        $this->artisan('market-alerts:check')->assertSuccessful();
    }

    private function rules(): array
    {
        return MarketResearchAlert::orderBy('id')->pluck('rule')->all();
    }

    public function test_nothing_fires_until_a_rule_is_enabled(): void
    {
        $this->competitor($this->product(), '10.00');

        $this->check();

        $this->assertSame([], $this->rules());
        Notification::assertNothingSent();
    }

    public function test_a_cheaper_competitor_alerts_the_admins_once_per_cooldown(): void
    {
        $this->settings(['alert_competitor_cheaper_enabled' => true, 'alert_competitor_cheaper_pct' => 5, 'alert_cooldown_hours' => 24]);
        $id = $this->product();
        $this->competitor($id, '90.00');

        $this->check();
        $this->check();

        $this->assertSame(['competitor_cheaper'], $this->rules());
        Notification::assertSentToTimes($this->admin, MarketResearchAlertNotification::class, 1);
        Notification::assertNotSentTo($this->viewer, MarketResearchAlertNotification::class);
        Notification::assertSentTo($this->admin, MarketResearchAlertNotification::class,
            fn ($n, $channels) => $channels === ['database']);

        Carbon::setTestNow(now()->addHours(24));
        $this->check();

        $this->assertCount(2, $this->rules(), 'repeats once the cooldown has passed');
    }

    public function test_a_competitor_within_the_threshold_does_not_alert(): void
    {
        $this->settings(['alert_competitor_cheaper_enabled' => true, 'alert_competitor_cheaper_pct' => 5]);
        $this->competitor($this->product(), '95.00');

        $this->check();

        $this->assertSame([], $this->rules());
    }

    public function test_a_price_drop_is_reported_once_per_run_even_after_the_cooldown(): void
    {
        $this->settings(['alert_price_drop_enabled' => true, 'alert_price_drop_pct' => 10, 'alert_cooldown_hours' => 1]);
        $id = $this->product();
        $this->competitor($id, '100.00', 30);
        $this->competitor($id, '80.00', 1);

        $this->check();
        Carbon::setTestNow(now()->addHours(5));
        $this->check();

        $this->assertSame(['price_drop'], $this->rules());
        $this->assertStringContainsString('-20.0%', MarketResearchAlert::first()->message);
    }

    public function test_a_small_price_drop_does_not_alert(): void
    {
        $this->settings(['alert_price_drop_enabled' => true, 'alert_price_drop_pct' => 10]);
        $id = $this->product();
        $this->competitor($id, '100.00', 30);
        $this->competitor($id, '90.00', 1);

        $this->check();

        $this->assertSame([], $this->rules());
    }

    public function test_demand_drop_compares_with_the_score_a_week_earlier(): void
    {
        $this->settings(['alert_demand_drop_enabled' => true, 'alert_demand_drop_points' => 15]);
        $fell = $this->product();
        $held = $this->product();
        $young = $this->product();
        foreach ([$fell, $held, $young] as $id) {
            $this->competitor($id, '100.00');
        }
        foreach ([[$fell, 7, 70], [$fell, 0, 40], [$held, 7, 70], [$held, 0, 55], [$young, 3, 90], [$young, 0, 10]] as [$id, $daysAgo, $score]) {
            ProductDemandScore::create(['product_id' => $id, 'recorded_on' => now()->subDays($daysAgo)->toDateString(), 'score' => $score]);
        }

        $this->check();

        $this->assertSame([$fell], MarketResearchAlert::pluck('product_id')->all());
    }

    public function test_low_margin_alerts_only_when_the_cost_is_known(): void
    {
        $this->settings(['alert_low_margin_enabled' => true, 'alert_min_margin_pct' => 10, 'alert_email_enabled' => true]);
        $thin = $this->product();
        $healthy = $this->product();
        $unknown = $this->product();
        foreach ([$thin, $healthy, $unknown] as $id) {
            $this->competitor($id, '100.00');
        }
        DB::table('product_stocks')->insert([
            ['product_id' => $thin, 'quantity' => 1, 'avg_cost' => 90],
            ['product_id' => $healthy, 'quantity' => 1, 'avg_cost' => 20],
        ]);

        $this->check();

        $this->assertSame([$thin], MarketResearchAlert::pluck('product_id')->all());
        Notification::assertSentTo($this->admin, MarketResearchAlertNotification::class,
            fn ($n, $channels) => $channels === ['database', 'mail']);
    }

    public function test_the_alert_settings_can_be_saved(): void
    {
        $manager = User::forceCreate(['name' => 'Manager']);
        $manager->givePermissionTo(Permission::findOrCreate('manage market-research-settings', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($manager)->put('/settings/market-research', [
            'final_value_fee_pct' => '13', 'ad_rate_pct' => '2', 'fixed_fee_per_order' => '0.3',
            'default_shipping_cost' => '0', 'tax_pct' => '0',
            'alert_price_drop_enabled' => '1', 'alert_price_drop_pct' => '12.5', 'alert_cooldown_hours' => '48',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $settings = MarketResearchSetting::current();
        $this->assertTrue($settings->alert_price_drop_enabled);
        $this->assertSame('12.50', $settings->alert_price_drop_pct);
        $this->assertSame(48, $settings->alert_cooldown_hours);
    }

    public function test_the_export_keeps_its_columns_and_appends_the_market_ones(): void
    {
        $this->competitor($this->product(), '80.00');
        Excel::fake();
        Excel::matchByRegex();

        $this->actingAs($this->exporter)->get('/market-research/export')->assertOk();

        Excel::assertDownloaded('/^market-research_.*\.xlsx$/', function ($export) {
            $this->assertSame([
                'Product', 'Our Price', 'Competitor', 'Competitor Price', 'Units Sold', 'Rank', 'Captured At',
                'Median Price', 'Our Position', 'Margin % (at our price)', 'Units/Day 7d (est.)',
                'Units/Day 30d (est.)', 'Trend', 'Demand Score', 'Listing Title', 'Condition', 'Shipping Cost', 'Listing URL',
            ], $export->headings());

            $row = $export->array()[0];
            $this->assertSame('$80.00', $row[7]);
            $this->assertSame('Above median', $row[8]);
            $this->assertSame('Cost unknown', $row[9]);
            $this->assertSame('Not enough history yet', $row[10]);
            $this->assertSame('No trend yet', $row[12]);

            return true;
        });
    }

    public function test_the_history_export_lists_one_products_readings(): void
    {
        $id = $this->product();
        $this->competitor($id, '90.00', 24 * 40);
        $this->competitor($id, '80.00', 1);
        $this->competitor($this->product(), '5.00');
        Excel::fake();

        $this->actingAs($this->exporter)->get("/market-research/{$id}/export")->assertOk();

        Excel::assertDownloaded("market-research-history_{$id}_2026-06-30_120000.xlsx", function ($export) {
            $rows = $export->array();
            $this->assertCount(2, $rows);
            $this->assertSame('2026-06-30 11:00', $rows[0][1]);
            $this->assertSame('$80.00', $rows[0][4]);
            $this->assertSame('not reported', $rows[0][6]);

            return true;
        });
    }

    public function test_the_history_export_needs_the_export_permission(): void
    {
        $id = $this->product();

        $this->actingAs($this->viewer)->get("/market-research/{$id}/export")->assertForbidden();
        $this->actingAs($this->exporter)->get('/market-research/999999/export')->assertNotFound();
    }

    public function test_recent_alerts_are_listed_on_the_page(): void
    {
        $id = $this->product();
        $this->competitor($id, '80.00');
        MarketResearchAlert::create([
            'product_id' => $id, 'rule' => 'low_margin', 'message' => 'Margin <b>thin</b>', 'triggered_at' => now(),
        ]);

        // The list page also loads its filter dropdowns.
        Schema::table('sales_channels', fn (Blueprint $t) => $t->integer('active_status')->default(1));
        foreach (['categories', 'brands', 'warehouses', 'racks'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->nullable();
                $t->unsignedBigInteger('warehouse_id')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }

        $this->actingAs($this->viewer)->get('/market-research')
            ->assertOk()->assertSee('Recent alerts')->assertSee('Margin <b>thin</b>');
    }

    public function test_it_is_scheduled_hourly(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command, 'market-alerts:check'));

        $this->assertCount(1, $events);
        $this->assertSame('45 * * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }
}
