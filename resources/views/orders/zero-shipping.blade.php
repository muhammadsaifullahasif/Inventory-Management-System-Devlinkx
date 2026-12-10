@extends('layouts.app')

@section('header')
    <div class="page-header">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Zero Shipping Orders</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                <li class="breadcrumb-item"><a href="{{ route('orders.index') }}">Orders</a></li>
                <li class="breadcrumb-item">Zero Shipping Orders</li>
            </ul>
        </div>
    </div>
@endsection

@section('content')
    <!-- Stats -->
    <div class="row mb-3">
        <div class="col-md-3">
            <div class="card">
                <div class="card-body">
                    <div class="text-muted fs-12">Orders With Zero Shipping (all time)</div>
                    <h4 class="mb-0">{{ $stats['total_orders'] }}</h4>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body">
                    <div class="text-muted fs-12">Matching Current Filters</div>
                    <h4 class="mb-0">{{ $stats['filtered_orders'] }}</h4>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <div class="card mb-3">
        <div class="card-body py-3">
            <form action="{{ route('orders.zero-shipping') }}" method="GET">
        <div class="row g-3">
            <div class="col-md-2">
                <label class="form-label">Search</label>
                <input type="text" name="search" class="form-control form-control-sm" placeholder="Order #, Email, Name..." value="{{ request('search') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label">Sales Channel</label>
                <select name="sales_channel_id" class="form-select form-select-sm">
                    <option value="">All Channels</option>
                    @foreach($salesChannels as $channel)
                        <option value="{{ $channel->id }}" {{ request('sales_channel_id') == $channel->id ? 'selected' : '' }}>{{ $channel->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Status</label>
                <select name="order_status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="pending" {{ request('order_status') == 'pending' ? 'selected' : '' }}>Awaiting Payment</option>
                    <option value="processing" {{ request('order_status') == 'processing' ? 'selected' : '' }}>Processing</option>
                    <option value="shipped" {{ request('order_status') == 'shipped' ? 'selected' : '' }}>Shipped / Fulfilled</option>
                    <option value="delivered" {{ request('order_status') == 'delivered' ? 'selected' : '' }}>Delivered</option>
                    <option value="ready_for_pickup" {{ request('order_status') == 'ready_for_pickup' ? 'selected' : '' }}>Ready for Pickup</option>
                    <option value="cancellation_requested" {{ request('order_status') == 'cancellation_requested' ? 'selected' : '' }}>Cancellation Requested</option>
                    <option value="cancelled" {{ request('order_status') == 'cancelled' ? 'selected' : '' }}>Cancelled</option>
                    <option value="refunded" {{ request('order_status') == 'refunded' ? 'selected' : '' }}>Refunded</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Return Status</label>
                <select name="return_status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="requested" {{ request('return_status') == 'requested' ? 'selected' : '' }}>Requested</option>
                    <option value="return_requested" {{ request('return_status') == 'return_requested' ? 'selected' : '' }}>Return Requested</option>
                    <option value="approved" {{ request('return_status') == 'approved' ? 'selected' : '' }}>Approved</option>
                    <option value="return_shipped" {{ request('return_status') == 'return_shipped' ? 'selected' : '' }}>Return Shipped</option>
                    <option value="return_delivered" {{ request('return_status') == 'return_delivered' ? 'selected' : '' }}>Return Delivered</option>
                    <option value="return_received" {{ request('return_status') == 'return_received' ? 'selected' : '' }}>Return Received</option>
                    <option value="action_required" {{ request('return_status') == 'action_required' ? 'selected' : '' }}>Action Required</option>
                    <option value="escalated" {{ request('return_status') == 'escalated' ? 'selected' : '' }}>Escalated</option>
                    <option value="declined" {{ request('return_status') == 'declined' ? 'selected' : '' }}>Declined</option>
                    <option value="refunded" {{ request('return_status') == 'refunded' ? 'selected' : '' }}>Refunded</option>
                    <option value="closed" {{ request('return_status') == 'closed' ? 'selected' : '' }}>Closed</option>
                    <option value="none" {{ request('return_status') == 'none' ? 'selected' : '' }}>No Return</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Stock at Order Time</label>
                <select name="stock_at_order" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="out_of_stock" {{ request('stock_at_order') == 'out_of_stock' ? 'selected' : '' }}>Out of Stock</option>
                    <option value="in_stock" {{ request('stock_at_order') == 'in_stock' ? 'selected' : '' }}>In Stock</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Ship By Deadline</label>
                <select name="shipment_deadline" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="overdue" {{ request('shipment_deadline') == 'overdue' ? 'selected' : '' }}>Overdue</option>
                    <option value="today" {{ request('shipment_deadline') == 'today' ? 'selected' : '' }}>Due Today</option>
                    <option value="tomorrow" {{ request('shipment_deadline') == 'tomorrow' ? 'selected' : '' }}>Due Tomorrow</option>
                    <option value="this_week" {{ request('shipment_deadline') == 'this_week' ? 'selected' : '' }}>Due This Week</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">From Date</label>
                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ request('date_from') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label">To Date</label>
                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ request('date_to') }}">
            </div>
            @include('partials.filters.multi-select-dropdown', ['name' => 'category_id', 'label' => 'Category', 'items' => $categories, 'selectedIds' => $categoryIds, 'idPrefix' => 'zero_ship_category'])
            @include('partials.filters.multi-select-dropdown', ['name' => 'brand_id', 'label' => 'Brand', 'items' => $brands, 'selectedIds' => $brandIds, 'idPrefix' => 'zero_ship_brand'])
            <div class="col-md-3 d-flex align-items-end gap-2">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="feather-search me-2"></i>Filter
                </button>
                <a href="{{ route('orders.zero-shipping') }}" class="btn btn-light-brand btn-sm">
                    <i class="feather-x me-2"></i>Clear
                </a>
                <a href="{{ route('orders.zero-shipping.export', request()->query()) }}" class="btn btn-success btn-sm">
                    <i class="feather-download me-2"></i>Export
                </a>
            </div>
        </div>
    </form>
        </div>
    </div>

    <!-- Orders list -->
    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            @php
                                $currentSort = request('sort_by', 'order_date');
                                $currentOrder = request('sort_order', 'desc');
                                $sortable = ['order_date' => 'Order Date', 'order_number' => 'Order #'];
                                $endSortable = ['subtotal' => 'Subtotal', 'total' => 'Total'];
                                $sortLink = function ($key, $label, $end = false) use ($currentSort, $currentOrder) {
                                    $isActive = $currentSort === $key;
                                    $next = ($isActive && $currentOrder === 'asc') ? 'desc' : 'asc';
                                    $url = request()->fullUrlWithQuery(['sort_by' => $key, 'sort_order' => $next]);
                                    $arrow = $isActive ? ' <i class="feather-arrow-' . ($currentOrder === 'asc' ? 'up' : 'down') . ' fs-12"></i>' : '';

                                    return '<a href="' . e($url) . '" class="text-dark text-decoration-none ' . ($isActive ? 'fw-semibold' : '') . '">' . e($label) . $arrow . '</a>';
                                };
                            @endphp
                            <th>{!! $sortLink('order_number', 'Order #') !!}</th>
                            <th>Channel</th>
                            <th>Buyer</th>
                            <th>{!! $sortLink('order_date', 'Order Date') !!}</th>
                            <th>Status</th>
                            <th>Payment</th>
                            <th class="text-end">{!! $sortLink('subtotal', 'Subtotal') !!}</th>
                            <th class="text-end">Shipping</th>
                            <th class="text-end">{!! $sortLink('total', 'Total') !!}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($orders as $order)
                            <tr>
                                <td class="fw-semibold">
                                    <a href="{{ route('orders.show', $order->id) }}">{{ $order->order_number }}</a>
                                    @if($order->channel_order_id)
                                        <br><small class="text-muted fw-normal">{{ $order->channel_order_id }}</small>
                                    @endif
                                </td>
                                <td>{{ $order->salesChannel->name ?? '—' }}</td>
                                <td>{{ $order->buyer_name ?? '—' }}</td>
                                <td>{{ optional($order->order_date)->format('M d, Y') ?? '—' }}</td>
                                <td><span class="badge bg-soft-primary text-primary">{{ ucfirst(str_replace('_', ' ', $order->order_status)) }}</span></td>
                                <td><span class="badge bg-soft-secondary text-secondary">{{ ucfirst(str_replace('_', ' ', $order->payment_status)) }}</span></td>
                                <td class="text-end">{{ number_format($order->subtotal, 2) }}</td>
                                <td class="text-end text-danger">{{ number_format($order->shipping_cost ?? 0, 2) }}</td>
                                <td class="text-end">{{ $order->currency ?? 'USD' }} {{ number_format($order->total, 2) }}</td>
                                <td class="text-end">
                                    <div class="hstack gap-2 justify-content-end">
                                        <a href="{{ route('orders.shipping-cost.create', ['id' => $order->id, 'return_url' => request()->fullUrl()]) }}" class="btn btn-xs btn-primary">
                                            <i class="feather-plus me-1"></i>Add Shipping Cost
                                        </a>
                                        <a href="{{ route('orders.show', $order->id) }}" class="avatar-text avatar-md" title="View"><i class="feather-eye"></i></a>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="text-center text-muted py-4">No orders with zero shipping cost found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3">
                {{ $orders->appends(request()->query())->links('pagination::bootstrap-5') }}
            </div>
        </div>
    </div>
@endsection