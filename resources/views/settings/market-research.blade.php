@extends('layouts.app')

@section('header')
    <div class="page-header">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Settings</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                <li class="breadcrumb-item">Settings</li>
                <li class="breadcrumb-item">Market Research</li>
            </ul>
        </div>
    </div>
@endsection

@section('content')
    @include('settings._nav')

    @if(session('success'))
        <div class="col-12">
            <div class="alert alert-success">{{ session('success') }}</div>
        </div>
    @endif

    @if($errors->any())
        <div class="col-12">
            <div class="alert alert-danger">
                <ul class="mb-0">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    <div class="col-12">
        <form action="{{ route('settings.market-research.update') }}" method="POST">
            @csrf
            @method('PUT')

            <div class="card">
                <div class="card-header">
                    <h5 class="card-title"><i class="feather-percent me-2"></i>Profit Estimate Assumptions</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        @php
                            $fields = [
                                'final_value_fee_pct' => ['eBay final value fee (%)', 'Percentage of the sell price.'],
                                'ad_rate_pct' => ['Promoted listing ad rate (%)', 'Percentage of the sell price.'],
                                'fixed_fee_per_order' => ['Fixed fee per order ($)', 'Added once per order.'],
                                'default_shipping_cost' => ['Default shipping cost ($)', 'Your cost to ship one order. 0 means shipping is ignored.'],
                                'tax_pct' => ['Tax (%)', 'Percentage of the sell price deducted from profit.'],
                            ];
                        @endphp
                        @foreach($fields as $name => [$label, $help])
                            <div class="col-md-4">
                                <label for="{{ $name }}" class="form-label">{{ $label }}</label>
                                <input type="number" step="0.01" min="0" class="form-control @error($name) is-invalid @enderror"
                                       id="{{ $name }}" name="{{ $name }}" value="{{ old($name, $settings->$name) }}" required>
                                <div class="fs-12 text-muted mt-1">{{ $help }}</div>
                            </div>
                        @endforeach
                    </div>
                    <div class="fs-12 text-muted mt-3">
                        Profit = price − unit cost − fees − ad cost − tax − shipping. Unit cost is the current average cost from stock records.
                    </div>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-header">
                    <h5 class="card-title"><i class="feather-bell me-2"></i>Alerts</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        @php
                            $alertRules = [
                                ['alert_competitor_cheaper_enabled', 'alert_competitor_cheaper_pct', 'A competitor is cheaper than us', 'by more than (% of our price)', '0.01', 0],
                                ['alert_price_drop_enabled', 'alert_price_drop_pct', 'A competitor dropped their price', 'by more than (%) since the previous reading', '0.01', 0],
                                ['alert_demand_drop_enabled', 'alert_demand_drop_points', 'Demand score fell', 'by more than (points) week over week', '1', 0],
                                ['alert_low_margin_enabled', 'alert_min_margin_pct', 'Our margin is too low', 'below (%) at our current price', '0.01', -100],
                            ];
                        @endphp
                        @foreach($alertRules as [$toggle, $field, $label, $help, $step, $min])
                            <div class="col-md-6">
                                <div class="form-check form-switch mb-1">
                                    <input type="hidden" name="{{ $toggle }}" value="0">
                                    <input type="checkbox" class="form-check-input" id="{{ $toggle }}" name="{{ $toggle }}" value="1" @checked(old($toggle, $settings->$toggle))>
                                    <label class="form-check-label" for="{{ $toggle }}">{{ $label }}</label>
                                </div>
                                <input type="number" step="{{ $step }}" min="{{ $min }}" class="form-control @error($field) is-invalid @enderror"
                                       name="{{ $field }}" value="{{ old($field, $settings->$field) }}" aria-label="{{ $label }} threshold" required>
                                <div class="fs-12 text-muted mt-1">{{ $help }}</div>
                            </div>
                        @endforeach
                        <div class="col-md-6">
                            <label for="alert_cooldown_hours" class="form-label">Cooldown (hours)</label>
                            <input type="number" step="1" min="1" max="2160" class="form-control @error('alert_cooldown_hours') is-invalid @enderror"
                                   id="alert_cooldown_hours" name="alert_cooldown_hours" value="{{ old('alert_cooldown_hours', $settings->alert_cooldown_hours) }}" required>
                            <div class="fs-12 text-muted mt-1">The same alert for the same product is not repeated within this period.</div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch mt-4">
                                <input type="hidden" name="alert_email_enabled" value="0">
                                <input type="checkbox" class="form-check-input" id="alert_email_enabled" name="alert_email_enabled" value="1" @checked(old('alert_email_enabled', $settings->alert_email_enabled))>
                                <label class="form-check-label" for="alert_email_enabled">Also email admins</label>
                            </div>
                            <div class="fs-12 text-muted mt-1">Alerts always appear in the notification bell. Each hourly check sends at most one summary.</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 mb-4 mt-3">
                <button type="submit" class="btn btn-primary">
                    <i class="feather-save me-2"></i>Save Settings
                </button>
            </div>
        </form>
    </div>
@endsection
