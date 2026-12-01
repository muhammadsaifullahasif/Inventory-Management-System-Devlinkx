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

            <div class="col-12 mb-4 mt-3">
                <button type="submit" class="btn btn-primary">
                    <i class="feather-save me-2"></i>Save Settings
                </button>
            </div>
        </form>
    </div>
@endsection
