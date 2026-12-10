@extends('layouts.app')

@section('header')
    <!-- [ page-header ] start -->
    <div class="page-header">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Purchase Report</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                <li class="breadcrumb-item"><a href="{{ route('reports.index') }}">Reports</a></li>
                <li class="breadcrumb-item">Purchase Report</li>
            </ul>
        </div>
        <div class="page-header-right ms-auto">
            <div class="page-header-right-items">
                <div class="d-flex align-items-center gap-2 page-header-right-items-wrapper">
                    <a href="{{ route('reports.supplier-ledger') }}" class="btn btn-light-brand">
                        <i class="feather-users me-2"></i>
                        <span>Supplier Ledger</span>
                    </a>
                    <a href="{{ route('reports.index') }}" class="btn btn-light-brand">
                        <i class="feather-arrow-left me-2"></i>
                        <span>Back to Reports</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <!-- [ page-header ] end -->
@endsection

@section('content')
    <!-- Filters Card -->
    <div class="col-12">
        <div class="card mb-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h5 class="card-title mb-0"><i class="feather-filter me-2"></i>Filters</h5>
                <a href="javascript:void(0);" class="avatar-text avatar-md text-primary" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
                    <i class="feather-minus toggle-icon"></i>
                </a>
            </div>
            <div class="collapse show" id="filterCollapse">
                <div class="card-body py-3">
                    <form action="{{ route('reports.purchase') }}" method="GET">
                        <div class="row g-3">
                            <div class="col-md-2">
                                <label class="form-label">From Date</label>
                                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ $dateFrom }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">To Date</label>
                                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ $dateTo }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Supplier</label>
                                <select name="supplier_id" class="form-select form-select-sm">
                                    <option value="">All Suppliers</option>
                                    @foreach ($suppliers as $supplier)
                                        <option value="{{ $supplier->id }}" {{ $supplierId == $supplier->id ? 'selected' : '' }}>
                                            {{ $supplier->full_name }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Warehouse</label>
                                <select name="warehouse_id" class="form-select form-select-sm">
                                    <option value="">All Warehouses</option>
                                    @foreach ($warehouses as $warehouse)
                                        <option value="{{ $warehouse->id }}" {{ $warehouseId == $warehouse->id ? 'selected' : '' }}>
                                            {{ $warehouse->name }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Status</label>
                                <select name="status" class="form-select form-select-sm">
                                    <option value="">All Status</option>
                                    <option value="pending" {{ $status == 'pending' ? 'selected' : '' }}>Pending</option>
                                    <option value="partial" {{ $status == 'partial' ? 'selected' : '' }}>Partial</option>
                                    <option value="received" {{ $status == 'received' ? 'selected' : '' }}>Received</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Group By</label>
                                <select name="group_by" class="form-select form-select-sm">
                                    <option value="supplier" {{ $groupBy == 'supplier' ? 'selected' : '' }}>Supplier</option>
                                    <option value="warehouse" {{ $groupBy == 'warehouse' ? 'selected' : '' }}>Warehouse</option>
                                    <option value="product" {{ $groupBy == 'product' ? 'selected' : '' }}>Product</option>
                                    <option value="category" {{ $groupBy == 'category' ? 'selected' : '' }}>Category</option>
                                    <option value="order" {{ $groupBy == 'order' ? 'selected' : '' }}>Order</option>
                                </select>
                            </div>
                            @include('partials.filters.multi-select-dropdown', ['name' => 'category_id', 'label' => 'Category', 'items' => $categories, 'selectedIds' => $categoryIds, 'idPrefix' => 'purchase_report_category'])
                            @include('partials.filters.multi-select-dropdown', ['name' => 'brand_id', 'label' => 'Brand', 'items' => $brands, 'selectedIds' => $brandIds, 'idPrefix' => 'purchase_report_brand'])
                        </div>
                        <div class="row mt-3">
                            <div class="col-12 d-flex align-items-end gap-2">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="feather-search me-2"></i>Generate Report
                                </button>
                                <a href="{{ route('reports.purchase') }}" class="btn btn-light-brand btn-sm">
                                    <i class="feather-refresh-cw me-2"></i>Reset
                                </a>
                                @if($purchases->isNotEmpty())
                                    <a href="{{ route('reports.purchase.export', request()->query()) }}" class="btn btn-success btn-sm">
                                        <i class="feather-download me-2"></i>Export to Excel
                                    </a>
                                @endif
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Summary Cards -->
    <div class="row mb-4">
        <!-- Purchase Summary -->
        <div class="col-lg-8">
            <div class="row">
                <div class="col-md-3">
                    <div class="card bg-soft-primary">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center justify-content-between">
                                <div>
                                    <h6 class="text-muted mb-1 small">Total Purchases @include('partials.info-tooltip', ['text' => 'Count of Purchase records with created_at in range, matching supplier/warehouse/status filters.'])</h6>
                                    <h4 class="mb-0 fw-bold">{{ $summary['total_purchases'] }}</h4>
                                </div>
                                <div class="avatar-text avatar-md bg-primary text-white rounded">
                                    <i class="feather-shopping-bag"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card bg-soft-warning">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center justify-content-between">
                                <div>
                                    <h6 class="text-muted mb-1 small">Pending @include('partials.info-tooltip', ['text' => 'Count within Total Purchases with purchase_status=pending.'])</h6>
                                    <h4 class="mb-0 fw-bold">{{ $summary['pending_count'] }}</h4>
                                </div>
                                <div class="avatar-text avatar-md bg-warning text-white rounded">
                                    <i class="feather-clock"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card bg-soft-info">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center justify-content-between">
                                <div>
                                    <h6 class="text-muted mb-1 small">Partial @include('partials.info-tooltip', ['text' => 'Count within Total Purchases with purchase_status=partial (some items received, not all).'])</h6>
                                    <h4 class="mb-0 fw-bold">{{ $summary['partial_count'] }}</h4>
                                </div>
                                <div class="avatar-text avatar-md bg-info text-white rounded">
                                    <i class="feather-loader"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card bg-soft-success">
                        <div class="card-body py-3">
                            <div class="d-flex align-items-center justify-content-between">
                                <div>
                                    <h6 class="text-muted mb-1 small">Received @include('partials.info-tooltip', ['text' => 'Count within Total Purchases with purchase_status=received (fully received).'])</h6>
                                    <h4 class="mb-0 fw-bold">{{ $summary['received_count'] }}</h4>
                                </div>
                                <div class="avatar-text avatar-md bg-success text-white rounded">
                                    <i class="feather-check-circle"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row mt-3">
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-body py-3">
                            <h6 class="text-muted mb-1 small">Total Ordered Value @include('partials.info-tooltip', ['text' => 'Sum of purchase_item.quantity x price across all matching purchases items. Units subtext = sum of quantity ordered.'])</h6>
                            <h4 class="mb-0 fw-bold text-primary">{{ number_format($summary['total_ordered_value'], 2) }}</h4>
                            <small class="text-muted">{{ number_format($summary['total_ordered_qty'], 0) }} units</small>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-body py-3">
                            <h6 class="text-muted mb-1 small">Total Received Value @include('partials.info-tooltip', ['text' => 'Sum of received_quantity x price. Units subtext = sum of quantity actually received (may be less than ordered).'])</h6>
                            <h4 class="mb-0 fw-bold text-success">{{ number_format($summary['total_received_value'], 2) }}</h4>
                            <small class="text-muted">{{ number_format($summary['total_received_qty'], 0) }} units</small>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card">
                        <div class="card-body py-3">
                            <h6 class="text-muted mb-1 small">Pending Value @include('partials.info-tooltip', ['text' => 'Total Ordered Value minus Total Received Value (value of goods ordered but not yet received).'])</h6>
                            <h4 class="mb-0 fw-bold text-warning">{{ number_format($summary['pending_value'], 2) }}</h4>
                            <small class="text-muted">{{ number_format($summary['total_ordered_qty'] - $summary['total_received_qty'], 0) }} units</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Accounting Sync Summary -->
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header">
                    <h5 class="card-title mb-0"><i class="feather-dollar-sign me-2"></i>Accounting Summary</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <tr>
                            <td class="text-muted">Related Bills: @include('partials.info-tooltip', ['text' => 'Count of Bill records for suppliers appearing in this purchase list, status unpaid/partially_paid/paid, bill_date in range.'])</td>
                            <td class="text-end fw-semibold">{{ $accountingSummary['total_bills'] }}</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Total Billed: @include('partials.info-tooltip', ['text' => 'Sum of bills.total_amount for those Related Bills.'])</td>
                            <td class="text-end fw-semibold">{{ number_format($accountingSummary['total_billed_amount'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Total Paid: @include('partials.info-tooltip', ['text' => 'Sum of bills.paid_amount for those Related Bills.'])</td>
                            <td class="text-end fw-semibold text-success">{{ number_format($accountingSummary['total_paid_amount'], 2) }}</td>
                        </tr>
                        <tr class="table-light">
                            <td class="fw-bold">Outstanding: @include('partials.info-tooltip', ['text' => 'Total Billed minus Total Paid.'])</td>
                            <td class="text-end fw-bold text-danger">{{ number_format($accountingSummary['outstanding_amount'], 2) }}</td>
                        </tr>
                    </table>
                    <hr>
                    <div class="d-flex justify-content-between small">
                        <span class="text-muted">Purchases vs Bills Diff: @include('partials.info-tooltip', ['text' => 'Total Received Value minus Total Billed. Positive = stock received but not yet billed by supplier; negative = billed for more than has been received.'])</span>
                        @php
                            $diff = $summary['total_received_value'] - $accountingSummary['total_billed_amount'];
                        @endphp
                        <span class="{{ $diff >= 0 ? 'text-warning' : 'text-success' }} fw-semibold">
                            {{ $diff >= 0 ? '+' : '' }}{{ number_format($diff, 2) }}
                        </span>
                    </div>
                    <small class="text-muted">
                        @if ($diff > 0)
                            Received stock not yet billed
                        @elseif ($diff < 0)
                            Billed more than received
                        @else
                            Fully reconciled
                        @endif
                    </small>
                </div>
            </div>
        </div>
    </div>

    <!-- Grouped Report Data -->
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="feather-layers me-2"></i>
                    Purchases by {{ ucfirst($groupBy) }}
                    <span class="badge bg-soft-primary text-primary ms-2">{{ \Carbon\Carbon::parse($dateFrom)->format('M d, Y') }} - {{ \Carbon\Carbon::parse($dateTo)->format('M d, Y') }}</span>
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                @include('partials.sortable-th', ['column' => 'name', 'label' => ucfirst($groupBy)])
                                @if ($groupBy === 'product')
                                    @include('partials.sortable-th', ['column' => 'sku', 'label' => 'SKU'])
                                    @include('partials.sortable-th', ['column' => 'avg_price', 'label' => 'Avg Price', 'class' => 'text-end'])
                                @endif
                                @include('partials.sortable-th', ['column' => 'purchase_count', 'label' => 'Purchases', 'class' => 'text-center'])
                                @include('partials.sortable-th', ['column' => 'ordered_qty', 'label' => 'Ordered Qty', 'class' => 'text-end'])
                                @include('partials.sortable-th', ['column' => 'received_qty', 'label' => 'Received Qty', 'class' => 'text-end'])
                                @include('partials.sortable-th', ['column' => 'ordered_value', 'label' => 'Ordered Value', 'class' => 'text-end'])
                                @include('partials.sortable-th', ['column' => 'received_value', 'label' => 'Received Value', 'class' => 'text-end'])
                                @include('partials.sortable-th', ['column' => 'pending', 'label' => 'Pending', 'class' => 'text-end'])
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($reportData as $group)
                                <tr>
                                    <td class="fw-semibold">
                                        @if ($groupBy === 'order' && !empty($group['purchase_id']))
                                            <a href="{{ route('purchases.show', $group['purchase_id']) }}">{{ $group['name'] }}</a>
                                        @else
                                            {{ $group['name'] }}
                                        @endif
                                    </td>
                                    @if ($groupBy === 'product')
                                        <td><code>{{ $group['sku'] ?? '-' }}</code></td>
                                        <td class="text-end">{{ number_format($group['avg_price'], 2) }}</td>
                                    @endif
                                    <td class="text-center">
                                        <span class="badge bg-soft-primary text-primary">{{ $group['purchase_count'] }}</span>
                                    </td>
                                    <td class="text-end">{{ number_format($group['ordered_qty'], 0) }}</td>
                                    <td class="text-end">{{ number_format($group['received_qty'], 0) }}</td>
                                    <td class="text-end">{{ number_format($group['ordered_value'], 2) }}</td>
                                    <td class="text-end text-success">{{ number_format($group['received_value'], 2) }}</td>
                                    <td class="text-end text-warning">{{ number_format($group['ordered_value'] - $group['received_value'], 2) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $groupBy === 'product' ? 9 : 7 }}" class="text-center py-5 text-muted">
                                        <i class="feather-shopping-bag" style="font-size: 3rem;"></i>
                                        <p class="mt-3">No purchases found for the selected period.</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if ($reportData->isNotEmpty())
                            <tfoot>
                                <tr class="table-light">
                                    <th>Totals</th>
                                    @if ($groupBy === 'product')
                                        <th></th>
                                        <th></th>
                                    @endif
                                    <th class="text-center">{{ $summary['total_purchases'] }}</th>
                                    <th class="text-end">{{ number_format($summary['total_ordered_qty'], 0) }}</th>
                                    <th class="text-end">{{ number_format($summary['total_received_qty'], 0) }}</th>
                                    <th class="text-end">{{ number_format($summary['total_ordered_value'], 2) }}</th>
                                    <th class="text-end text-success">{{ number_format($summary['total_received_value'], 2) }}</th>
                                    <th class="text-end text-warning">{{ number_format($summary['pending_value'], 2) }}</th>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Detailed Purchase List -->
    <div class="col-12 mt-4">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0"><i class="feather-list me-2"></i>Purchase Details</h5>
                <span class="badge bg-soft-secondary text-secondary">{{ $purchases->count() }} purchases</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                @include('partials.sortable-th', ['column' => 'date', 'label' => 'Date', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'po_number', 'label' => 'PO Number', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'supplier', 'label' => 'Supplier', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'warehouse', 'label' => 'Warehouse', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'items', 'label' => 'Items', 'class' => 'text-center', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'ordered_value', 'label' => 'Ordered Value', 'class' => 'text-end', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'received_value', 'label' => 'Received Value', 'class' => 'text-end', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                @include('partials.sortable-th', ['column' => 'status', 'label' => 'Status', 'class' => 'text-center', 'sortParam' => 'item_sort', 'dirParam' => 'item_direction'])
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($purchases as $purchase)
                                @php
                                    $orderedValue = $purchase->purchase_items->sum(fn($item) => $item->quantity * $item->price);
                                    $receivedValue = $purchase->purchase_items->sum(fn($item) => $item->received_quantity * $item->price);
                                @endphp
                                <tr>
                                    <td><span class="fs-12 text-muted">{{ $purchase->created_at->format('M d, Y') }}</span></td>
                                    <td class="fw-semibold">{{ $purchase->purchase_number }}</td>
                                    <td>{{ $purchase->supplier->full_name ?? '-' }}</td>
                                    <td>{{ $purchase->warehouse->name ?? '-' }}</td>
                                    <td class="text-center">
                                        <span class="badge bg-soft-secondary text-secondary">{{ $purchase->purchase_items->count() }}</span>
                                    </td>
                                    <td class="text-end">{{ number_format($orderedValue, 2) }}</td>
                                    <td class="text-end text-success">{{ number_format($receivedValue, 2) }}</td>
                                    <td class="text-center">
                                        @if ($purchase->purchase_status === 'pending')
                                            <span class="badge bg-soft-warning text-warning">Pending</span>
                                        @elseif ($purchase->purchase_status === 'partial')
                                            <span class="badge bg-soft-info text-info">Partial</span>
                                        @elseif ($purchase->purchase_status === 'received')
                                            <span class="badge bg-soft-success text-success">Received</span>
                                        @else
                                            <span class="badge bg-soft-secondary text-secondary">{{ ucfirst($purchase->purchase_status) }}</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <div class="hstack gap-2 justify-content-center">
                                            <a href="{{ route('purchases.show', $purchase->id) }}" class="avatar-text avatar-md" title="View">
                                                <i class="feather-eye"></i>
                                            </a>
                                            <a href="{{ route('reports.purchase.export-single', $purchase->id) }}" class="avatar-text avatar-md" title="Export to Excel">
                                                <i class="feather-download-cloud"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="text-center py-4 text-muted">
                                        No purchases found.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
