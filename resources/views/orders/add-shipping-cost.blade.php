@extends('layouts.app')

@section('header')
    <div class="page-header">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Add Shipping Cost</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                <li class="breadcrumb-item"><a href="{{ route('orders.index') }}">Orders</a></li>
                <li class="breadcrumb-item"><a href="{{ route('orders.zero-shipping') }}">Zero Shipping Orders</a></li>
                <li class="breadcrumb-item">Add Shipping Cost</li>
            </ul>
        </div>
    </div>
@endsection

@section('content')
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">Order {{ $order->order_number }}</h5>
            </div>
            <div class="card-body">
                <div class="mb-3 text-muted small">
                    {{ $order->salesChannel->name ?? 'Direct' }}
                    &middot; {{ optional($order->order_date)->format('M d, Y') ?? '—' }}
                    &middot; {{ $order->buyer_name ?? '—' }}
                    &middot; Total {{ $order->currency ?? 'USD' }} {{ number_format($order->total, 2) }}
                </div>

                <form method="POST" action="{{ route('orders.shipping-cost.store', $order->id) }}">
                    @csrf
                    <input type="hidden" name="return_url" value="{{ $returnUrl }}">

                    <div class="mb-3">
                        <label for="shipping_cost" class="form-label">Shipping Amount <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">{{ $order->currency ?? 'USD' }}</span>
                            <input type="number" step="0.01" min="0.01" name="shipping_cost" id="shipping_cost"
                                class="form-control @error('shipping_cost') is-invalid @enderror"
                                value="{{ old('shipping_cost') }}" placeholder="0.00" required autofocus>
                            @error('shipping_cost')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="shipping_carrier" class="form-label">Shipping Carrier <span class="text-danger">*</span></label>
                        <input type="text" name="shipping_carrier" id="shipping_carrier" list="carrierList"
                            class="form-control @error('shipping_carrier') is-invalid @enderror"
                            value="{{ old('shipping_carrier', $order->shipping_carrier) }}" placeholder="e.g., FedEx, UPS, USPS" required>
                        <datalist id="carrierList">
                            @foreach($carriers as $carrier)
                                <option value="{{ $carrier }}">
                            @endforeach
                        </datalist>
                        @error('shipping_carrier')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="feather-save me-2"></i>Save Shipping Cost</button>
                        <a href="{{ $returnUrl }}" class="btn btn-light-brand btn-sm">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection