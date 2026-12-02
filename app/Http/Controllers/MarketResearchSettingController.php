<?php

namespace App\Http\Controllers;

use App\Models\MarketResearchSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Spatie\Permission\Middleware\PermissionMiddleware;

/**
 * Settings > Market Research: the fee, ad, shipping and tax assumptions behind the profit estimates.
 */
class MarketResearchSettingController extends Controller
{
    public function __construct()
    {
        $this->middleware(PermissionMiddleware::using('manage market-research-settings'));
    }

    public function edit(): View
    {
        return view('settings.market-research', ['settings' => MarketResearchSetting::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'final_value_fee_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'ad_rate_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'fixed_fee_per_order' => ['required', 'numeric', 'min:0', 'max:999'],
            'default_shipping_cost' => ['required', 'numeric', 'min:0', 'max:9999'],
            'tax_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'alert_competitor_cheaper_enabled' => ['sometimes', 'boolean'],
            'alert_competitor_cheaper_pct' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'alert_price_drop_enabled' => ['sometimes', 'boolean'],
            'alert_price_drop_pct' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'alert_demand_drop_enabled' => ['sometimes', 'boolean'],
            'alert_demand_drop_points' => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            'alert_low_margin_enabled' => ['sometimes', 'boolean'],
            'alert_min_margin_pct' => ['sometimes', 'required', 'numeric', 'min:-100', 'max:100'],
            'alert_cooldown_hours' => ['sometimes', 'required', 'integer', 'min:1', 'max:2160'],
            'alert_email_enabled' => ['sometimes', 'boolean'],
        ]);

        ($row = MarketResearchSetting::query()->first() ?? new MarketResearchSetting())->fill($data)->save();

        return redirect()->route('settings.market-research.edit')->with('success', 'Market Research settings updated.');
    }
}
