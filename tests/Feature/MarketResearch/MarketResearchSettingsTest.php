<?php

namespace Tests\Feature\MarketResearch;

use App\Models\MarketResearchSetting;
use App\Models\Product;
use App\Models\ProductPriceComparison;
use App\Models\User;
use App\Services\MarketResearch\PriceStatistics;
use App\Services\MarketResearch\ProductCostResolver;
use App\Services\MarketResearch\ProductMarketSummary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesMessagingTables;
use Tests\TestCase;

/**
 * Phase 3: settings storage and permission, cost lookup, and margins on the summary.
 */
class MarketResearchSettingsTest extends TestCase
{
    use CreatesMessagingTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMessagingTables();
        $this->createAuthTables();
        Schema::table('permissions', fn (Blueprint $t) => $t->string('category')->nullable());

        (require database_path('migrations/2026_12_02_110000_create_market_research_settings_table.php'))->up();

        Schema::create('product_stocks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->decimal('quantity', 15, 4)->default(0);
            $t->decimal('avg_cost', 15, 4)->default(0);
        });
    }

    private function userWith(?string $permission): User
    {
        $user = User::forceCreate(['name' => 'Tester']);
        if ($permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function payload(array $override = []): array
    {
        return $override + [
            'final_value_fee_pct' => '12.50',
            'ad_rate_pct' => '3.00',
            'fixed_fee_per_order' => '0.40',
            'default_shipping_cost' => '4.25',
            'tax_pct' => '1.50',
        ];
    }

    // ------------------------------------------------------------- settings

    public function test_the_migration_seeds_sensible_defaults(): void
    {
        $s = MarketResearchSetting::current();

        $this->assertSame('13.25', $s->final_value_fee_pct);
        $this->assertSame('2.00', $s->ad_rate_pct);
        $this->assertSame('0.30', $s->fixed_fee_per_order);
        $this->assertSame(1, MarketResearchSetting::count());
    }

    public function test_the_page_needs_the_manage_permission(): void
    {
        // Users are created up front: creating one after a request has run would hit the audit log.
        [$nobody, $viewer, $manager] = [$this->userWith(null), $this->userWith('view market-research'), $this->userWith('manage market-research-settings')];

        $this->actingAs($nobody)->get('/settings/market-research')->assertForbidden();
        $this->actingAs($viewer)->get('/settings/market-research')->assertForbidden();
        $this->actingAs($manager)->get('/settings/market-research')
            ->assertOk()->assertSee('Profit Estimate Assumptions');
    }

    public function test_only_users_with_the_permission_can_save(): void
    {
        [$viewer, $manager] = [$this->userWith('view market-research'), $this->userWith('manage market-research-settings')];

        $this->actingAs($viewer)
            ->put('/settings/market-research', $this->payload())->assertForbidden();
        $this->assertSame('13.25', MarketResearchSetting::current()->final_value_fee_pct);

        $this->actingAs($manager)
            ->put('/settings/market-research', $this->payload())->assertRedirect();

        $s = MarketResearchSetting::current();
        $this->assertSame('12.50', $s->final_value_fee_pct);
        $this->assertSame('4.25', $s->default_shipping_cost);
        $this->assertSame(1, MarketResearchSetting::count(), 'updates the single row');
    }

    public function test_invalid_values_are_rejected(): void
    {
        $user = $this->userWith('manage market-research-settings');

        $this->actingAs($user)->put('/settings/market-research', $this->payload(['final_value_fee_pct' => '120']))
            ->assertSessionHasErrors('final_value_fee_pct');
        $this->actingAs($user)->put('/settings/market-research', $this->payload(['tax_pct' => '-1']))
            ->assertSessionHasErrors('tax_pct');
        $this->actingAs($user)->put('/settings/market-research', $this->payload(['ad_rate_pct' => '']))
            ->assertSessionHasErrors('ad_rate_pct');
        $this->assertSame('13.25', MarketResearchSetting::current()->final_value_fee_pct);
    }

    public function test_the_seeder_creates_the_permission(): void
    {
        $this->seed(\Database\Seeders\ModulePermissionsSeeder::class);

        $this->assertTrue(Permission::where('name', 'manage market-research-settings')->exists());
    }

    // ----------------------------------------------------------------- cost

    public function test_cost_is_quantity_weighted_and_ignores_unknown_costs(): void
    {
        DB::table('product_stocks')->insert([
            ['product_id' => 1, 'quantity' => 10, 'avg_cost' => 10],
            ['product_id' => 1, 'quantity' => 30, 'avg_cost' => 20],   // weighted: (100 + 600) / 40 = 17.5
            ['product_id' => 2, 'quantity' => 0, 'avg_cost' => 8],     // out of stock: plain average of recorded costs
            ['product_id' => 2, 'quantity' => 0, 'avg_cost' => 12],
            ['product_id' => 3, 'quantity' => 5, 'avg_cost' => 0],     // zero cost = unknown
        ]);

        $costs = (new ProductCostResolver())->forProducts([1, 2, 3, 4]);

        $this->assertSame(17.5, $costs[1]);
        $this->assertSame(10.0, $costs[2]);
        $this->assertArrayNotHasKey(3, $costs);
        $this->assertArrayNotHasKey(4, $costs);
        $this->assertSame([], (new ProductCostResolver())->forProducts([]));
    }

    // -------------------------------------------------------------- summary

    public function test_summary_reports_margin_now_and_at_the_median(): void
    {
        $settings = ['final_value_fee_pct' => 10, 'ad_rate_pct' => 0, 'fixed_fee_per_order' => 0, 'default_shipping_cost' => 0, 'tax_pct' => 0];

        $product = new Product(['price' => '100.00']);
        $product->setRelation('priceComparisons', collect([
            new ProductPriceComparison(['competitor_seller' => 'a', 'competitor_price' => '80.00', 'currency' => 'USD']),
            new ProductPriceComparison(['competitor_seller' => 'b', 'competitor_price' => '80.00', 'currency' => 'USD']),
        ]));

        $summary = new ProductMarketSummary(new PriceStatistics());

        $known = $summary->forProduct($product, 50.0, $settings);
        $this->assertSame(40.0, $known['margin']['current']['margin_pct']);   // (100 - 10 - 50) / 100
        $this->assertSame(27.5, $known['margin']['at_median']['margin_pct']); // (80 - 8 - 50) / 80

        $unknown = $summary->forProduct($product, null, $settings);
        $this->assertFalse($unknown['margin']['current']['cost_known']);
        $this->assertNull($unknown['margin']['current']['margin_pct']);
        $this->assertNull($unknown['margin']['at_median']['margin_pct']);

        $this->assertNull($summary->forProduct($product)['margin'], 'no settings, no margin block');
    }
}
