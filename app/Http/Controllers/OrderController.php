<?php

namespace App\Http\Controllers;

use Exception;
use Carbon\Carbon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shipping;
use App\Models\SalesChannel;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\ShippingService;
use App\Services\Ebay\EbayFinanceSyncService;
use App\Models\Category;
use App\Models\Brand;
use App\Traits\FiltersByCatalog;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Middleware\PermissionMiddleware;

class OrderController extends Controller
{
    use FiltersByCatalog;

    protected ShippingService $shippingService;

    public function __construct(ShippingService $shippingService)
    {
        $this->shippingService = $shippingService;

        $this->middleware(PermissionMiddleware::using('view orders'), ['only' => [
            'index', 'show', 'getByEbayOrderId', 'rateInfo', 'getShippingRates', 'statistics',
            'export', 'outOfStockOrders', 'exportOutOfStockOrders',
            'unmatchedSkus', 'exportUnmatchedSkus', 'zeroShippingOrders', 'exportZeroShippingOrders', 'returnsRefunds', 'exportReturnsRefunds',
        ]]);
        $this->middleware(PermissionMiddleware::using('add orders'), ['only' => ['create', 'store']]);
        $this->middleware(PermissionMiddleware::using('edit orders'), ['only' => [
            'edit', 'update', 'markAsShipped', 'cancel', 'syncEbayOrderStatus', 'refund',
            'partialRefund', 'updateRefundAmount', 'generateShippingLabel', 'generateMultiPackageLabels',
            'downloadLabel', 'cancelLabel', 'closeFedExShipments', 'addShippingCost', 'storeShippingCost',
        ]]);
        $this->middleware(PermissionMiddleware::using('delete orders'), ['only' => ['destroy', 'bulkDelete']]);
    }

    /**
     * Display a listing of orders
     */
    public function index(Request $request)
    {
        $query = $this->buildOrdersQuery($request);

        $categoryIds = $this->catalogIds($request, 'category_id');
        $brandIds = $this->catalogIds($request, 'brand_id');

        // Sort
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        // Paginate
        $perPage = $request->input('per_page', 25);
        $orders = $query->paginate($perPage);

        // Get sales channels for filter dropdown
        $salesChannels = SalesChannel::all();
        $categories = Category::orderBy('name')->get();
        $brands = Brand::orderBy('name')->get();

        // Get active carriers for the ship modal
        $shippingCarriers = Shipping::where('active_status', '1')
            ->where('delete_status', '0')
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'is_default']);

        // Return JSON if requested via API
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => $orders,
            ]);
        }

        // return $orders;
        return view('orders.index', compact('orders', 'salesChannels', 'shippingCarriers', 'perPage', 'categories', 'brands', 'categoryIds', 'brandIds'));
    }

    /**
     * Export the orders list to Excel, applying the same filters as the index page.
     */
    public function export(Request $request)
    {
        $orders = $this->buildOrdersQuery($request)
            ->orderBy('created_at', 'desc')
            ->get();

        return Excel::download(
            new \App\Exports\OrdersExport($orders),
            'orders-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    /**
     * Build the filtered orders query shared by the index page and its export.
     */
    protected function buildOrdersQuery(Request $request)
    {
        $query = Order::with(['items', 'salesChannel'])
            ->withSum(['items as total_cost' => function ($query) {
                $query->where('is_bundle_summary', 0);
            }], 'cost_at_sale');

        // Filter by sales channel
        if ($request->filled('sales_channel_id')) {
            $query->where('sales_channel_id', $request->sales_channel_id);
        }

        // Filter by order status
        if ($request->filled('order_status')) {
            $query->where('order_status', $request->order_status);
        }

        // Filter by payment status
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        // Filter by fulfillment status
        if ($request->filled('fulfillment_status')) {
            $query->where('fulfillment_status', $request->fulfillment_status);
        }

        // Filter by return status
        if ($request->filled('return_status')) {
            if ($request->return_status === 'none') {
                $query->whereNull('return_status');
            } else {
                $query->where('return_status', $request->return_status);
            }
        }

        // Filter by stock status at the time the order arrived
        if ($request->stock_at_order === 'out_of_stock') {
            $query->whereHas('items', fn ($q) => $q->where('was_out_of_stock', true));
        } elseif ($request->stock_at_order === 'in_stock') {
            $query->whereDoesntHave('items', fn ($q) => $q->where('was_out_of_stock', true));
        }

        // Filter by date range
        if ($request->filled('date_from')) {
            $query->whereDate('order_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('order_date', '<=', $request->date_to);
        }

        // Filter by product category/brand (multi-select)
        $categoryIds = $this->catalogIds($request, 'category_id');
        $brandIds = $this->catalogIds($request, 'brand_id');
        $this->applyCategoryBrandFilter($query, 'items.product', $categoryIds, $brandIds);

        // Search by order number, buyer email, or eBay order ID
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('channel_order_id', 'like', "%{$search}%")
                    ->orWhere('buyer_email', 'like', "%{$search}%")
                    ->orWhere('buyer_name', 'like', "%{$search}%")
                    ->orWhereHas('items', function ($itemQuery) use ($search) {
                        $itemQuery->where('sku', 'like', "%{$search}%")
                            ->orWhere('title', 'like', "%{$search}%");
                    });
            });
        }

        // Filter by shipment deadline
        if ($request->filled('shipment_deadline')) {
            $deadlineFilter = $request->shipment_deadline;

            // Exclude already shipped/cancelled/refunded orders from deadline filters
            $query->whereNotIn('order_status', ['shipped', 'delivered', 'cancelled', 'refunded']);

            switch ($deadlineFilter) {
                case 'overdue':
                    $query->whereNotNull('shipment_deadline')
                        ->where('shipment_deadline', '<', now());
                    break;

                case 'today':
                    $query->whereNotNull('shipment_deadline')
                        ->whereDate('shipment_deadline', today());
                    break;

                case 'tomorrow':
                    $query->whereNotNull('shipment_deadline')
                        ->whereDate('shipment_deadline', today()->addDay());
                    break;

                case 'this_week':
                    $query->whereNotNull('shipment_deadline')
                        ->where('shipment_deadline', '>=', now())
                        ->where('shipment_deadline', '<=', now()->endOfWeek());
                    break;
            }
        }

        return $query;
    }

    /**
     * Show the form for creating a new order (for web views)
     */
    public function create()
    {
        $salesChannels = SalesChannel::all();

        return view('orders.create', compact('salesChannels'));
    }

    /**
     * Store a newly created order
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_channel_id' => 'required|exists:sales_channels,id',
            'buyer_email' => 'nullable|email',
            'buyer_name' => 'nullable|string|max:255',
            'shipping_name' => 'nullable|string|max:255',
            'shipping_address_line1' => 'nullable|string',
            'shipping_city' => 'nullable|string|max:255',
            'shipping_state' => 'nullable|string|max:255',
            'shipping_postal_code' => 'nullable|string|max:50',
            'shipping_country' => 'nullable|string|max:10',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.title' => 'required|string',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        try {
            DB::beginTransaction();

            // Calculate totals
            $subtotal = 0;
            foreach ($validated['items'] as $item) {
                $subtotal += $item['quantity'] * $item['unit_price'];
            }

            $shippingCost = $request->input('shipping_cost', 0);
            $tax = $request->input('tax', 0);
            $discount = $request->input('discount', 0);
            $total = $subtotal + $shippingCost + $tax - $discount;

            // Create order
            $order = Order::create([
                'order_number' => Order::generateOrderNumber(),
                'sales_channel_id' => $validated['sales_channel_id'],
                'buyer_email' => $validated['buyer_email'] ?? null,
                'buyer_name' => $validated['buyer_name'] ?? null,
                'shipping_name' => $validated['shipping_name'] ?? null,
                'shipping_address_line1' => $validated['shipping_address_line1'] ?? null,
                'shipping_city' => $validated['shipping_city'] ?? null,
                'shipping_state' => $validated['shipping_state'] ?? null,
                'shipping_postal_code' => $validated['shipping_postal_code'] ?? null,
                'shipping_country' => $validated['shipping_country'] ?? null,
                'subtotal' => $subtotal,
                'shipping_cost' => $shippingCost,
                'tax' => $tax,
                'discount' => $discount,
                'total' => $total,
                'currency' => $request->input('currency', 'USD'),
                'order_status' => 'pending',
                'payment_status' => $request->input('payment_status', 'pending'),
                'fulfillment_status' => 'unfulfilled',
                'order_date' => now(),
            ]);

            // Create order items
            foreach ($validated['items'] as $itemData) {
                $order->items()->create([
                    'product_id' => $itemData['product_id'] ?? null,
                    'title' => $itemData['title'],
                    'sku' => $itemData['sku'] ?? null,
                    'quantity' => $itemData['quantity'],
                    'unit_price' => $itemData['unit_price'],
                    'total_price' => $itemData['quantity'] * $itemData['unit_price'],
                    'currency' => $request->input('currency', 'USD'),
                ]);

            }

            DB::commit();

            // Validate shipping address if a carrier has address validation enabled
            if ($order->shipping_address_line1) {
                $this->shippingService->validateOrderAddress($order);
            }

            return response()->json([
                'success' => true,
                'message' => 'Order created successfully',
                'data' => $order->load('items'),
            ], 201);

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Failed to create order', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create order: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified order
     */
    public function show(Request $request, string $id)
    {
        $order = Order::with(['items.product.product_meta', 'metas', 'salesChannel', 'returns.items.orderItem', 'labelGeneratedBy'])->find($id);

        if (!$order) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found',
                ], 404);
            }
            abort(404, 'Order not found');
        }

        // Prepare meta data for easier access in view
        $metaData = [];
        foreach ($order->metas as $meta) {
            $metaData[$meta->meta_key] = $meta->value_as_array ?? $meta->meta_value;
        }

        // Return JSON if requested via API
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => $order,
            ]);
        }

        $shippingCarriers = Shipping::where('active_status', '1')
            ->where('delete_status', '0')
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'is_default']);

        $earningsBreakdown = $order->isEbayOrder() && $order->channel_financials_synced_at
            ? app(EbayFinanceSyncService::class)->buildEarningsBreakdown($order)
            : null;

        $messageThreads = $this->linkedMessageThreads($order);

        return view('orders.show', compact('order', 'metaData', 'shippingCarriers', 'earningsBreakdown', 'messageThreads'));
    }

    /**
     * Buyer conversations linked to this order, each with its latest few messages (internal notes left out).
     * Empty for users who cannot open the inbox, and if the messaging tables are not migrated yet.
     */
    private function linkedMessageThreads(Order $order): \Illuminate\Support\Collection
    {
        if (!auth()->user()?->can('view messages')) {
            return collect();
        }

        try {
            return $order->messageThreads()
                ->with('salesChannel:id,name')
                ->orderByDesc('last_message_at')
                ->get()
                ->each(fn ($thread) => $thread->setRelation('recentMessages', $thread->messages()
                    ->where('direction', '!=', 'internal_note')
                    ->latest('sent_at')->latest('id')->limit(3)->get()->reverse()->values()));
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * Show the form for editing the specified order (for web views)
     */
    public function edit(Request $request, string $id)
    {
        $order = Order::with(['items.product', 'salesChannel'])->findOrFail($id);
        $salesChannels = SalesChannel::all();
        $products = Product::where('delete_status', '0')
            ->orderBy('name')
            ->get(['id', 'name', 'sku']);

        // Coming from the Unmatched SKUs page: also list every other order that
        // has this same unmatched SKU, so they can all be matched in one go.
        $matchSku = trim((string) $request->query('sku', ''));
        $otherItems = collect();
        if ($matchSku !== '') {
            $otherItems = OrderItem::with('order.salesChannel')
                ->whereNull('product_id')
                ->where('sku', $matchSku)
                ->where('order_id', '!=', $order->id)
                ->orderByDesc('id')
                ->get();
        }

        return view('orders.edit', compact('order', 'salesChannels', 'products', 'matchSku', 'otherItems'));
    }

    /**
     * Update the specified order
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        $validated = $request->validate([
            'order_status' => 'nullable|in:pending,processing,shipped,delivered,cancelled,refunded,ready_for_pickup,cancellation_requested',
            'payment_status' => 'nullable|in:pending,paid,refunded,failed,awaiting_payment',
            'fulfillment_status' => 'nullable|in:unfulfilled,partially_fulfilled,fulfilled,ready_for_pickup',
            'shipping_carrier' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
            'items' => 'nullable|array',
            'items.*.id' => 'required_with:items|integer|exists:order_items,id',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'other_items' => 'nullable|array',
            'other_items.*.id' => 'required_with:other_items|integer|exists:order_items,id',
            'other_items.*.product_id' => 'nullable|integer|exists:products,id',
        ]);

        $itemUpdates = $validated['items'] ?? [];
        $otherItemUpdates = $validated['other_items'] ?? [];
        unset($validated['items'], $validated['other_items']);

        try {
            // Track status changes
            $statusChanged = false;
            if (isset($validated['order_status']) && $order->order_status !== $validated['order_status']) {
                $statusChanged = true;
            }

            // Update shipped_at if status changes to shipped
            if (isset($validated['order_status']) && $validated['order_status'] === 'shipped' && !$order->shipped_at) {
                $validated['shipped_at'] = now();
            }

            $order->update($validated);

            $recordedCount = 0;
            foreach ($itemUpdates as $itemUpdate) {
                /** @var OrderItem|null $item */
                $item = OrderItem::where('id', $itemUpdate['id'])->where('order_id', $order->id)->first();
                if (!$item) {
                    continue;
                }

                $newProductId = $itemUpdate['product_id'] ?? null;
                if ($newProductId && (int) $item->product_id !== (int) $newProductId) {
                    $product = Product::find($newProductId);
                    $item->product_id = $newProductId;
                    if ($product && $product->sku) {
                        $item->sku = $product->sku;
                    }
                    $item->save();
                }

                // Record sale/revenue for this item now that it's matched to a product,
                // but only if it hasn't already been recorded (inventory_updated guards this).
                if ($item->product_id && !$item->inventory_updated) {
                    if ($item->updateInventory()) {
                        $recordedCount++;
                    }
                }
            }

            // Same-SKU unmatched items from OTHER orders (only still-unmatched ones may be changed here).
            foreach ($otherItemUpdates as $itemUpdate) {
                $newProductId = $itemUpdate['product_id'] ?? null;
                if (!$newProductId) {
                    continue;
                }

                /** @var OrderItem|null $item */
                $item = OrderItem::where('id', $itemUpdate['id'])->whereNull('product_id')->first();
                if (!$item) {
                    continue;
                }

                $product = Product::find($newProductId);
                $item->product_id = $newProductId;
                if ($product && $product->sku) {
                    $item->sku = $product->sku;
                }
                $item->save();

                if (!$item->inventory_updated && $item->updateInventory()) {
                    $recordedCount++;
                }
            }

            $message = 'Order updated successfully' . ($recordedCount > 0 ? " ({$recordedCount} item(s) matched and sale recorded)" : '');
            session()->flash('success', $message);

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $order->fresh(['items.product']),
            ]);

        } catch (Exception $e) {
            Log::error('Failed to update order', ['order_id' => $id, 'error' => $e->getMessage()]);

            $message = 'Failed to update order: ' . $e->getMessage();
            session()->flash('error', $message);

            return response()->json([
                'success' => false,
                'message' => $message,
            ], 500);
        }
    }

    /**
     * Remove the specified order
     */
    public function destroy(string $id): JsonResponse
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        try {
            // Restore inventory if items were deducted
            foreach ($order->items as $item) {
                if ($item->inventory_updated) {
                    $item->restoreInventory();
                }
            }

            $order->delete();

            return response()->json([
                'success' => true,
                'message' => 'Order deleted successfully',
            ]);

        } catch (Exception $e) {
            Log::error('Failed to delete order', ['order_id' => $id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete order: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get order by eBay order ID
     */
    public function getByEbayOrderId(string $ebayOrderId): JsonResponse
    {
        $order = Order::with(['items', 'metas'])
            ->where('channel_order_id', $ebayOrderId)
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    /**
     * Return order items with product dimensions for the rate-quote modal.
     * Used by the orders/index ship modal to populate the items table via AJAX.
     */
    public function rateInfo(string $id): JsonResponse
    {
        $order = Order::with(['items.product.product_meta'])->findOrFail($id);

        // Filter to only include main items (bundles + regular products), exclude bundle components
        $mainItems = $order->items->filter(function ($item) {
            // Include if: not a bundle component OR is the bundle summary itself
            return !$item->bundle_product_id || $item->is_bundle_summary;
        });

        $items = $mainItems->map(function ($item) {
            $meta = $item->product?->product_meta ?? [];
            return [
                'order_item_id' => $item->id,
                'title'         => $item->title,
                'sku'           => $item->sku ?? 'N/A',
                'price'         => (float) ($item->unit_price ?? 0), 
                'quantity'      => (int) $item->quantity,
                'weight'        => (float) ($meta['weight'] ?? 0),
                'length'        => (float) ($meta['length'] ?? 0),
                'width'         => (float) ($meta['width']  ?? 0),
                'height'        => (float) ($meta['height'] ?? 0),
            ];
        })->values();

        return response()->json(['success' => true, 'items' => $items]);
    }

    /**
     * Get estimated shipping rates for an order from a specific carrier.
     * Accepts package-level dimensions for accurate multi-package rate quotes.
     * Does NOT create a shipment — read-only cost estimate only.
     */
    public function getShippingRates(Request $request): JsonResponse
    {
        $request->validate([
            'order_id'                  => 'required|integer|exists:orders,id',
            'carrier_id'                => 'required|integer|exists:shippings,id',
            'packages'                  => 'nullable|array',
            'packages.*.weight'         => 'nullable|numeric|min:0',
            'packages.*.length'         => 'nullable|numeric|min:0',
            'packages.*.width'          => 'nullable|numeric|min:0',
            'packages.*.height'         => 'nullable|numeric|min:0',
            'packages.*.declared_value' => 'nullable',
            'weight_unit'               => 'nullable|string|in:lbs,kg,oz',
            'dimension_unit'            => 'nullable|string|in:in,cm',
        ]);

        // dd($request->all());

        $order    = Order::with(['items.product.product_meta'])->findOrFail($request->order_id);
        $carrier  = Shipping::findOrFail($request->carrier_id);
        $packages = $request->input('packages', []);

        // Get unit overrides (defaults to carrier settings if not provided)
        $unitOverrides = [
            'weight_unit'    => $request->input('weight_unit'),
            'dimension_unit' => $request->input('dimension_unit'),
        ];

        try {
            $rates = $this->shippingService->getRatesForOrder($order, $carrier, $packages, $unitOverrides);

            $shipperAddress = implode(', ', array_filter([
                $carrier->shipper_name,
                $carrier->shipper_address,
                $carrier->shipper_city,
                $carrier->shipper_state,
                $carrier->shipper_postal_code,
                $carrier->shipper_country,
            ]));

            return response()->json([
                'success'         => true,
                'rates'           => $rates,
                'shipper'         => $shipperAddress ?: null,
                'carrier_name'    => $carrier->name,
                'default_service' => $carrier->default_service,
                'package_count'   => count($packages) ?: 1,
            ]);
        } catch (\Throwable $e) {
            Log::error('getShippingRates failed', ['order_id' => $request->order_id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Update order fulfillment (mark as shipped)
     */
    public function markAsShipped(Request $request, string $id): JsonResponse
    {
        $order = Order::with('salesChannel')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        $validated = $request->validate([
            'shipping_carrier' => 'required|string|max:255',
            'tracking_number' => 'required|string|max:255',
        ]);

        try {
            DB::beginTransaction();

            app(\App\Services\AuditLogger::class)->withEvent('marked_as_shipped', $order, fn () => $order->update([
                'shipping_carrier' => $validated['shipping_carrier'],
                'tracking_number' => $validated['tracking_number'],
                'fulfillment_status' => 'fulfilled',
                'order_status' => 'shipped',
                'shipped_at' => now(),
            ]), [
                'carrier' => $validated['shipping_carrier'],
                'tracking_number' => $validated['tracking_number'],
            ]);

            // Deduct inventory for all items
            foreach ($order->items as $item) {
                if (!$item->inventory_updated) {
                    $item->updateInventory();
                }
            }

            DB::commit();

            // Sync shipment to eBay if this is an eBay order
            $ebayResult = null;
            if ($order->isEbayOrder() && !empty($order->channel_order_id)) {
                $ebayResult = $this->syncShipmentToEbay($order, $validated['shipping_carrier'], $validated['tracking_number']);
            }

            $message = 'Order marked as shipped';
            if ($ebayResult) {
                if ($ebayResult['success']) {
                    $message .= ' and synced to eBay';
                } else {
                    $message .= '. eBay sync failed: ' . ($ebayResult['message'] ?? 'Unknown error');
                }
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $order->fresh(['items']),
                'ebay_sync' => $ebayResult,
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Failed to mark order as shipped', ['order_id' => $id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark order as shipped: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sync shipment tracking to eBay.
     * Supports multiple tracking numbers for multi-package shipments.
     *
     * @param Order $order The order to sync
     * @param string|array $shippingCarrier Single carrier or array of carriers
     * @param string|array $trackingNumber Single tracking number or array of tracking numbers
     */
    protected function syncShipmentToEbay(Order $order, string|array $shippingCarrier, string|array $trackingNumber): array
    {
        try {
            $salesChannel = $order->salesChannel;
            if (!$salesChannel || !$salesChannel->isEbay()) {
                return [
                    'success' => false,
                    'message' => 'Not an eBay sales channel',
                ];
            }

            $ebayController = app(EbayController::class);

            // Get item ID and transaction ID from order items for fallback
            $firstItem = $order->items->first();
            $itemId = $firstItem?->channel_item_id;
            $transactionId = $firstItem?->channel_transaction_id;

            $result = $ebayController->markOrderAsShipped(
                $salesChannel,
                $order->channel_order_id,
                $shippingCarrier,
                $trackingNumber,
                $itemId,
                $transactionId
            );

            // Log the sync attempt
            $order->setMeta('ebay_shipment_sync_' . time(), [
                'shipping_carrier' => $shippingCarrier,
                'tracking_number' => $trackingNumber,
                'is_multi_package' => is_array($trackingNumber),
                'package_count' => is_array($trackingNumber) ? count($trackingNumber) : 1,
                'result' => $result,
                'synced_at' => now()->toIso8601String(),
            ]);
                
            if (!$result['success']) {
                Log::warning('Failed to sync shipment to eBay', [
                    'order_id' => $order->id,
                    'channel_order_id' => $order->channel_order_id,
                    'result' => $result,
                ]);
            }

            return $result;

        } catch (Exception $e) {
            Log::error('Exception syncing shipment to eBay', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Cancel an order
     */
    public function cancel(Request $request, string $id): JsonResponse
    {

        $order = Order::with('salesChannel')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        if ($order->order_status === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'Order is already cancelled',
            ], 400);
        }

        try {
            DB::beginTransaction();

            // Restore inventory
            foreach ($order->items as $item) {
                if ($item->inventory_updated) {
                    $item->restoreInventory();
                }
            }

            app(\App\Services\AuditLogger::class)->withEvent('order_cancelled', $order, fn () => $order->update([
                'order_status' => 'cancelled',
                'cancel_status' => $request->input('reason', 'Cancelled by user'),
            ]), [
                'reason' => $request->input('reason', 'Cancelled by user'),
            ]);

            DB::commit();

            // Sync cancellation to eBay if this is an eBay order
            $ebayResult = null;
            if ($order->isEbayOrder() && !empty($order->channel_order_id)) {
                $ebayResult = $this->syncCancellationToEbay($order, $request->input('reason'));
            }

            $message = 'Order cancelled successfully';
            if ($ebayResult) {
                if ($ebayResult['success']) {
                    $message .= ' and synced to eBay';
                } else {
                    $message .= '. eBay sync failed: ' . ($ebayResult['message'] ?? 'Unknown error');
                }
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $order->fresh(['items']),
                'ebay_sync' => $ebayResult,
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Failed to cancel order', ['order_id' => $id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel order: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sync order cancellation to eBay
     */
    protected function syncCancellationToEbay(Order $order, ?string $reason = null): array
    {

        try {
            $salesChannel = $order->salesChannel;
            if (!$salesChannel || !$salesChannel->isEbay()) {
                Log::warning('Order is not an eBay order', [
                    'order_id' => $order->id,
                    'sales_channel_id' => $salesChannel?->id,
                ]);
                return [
                    'success' => false,
                    'message' => 'Not an eBay sales channel',
                ];
            }

            $ebayController = app(EbayController::class);

            // Map cancellation reason to eBay reason codes
            $ebayReason = $this->mapCancellationReasonToEbay($reason);
            $buyerNote = $reason ? "Order cancelled: " . $reason : "Order has been cancelled";

            $response = $ebayController->createCancellation(
                new \Illuminate\Http\Request([
                    'reason' => $ebayReason,
                    'buyer_note' => $buyerNote,
                ]),
                $salesChannel->id,
                $order->channel_order_id
            );

            // Extract result from JsonResponse
            $result = json_decode($response->getContent(), true);

            // Log the sync attempt
            $order->setMeta('ebay_cancellation_sync_' . time(), [
                'reason' => $ebayReason,
                'buyer_note' => $buyerNote,
                'result' => $result,
                'synced_at' => now()->toIso8601String(),
            ]);

            if (!$result['success'] ?? false) {
                Log::warning('Failed to sync cancellation to eBay', [
                    'order_id' => $order->id,
                    'channel_order_id' => $order->channel_order_id,
                    'result' => $result,
                ]);
            }

            return $result;

        } catch (Exception $e) {
            Log::error('Exception syncing cancellation to eBay', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Map local cancellation reason to eBay reason code
     */
    protected function mapCancellationReasonToEbay(?string $reason): string
    {
        if (!$reason) {
            return 'OUT_OF_STOCK';
        }

        $reason = strtolower($reason);

        // Map common reasons to eBay codes
        if (str_contains($reason, 'out of stock') || str_contains($reason, 'no stock')) {
            return 'OUT_OF_STOCK';
        }
        if (str_contains($reason, 'buyer')) {
            return 'BUYER_ASKED_CANCEL';
        }
        if (str_contains($reason, 'address') || str_contains($reason, 'shipping')) {
            return 'BUYER_ASKED_CANCEL';
        }

        // Default to OUT_OF_STOCK
        return 'OUT_OF_STOCK';
    }

    /**
     * Build the filtered/sorted query shared by the Returns & Refunds page and its export.
     */
    protected function buildReturnsRefundsQuery(Request $request)
    {
        $query = Order::with(['items', 'salesChannel', 'returns.items.orderItem'])
            ->where(function ($q) {
                // Orders with return status
                $q->whereNotNull('return_status')
                    // Or orders with cancellation
                    ->orWhere('order_status', 'cancelled')
                    ->orWhereNotNull('cancel_status')
                    // Or orders that have been refunded (full or partial)
                    ->orWhereNotNull('refund_status')
                    ->orWhere('payment_status', 'refunded')
                    ->orWhere('total_refunded', '>', 0);
            });

        // Filter by sales channel
        if ($request->filled('sales_channel_id')) {
            $query->where('sales_channel_id', $request->sales_channel_id);
        }

        // Filter by type
        if ($request->filled('type')) {
            switch ($request->type) {
                case 'return':
                    $query->whereNotNull('return_status');
                    break;
                case 'cancellation':
                    $query->where(function ($q) {
                        $q->where('order_status', 'cancelled')
                            ->orWhereNotNull('cancel_status');
                    });
                    break;
                case 'refund':
                    $query->where(function ($q) {
                        $q->where('refund_status', 'completed')
                            ->orWhere('payment_status', 'refunded');
                    })->where(function ($q) {
                        $q->whereRaw('total_refunded >= total')
                            ->orWhere('total_refunded', 0)
                            ->orWhereNull('total_refunded');
                    });
                    break;
                case 'partial_refund':
                    $query->where('refund_status', 'partial')
                        ->orWhere(function ($q) {
                            $q->where('total_refunded', '>', 0)
                                ->whereRaw('total_refunded < total');
                        });
                    break;
            }
        }

        // Filter by status
        if ($request->filled('status')) {
            switch ($request->status) {
                case 'pending':
                    $query->where(function ($q) {
                        $q->whereIn('return_status', ['open', 'pending', 'awaiting', 'requested'])
                            ->orWhereIn('cancel_status', ['CancelRequested', 'CancelPending', 'cancellation_requested'])
                            ->orWhere('refund_status', 'pending');
                    });
                    break;
                case 'processing':
                    $query->where(function ($q) {
                        $q->whereIn('return_status', ['processing', 'in_progress', 'shipped'])
                            ->orWhere('refund_status', 'processing');
                    });
                    break;
                case 'completed':
                    $query->where(function ($q) {
                        $q->whereIn('return_status', ['closed', 'completed'])
                            ->orWhere('order_status', 'cancelled')
                            ->orWhere('refund_status', 'completed')
                            ->orWhere('payment_status', 'refunded');
                    });
                    break;
                case 'cancelled':
                    $query->where(function ($q) {
                        $q->whereIn('return_status', ['cancelled', 'declined'])
                            ->orWhereIn('cancel_status', ['CancelRejected', 'CancelDeclined']);
                    });
                    break;
            }
        }

        // Filter by date range
        if ($request->filled('date_from')) {
            $query->where(function ($q) use ($request) {
                $q->whereDate('return_requested_at', '>=', $request->date_from)
                    ->orWhereDate('cancellation_requested_at', '>=', $request->date_from)
                    ->orWhereDate('refund_initiated_at', '>=', $request->date_from)
                    ->orWhereDate('updated_at', '>=', $request->date_from);
            });
        }
        if ($request->filled('date_to')) {
            $query->where(function ($q) use ($request) {
                $q->whereDate('return_requested_at', '<=', $request->date_to)
                    ->orWhereDate('cancellation_requested_at', '<=', $request->date_to)
                    ->orWhereDate('refund_initiated_at', '<=', $request->date_to)
                    ->orWhereDate('updated_at', '<=', $request->date_to);
            });
        }

        // Search
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('channel_order_id', 'like', "%{$search}%")
                    ->orWhere('buyer_email', 'like', "%{$search}%")
                    ->orWhere('buyer_name', 'like', "%{$search}%");
            });
        }

        // Sort — default to most recent activity, or a whitelisted column if requested
        $sortableColumns = [
            'order_number' => 'order_number',
            'channel' => 'sales_channel_id',
            'customer' => 'buyer_name',
            'status' => 'return_status',
            'refund' => 'total_refunded',
        ];

        if ($request->filled('sort_by') && isset($sortableColumns[$request->sort_by])) {
            $sortOrder = $request->input('sort_order', 'asc') === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sortableColumns[$request->sort_by], $sortOrder);
        } else {
            $query->orderByRaw('COALESCE(return_requested_at, cancellation_requested_at, refund_initiated_at, updated_at) DESC');
        }

        return $query;
    }

    /**
     * Export the Returns & Refunds list (same filters as the page) to Excel.
     */
    public function exportReturnsRefunds(Request $request)
    {
        $orders = $this->buildReturnsRefundsQuery($request)->get();

        return Excel::download(
            new \App\Exports\ReturnsRefundsExport($orders),
            'returns-refunds-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    /**
     * Display returns, cancellations, and refunds management page
     */
    public function returnsRefunds(Request $request)
    {
        $query = $this->buildReturnsRefundsQuery($request);

        $perPage = $request->input('per_page', 20);
        $orders = $query->paginate($perPage);

        // Get sales channels for filter dropdown
        $salesChannels = SalesChannel::all();

        // Calculate statistics
        $stats = [
            'active_returns' => Order::whereNotNull('return_status')
                ->whereNotIn('return_status', ['closed', 'cancelled', 'completed'])
                ->count(),
            'pending_cancellations' => Order::whereNotNull('cancel_status')
                ->whereIn('cancel_status', ['CancelRequested', 'CancelPending', 'cancellation_requested'])
                ->where('order_status', '!=', 'cancelled')
                ->count(),
            'total_refunded' => Order::where('total_refunded', '>', 0)->sum('total_refunded')
                + Order::whereNull('total_refunded')->where('refund_amount', '>', 0)->sum('refund_amount'),
            'refunded_orders' => Order::where(function ($q) {
                    $q->where('payment_status', 'refunded')
                        ->orWhere('refund_status', 'completed');
                })->count(),
            'currency' => 'USD', // Default currency for display
        ];

        return view('orders.returns-refunds', compact('orders', 'salesChannels', 'stats'));
    }

    /**
     * Build the base query for unmatched-SKU order items, shared by the page and export.
     */
    protected function buildUnmatchedSkusQuery(Request $request)
    {
        $query = OrderItem::query()
            ->select('order_items.*')
            ->leftJoin('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('sales_channels', 'sales_channels.id', '=', 'orders.sales_channel_id')
            ->with(['order.salesChannel'])
            ->whereNull('order_items.product_id')
            ->whereNotNull('order_items.sku')
            ->where('order_items.sku', '!=', '')
            ->whereIn('order_items.id', function ($sub) {
                $sub->selectRaw('MAX(id)')
                    ->from('order_items')
                    ->whereNull('product_id')
                    ->whereNotNull('sku')
                    ->where('sku', '!=', '')
                    ->groupBy('sku');
            });

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('sku', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhereHas('order', function ($oq) use ($search) {
                        $oq->where('order_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('sales_channel_id')) {
            $query->whereHas('order', function ($oq) use ($request) {
                $oq->where('sales_channel_id', $request->sales_channel_id);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereHas('order', function ($oq) use ($request) {
                $oq->whereDate('order_date', '>=', $request->date_from);
            });
        }

        if ($request->filled('date_to')) {
            $query->whereHas('order', function ($oq) use ($request) {
                $oq->whereDate('order_date', '<=', $request->date_to);
            });
        }

        $sortableColumns = [
            'sku' => 'order_items.sku',
            'title' => 'order_items.title',
            'order_number' => 'orders.order_number',
            'channel' => 'sales_channels.name',
            'order_date' => 'orders.order_date',
            'quantity' => 'order_items.quantity',
            'unit_price' => 'order_items.unit_price',
            'total_price' => 'order_items.total_price',
        ];

        if ($request->filled('sort_by') && isset($sortableColumns[$request->sort_by])) {
            $sortOrder = $request->input('sort_order', 'asc') === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sortableColumns[$request->sort_by], $sortOrder);
        } else {
            $query->orderBy('order_items.created_at', 'desc');
        }

        return $query;
    }

    /**
     * List order items whose SKU didn't match any product SKU in the system.
     */
    public function unmatchedSkus(Request $request)
    {
        $perPage = $request->input('per_page', 20);
        $items = $this->buildUnmatchedSkusQuery($request)->paginate($perPage)->withQueryString();

        $salesChannels = SalesChannel::all();

        $stats = [
            'total_unmatched' => OrderItem::whereNull('product_id')->whereNotNull('sku')->where('sku', '!=', '')->count(),
            'distinct_skus' => OrderItem::whereNull('product_id')->whereNotNull('sku')->where('sku', '!=', '')->distinct('sku')->count('sku'),
        ];

        return view('orders.unmatched-skus', compact('items', 'salesChannels', 'stats'));
    }

    /**
     * List order items that were out of stock when their order arrived.
     */
    public function outOfStockOrders(Request $request)
    {
        $items = $this->buildOutOfStockItemsQuery($request)
            ->paginate($request->input('per_page', 20))
            ->withQueryString();

        $this->attachLastPurchases($items->getCollection());

        $salesChannels = SalesChannel::all();

        $shipments = DB::table('purchases')
            ->where('delete_status', '0')
            ->orderByDesc('id')
            ->get(['id', 'purchase_number']);

        $from = $request->filled('date_from') ? $request->date_from : now()->startOfMonth()->toDateString();
        $to = $request->filled('date_to') ? $request->date_to : now()->endOfMonth()->toDateString();

        $stats = [
            'total_orders' => Order::whereDate('order_date', '>=', $from)
                ->whereDate('order_date', '<=', $to)
                ->whereHas('items', fn ($q) => $q->where('was_out_of_stock', true))
                ->count(),
            'total_items' => OrderItem::where('was_out_of_stock', true)
                ->whereHas('order', fn ($oq) => $oq->whereDate('order_date', '>=', $from)->whereDate('order_date', '<=', $to))
                ->count(),
        ];

        return view('orders.out-of-stock', compact('items', 'salesChannels', 'shipments', 'stats'));
    }

    /**
     * Export the Out of Stock Orders list (same filters as the page) to Excel.
     */
    public function exportOutOfStockOrders(Request $request)
    {
        $items = $this->buildOutOfStockItemsQuery($request)->get();

        $this->attachLastPurchases($items);

        return Excel::download(
            new \App\Exports\OutOfStockItemsExport($items),
            'out-of-stock-orders-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    protected function buildOutOfStockItemsQuery(Request $request)
    {
        $query = OrderItem::query()
            ->with(['order.salesChannel'])
            ->where('was_out_of_stock', true);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('sku', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('sales_channel_id')) {
            $query->whereHas('order', fn ($oq) => $oq->where('sales_channel_id', $request->sales_channel_id));
        }

        if ($request->filled('date_from')) {
            $query->whereHas('order', fn ($oq) => $oq->whereDate('order_date', '>=', $request->date_from));
        } else {
            $query->whereHas('order', fn ($oq) => $oq->whereDate('order_date', '>=', now()->startOfMonth()));
        }

        if ($request->filled('date_to')) {
            $query->whereHas('order', fn ($oq) => $oq->whereDate('order_date', '<=', $request->date_to));
        } else {
            $query->whereHas('order', fn ($oq) => $oq->whereDate('order_date', '<=', now()->endOfMonth()));
        }

        // Only products that appear in the given shipment (purchase)
        if ($request->filled('shipment_id')) {
            $shipmentId = $request->shipment_id;
            $query->whereIn('product_id', function ($sub) use ($shipmentId) {
                $sub->select('product_id')
                    ->from('purchase_items')
                    ->where('purchase_id', $shipmentId);
            });
        }

        return $query->orderByDesc(
            Order::select('order_date')->whereColumn('orders.id', 'order_items.order_id')->limit(1)
        );
    }

    /**
     * Set last_purchase_id / last_purchase_number on each item: the most recent
     * shipment (purchase) that contained the item's product.
     */
    protected function attachLastPurchases($items): void
    {
        $productIds = $items->pluck('product_id')->filter()->unique()->values();

        if ($productIds->isEmpty()) {
            return;
        }

        $latestIds = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIn('purchase_items.product_id', $productIds)
            ->where('purchases.delete_status', '0')
            ->groupBy('purchase_items.product_id')
            ->selectRaw('purchase_items.product_id, MAX(purchases.id) as purchase_id')
            ->pluck('purchase_id', 'product_id');

        $numbers = DB::table('purchases')
            ->whereIn('id', $latestIds->values())
            ->pluck('purchase_number', 'id');

        foreach ($items as $item) {
            $purchaseId = $latestIds[$item->product_id] ?? null;
            $item->last_purchase_id = $purchaseId;
            $item->last_purchase_number = $purchaseId ? ($numbers[$purchaseId] ?? null) : null;
        }
    }

    /**
     * Same filters as the All Orders page, limited to orders whose shipping cost is zero (or not set).
     */
    protected function buildZeroShippingOrdersQuery(Request $request)
    {
        return $this->buildOrdersQuery($request)
            ->where(function ($q) {
                $q->whereNull('shipping_cost')->orWhere('shipping_cost', '<=', 0);
            });
    }

    /**
     * List orders whose shipping cost is zero, with the All Orders filters.
     */
    public function zeroShippingOrders(Request $request)
    {
        $sortable = ['order_date', 'order_number', 'total', 'subtotal', 'created_at'];
        $sortBy = in_array($request->input('sort_by'), $sortable, true) ? $request->sort_by : 'order_date';
        $sortOrder = $request->input('sort_order', 'desc') === 'asc' ? 'asc' : 'desc';

        $perPage = $request->input('per_page', 25);
        $orders = $this->buildZeroShippingOrdersQuery($request)
            ->orderBy($sortBy, $sortOrder)
            ->paginate($perPage)
            ->withQueryString();

        $salesChannels = SalesChannel::all();
        $categories = Category::orderBy('name')->get();
        $brands = Brand::orderBy('name')->get();
        $categoryIds = $this->catalogIds($request, 'category_id');
        $brandIds = $this->catalogIds($request, 'brand_id');

        $stats = [
            'total_orders' => Order::where(function ($q) {
                $q->whereNull('shipping_cost')->orWhere('shipping_cost', '<=', 0);
            })->count(),
            'filtered_orders' => $orders->total(),
        ];

        return view('orders.zero-shipping', compact('orders', 'salesChannels', 'categories', 'brands', 'categoryIds', 'brandIds', 'stats'));
    }

    /**
     * Form to add a shipping cost + carrier to an order (used from the Zero Shipping Orders page).
     */
    public function addShippingCost(Request $request, $id)
    {
        $order = Order::with('salesChannel')->findOrFail($id);
        $carriers = Shipping::where('active_status', '1')->where('delete_status', '0')->orderBy('name')->pluck('name');
        $returnUrl = $this->zeroShippingReturnUrl($request->input('return_url'));

        return view('orders.add-shipping-cost', compact('order', 'carriers', 'returnUrl'));
    }

    /**
     * Save the shipping cost + carrier on the order.
     */
    public function storeShippingCost(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        $validated = $request->validate([
            'shipping_cost' => 'required|numeric|gt:0|max:999999.99',
            'shipping_carrier' => 'required|string|max:255',
        ]);

        $order->update([
            'shipping_cost' => $validated['shipping_cost'],
            'shipping_carrier' => $validated['shipping_carrier'],
        ]);

        return redirect($this->zeroShippingReturnUrl($request->input('return_url')))
            ->with('success', 'Shipping cost added to order ' . $order->order_number . '.');
    }

    /**
     * Only allow returning to the Zero Shipping Orders page (keeps its filters), never an arbitrary URL.
     */
    protected function zeroShippingReturnUrl(?string $url): string
    {
        $base = route('orders.zero-shipping');

        return ($url && str_starts_with($url, $base)) ? $url : $base;
    }

    /**
     * Export the zero-shipping orders list (same filters as the page) to Excel.
     */
    public function exportZeroShippingOrders(Request $request)
    {
        $orders = $this->buildZeroShippingOrdersQuery($request)->orderBy('order_date', 'desc')->get();

        return Excel::download(
            new \App\Exports\OrdersExport($orders),
            'zero-shipping-orders-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    /**
     * Export the Unmatched SKUs list (same filters as the page) to Excel.
     */
    public function exportUnmatchedSkus(Request $request)
    {
        $items = $this->buildUnmatchedSkusQuery($request)->get();

        return Excel::download(
            new \App\Exports\UnmatchedSkusExport($items),
            'unmatched-skus-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    /**
     * Get order statistics
     */
    public function statistics(Request $request): JsonResponse
    {
        $salesChannelId = $request->input('sales_channel_id');
        $dateFrom = $request->input('date_from', now()->subDays(30)->toDateString());
        $dateTo = $request->input('date_to', now()->toDateString());

        $query = Order::query();

        if ($salesChannelId) {
            $query->where('sales_channel_id', $salesChannelId);
        }

        $query->whereDate('order_date', '>=', $dateFrom)
            ->whereDate('order_date', '<=', $dateTo);

        $stats = [
            'total_orders' => (clone $query)->count(),
            'total_revenue' => (clone $query)->where('payment_status', 'paid')->sum('total'),
            'pending_orders' => (clone $query)->where('order_status', 'pending')->count(),
            'processing_orders' => (clone $query)->where('order_status', 'processing')->count(),
            'shipped_orders' => (clone $query)->where('order_status', 'shipped')->count(),
            'delivered_orders' => (clone $query)->where('order_status', 'delivered')->count(),
            'cancelled_orders' => (clone $query)->where('order_status', 'cancelled')->count(),
            'unfulfilled_orders' => (clone $query)->where('fulfillment_status', 'unfulfilled')->count(),
            'average_order_value' => (clone $query)->where('payment_status', 'paid')->avg('total') ?? 0,
        ];

        return response()->json([
            'success' => true,
            'data' => $stats,
            'date_range' => [
                'from' => $dateFrom,
                'to' => $dateTo,
            ],
        ]);
    }

    /**
     * Generate a shipping label for an order.
     * Creates a shipment with the carrier, stores the label, and marks the order as shipped.
     */
    public function generateShippingLabel(Request $request, string $id): JsonResponse
    {
        $order = Order::with(['items.product.product_meta', 'salesChannel'])->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        $validated = $request->validate([
            'carrier_id'                => 'required|integer|exists:shippings,id',
            'service_code'              => 'required|string',
            'items'                     => 'nullable|array',
            'items.*.order_item_id'     => 'nullable|integer',
            'items.*.weight'            => 'nullable|numeric|min:0',
            'items.*.length'            => 'nullable|numeric|min:0',
            'items.*.width'             => 'nullable|numeric|min:0',
            'items.*.height'            => 'nullable|numeric|min:0',
            'weight_unit'               => 'nullable|string|in:lbs,kg,oz',
            'dimension_unit'            => 'nullable|string|in:in,cm',
            'customer_reference'        => 'nullable|string|max:30',
        ]);

        $carrier      = Shipping::findOrFail($validated['carrier_id']);
        $serviceCode  = $validated['service_code'];
        $itemOverrides = $validated['items'] ?? [];

        // Get unit overrides and customer reference (defaults to carrier settings if not provided)
        $unitOverrides = [
            'weight_unit'        => $request->input('weight_unit'),
            'dimension_unit'     => $request->input('dimension_unit'),
            'customer_reference' => $request->input('customer_reference'),
        ];

        $auditContext = app(\App\Support\AuditContext::class);

        try {
            DB::beginTransaction();
            $auditContext->beginAutoSummary();

            // Generate label via ShippingService
            $labelResult = $this->shippingService->generateLabelForOrder(
                $order,
                $carrier,
                $serviceCode,
                $itemOverrides,
                $unitOverrides
            );

            $trackingNumber = $labelResult['tracking_number'];
            $labelPath      = $labelResult['label_path'];
            $carrierName    = $labelResult['carrier_name'];
            $shippingCost   = $labelResult['shipping_cost'] ?? null;

            // Build tracking URL from carrier's tracking_url base + tracking number
            $trackingUrl = null;
            if ($carrier->tracking_url) {
                $trackingUrl = $carrier->tracking_url . $trackingNumber;
            }

            // Persist the inputs used to generate this label (weight/dims/units/reference)
            $order->clearAllTrackingNumbers();
            $order->addTrackingNumber($trackingNumber, $carrierName, $labelPath, [
                'weight'             => $labelResult['weight'] ?? null,
                'length'             => $labelResult['length'] ?? null,
                'width'              => $labelResult['width'] ?? null,
                'height'             => $labelResult['height'] ?? null,
                'weight_unit'        => $labelResult['weight_unit'] ?? null,
                'dimension_unit'     => $labelResult['dimension_unit'] ?? null,
                'customer_reference' => $labelResult['customer_reference'] ?? null,
            ]);

            // Update order with shipping info and mark as shipped
            $order->update([
                'shipping_carrier'     => $carrierName,
                'shipping_id'          => $carrier->id,
                'tracking_number'      => $trackingNumber,
                'tracking_url'         => $trackingUrl,
                'shipping_label_path'  => $labelPath,
                'label_generated_at'   => now(),
                'label_generated_by'   => auth()->id(),
                'fulfillment_status'   => 'fulfilled',
                'order_status'         => 'shipped',
                'shipped_at'           => now(),
                ...($shippingCost !== null ? ['shipping_cost' => $shippingCost] : []),
            ]);

            Log::channel('shipping-cost')->info('Single-package label: shipping_cost save result', [
                'order_id'                => $order->id,
                'order_number'            => $order->order_number,
                'carrier_id'              => $carrier->id,
                'tracking_number'         => $trackingNumber,
                'amount_from_fedex'       => $shippingCost,
                'currency_from_fedex'     => $labelResult['shipping_currency'] ?? null,
                'attempted_save'          => $shippingCost !== null,
                'saved_shipping_cost'     => $order->fresh()->shipping_cost,
            ]);

            // Deduct inventory for all items (also records COGS/revenue journal
            // entries and syncs stock to sales channels — all captured below
            // as one audit row instead of one per model touched)
            foreach ($order->items as $item) {
                if (!$item->inventory_updated) {
                    $item->updateInventory();
                }
            }

            // One audit row for the whole action: order + line items + stock +
            // journal entries + channel sync, however many models it touched.
            app(\App\Services\AuditLogger::class)->flushAutoSummary('label_generated', [
                'carrier' => $carrierName,
                'tracking_number' => $trackingNumber,
                'service_code' => $serviceCode,
            ], $order);

            DB::commit();

            // Sync shipment to eBay if this is an eBay order
            $ebayResult = null;
            // if ($order->isEbayOrder() && !empty($order->channel_order_id)) {
            //     $ebayResult = $this->syncShipmentToEbay($order, $carrierName, $trackingNumber);
            // }

            $message = 'Shipping label generated and order marked as shipped';
            if ($ebayResult) {
                if ($ebayResult['success']) {
                    $message .= ' and synced to eBay';
                } else {
                    $message .= '. eBay sync failed: ' . ($ebayResult['message'] ?? 'Unknown error');
                }
            }

            return response()->json([
                'success'         => true,
                'message'         => $message,
                'tracking_number' => $trackingNumber,
                'label_url'       => route('orders.label', $order->id),
                'data'            => $order->fresh(['items']),
                'ebay_sync'       => $ebayResult,
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            $auditContext->endAutoSummary();
            Log::error('Failed to generate shipping label', [
                'order_id' => $id,
                'error'    => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate shipping label: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate multiple shipping labels for an order (multi-package shipment).
     * Creates multiple shipments with the carrier and pushes all tracking numbers to eBay.
     */
    public function generateMultiPackageLabels(Request $request, string $id): JsonResponse
    {
        $order = Order::with(['items.product.product_meta', 'salesChannel'])->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        $validated = $request->validate([
            'carrier_id'                    => 'required|integer|exists:shippings,id',
            'service_code'                  => 'required|string',
            'package_count'                 => 'required|integer|min:1|max:10',
            'packages'                      => 'required|array|min:1',
            'packages.*.weight'             => 'required|numeric|min:0.1',
            'packages.*.length'             => 'nullable|numeric|min:0',
            'packages.*.width'              => 'nullable|numeric|min:0',
            'packages.*.height'             => 'nullable|numeric|min:0',
            'packages.*.customer_reference' => 'nullable|string|max:30',
            'packages.*.declared_value'     => 'nullable|numeric|min:0',
            'weight_unit'                   => 'nullable|string|in:lbs,kg,oz',
            'dimension_unit'                => 'nullable|string|in:in,cm',
        ]);

        $carrier       = Shipping::findOrFail($validated['carrier_id']);
        $serviceCode   = $validated['service_code'];
        $packageCount  = (int) $validated['package_count'];
        $packageOverrides = $validated['packages'] ?? [];

        // Get unit overrides (customer_reference will be handled per-package in ShippingService)
        $unitOverrides = [
            'weight_unit'    => $request->input('weight_unit'),
            'dimension_unit' => $request->input('dimension_unit'),
        ];

        // dd($request->all());

        $auditContext = app(\App\Support\AuditContext::class);

        try {
            DB::beginTransaction();
            $auditContext->beginAutoSummary();

            // Generate multiple labels via ShippingService
            $labelResult = $this->shippingService->generateMultipleLabelsForOrder(
                $order,
                $carrier,
                $serviceCode,
                $packageCount,
                $packageOverrides,
                $unitOverrides
            );

            $packages     = $labelResult['packages'];
            $carrierName  = $labelResult['carrier_name'];
            $shippingCost = $labelResult['shipping_cost'] ?? null;

            // Store all tracking numbers
            $trackingNumbers = [];
            $labelPaths = [];

            // Clear any previous multi-package data
            $order->clearAllTrackingNumbers();

            foreach ($packages as $package) {
                $trackingNumbers[] = $package['tracking_number'];
                $labelPaths[] = $package['label_path'];

                // Store in order meta for multi-package tracking
                $order->addTrackingNumber(
                    $package['tracking_number'],
                    $carrierName,
                    $package['label_path'],
                    [
                        'weight'             => $package['weight'] ?? null,
                        'length'             => $package['length'] ?? null,
                        'width'              => $package['width'] ?? null,
                        'height'             => $package['height'] ?? null,
                        'weight_unit'        => $package['weight_unit'] ?? null,
                        'dimension_unit'     => $package['dimension_unit'] ?? null,
                        'customer_reference' => $package['customer_reference'] ?? null,
                        'declared_value'     => $package['declared_value'] ?? null,
                    ]
                );
            }

            // Build tracking URL from carrier's tracking_url base + first tracking number
            $trackingUrl = null;
            if ($carrier->tracking_url && !empty($trackingNumbers[0])) {
                $trackingUrl = $carrier->tracking_url . $trackingNumbers[0];
            }

            // Update order with primary shipping info (first package) and mark as shipped
            $trackingNumbersString = implode(', ', $trackingNumbers);

            $order->update([
                'shipping_carrier'     => $carrierName,
                'shipping_id'          => $carrier->id,
                'tracking_number'      => $trackingNumbersString, // Store all tracking numbers comma-separated
                'tracking_url'         => $trackingUrl,
                'shipping_label_path'  => $labelPaths[0], // Store first label path
                'label_generated_at'   => now(),
                'label_generated_by'   => auth()->id(),
                'fulfillment_status'   => 'fulfilled',
                'order_status'         => 'shipped',
                'shipped_at'           => now(),
                ...($shippingCost !== null ? ['shipping_cost' => $shippingCost] : []),
            ]);

            // Refresh the order from database to verify the update
            $order->refresh();

            Log::channel('shipping-cost')->info('Multi-package label: shipping_cost save result', [
                'order_id'            => $order->id,
                'order_number'        => $order->order_number,
                'carrier_id'          => $carrier->id,
                'package_count'       => $packageCount,
                'per_package_costs'   => array_column($packages, 'shipping_cost', 'package_number'),
                'amount_from_fedex'   => $shippingCost,
                'currency_from_fedex' => $labelResult['shipping_currency'] ?? null,
                'attempted_save'      => $shippingCost !== null,
                'saved_shipping_cost' => $order->shipping_cost,
            ]);

            // Deduct inventory for all items
            foreach ($order->items as $item) {
                if (!$item->inventory_updated) {
                    $item->updateInventory();
                }
            }

            // One audit row for the whole action: order + line items + stock +
            // journal entries + channel sync, however many models it touched.
            app(\App\Services\AuditLogger::class)->flushAutoSummary('label_generated', [
                'carrier' => $carrierName,
                'tracking_numbers' => $trackingNumbers,
                'package_count' => $packageCount,
            ], $order);

            DB::commit();

            // Sync ALL tracking numbers to eBay if this is an eBay order
            $ebayResult = null;
            if ($order->isEbayOrder() && !empty($order->channel_order_id)) {
                $ebayResult = $this->syncShipmentToEbay($order, $carrierName, $trackingNumbers);
            }

            $message = $packageCount . ' shipping labels generated and order marked as shipped';
            if ($ebayResult) {
                if ($ebayResult['success']) {
                    $message .= ' and all ' . count($trackingNumbers) . ' tracking numbers synced to eBay';
                } else {
                    $message .= '. eBay sync failed: ' . ($ebayResult['message'] ?? 'Unknown error');
                }
            }

            return response()->json([
                'success'          => true,
                'message'          => $message,
                'tracking_numbers' => $trackingNumbers,
                'packages'         => $packages,
                'label_urls'       => array_map(function ($pkg) use ($order) {
                    return route('orders.label', $order->id) . '?package=' . $pkg['package_number'];
                }, $packages),
                'data'             => $order->fresh(['items']),
                'ebay_sync'        => $ebayResult,
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            $auditContext->endAutoSummary();
            Log::error('Failed to generate multi-package shipping labels', [
                'order_id'      => $id,
                'package_count' => $packageCount,
                'error'         => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate shipping labels: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download the shipping label for an order.
     * Supports multi-package orders via ?package=N query parameter.
     */
    public function downloadLabel(Request $request, string $id)
    {
        $order = Order::find($id);

        if (!$order) {
            abort(404, 'Order not found');
        }

        // Check if a specific package is requested
        $packageNumber = $request->query('package');

        if ($packageNumber) {
            // Multi-package: get label from order meta
            $packages = $order->getMetaArray('shipping_packages', []);
            $packageIndex = (int) $packageNumber - 1;

            if (!isset($packages[$packageIndex])) {
                abort(404, 'Package not found');
            }

            $labelPath = $packages[$packageIndex]['label_path'] ?? null;
            if (!$labelPath || !Storage::exists($labelPath)) {
                abort(404, 'Shipping label file not found for package ' . $packageNumber);
            }

            $filename = "label-{$order->order_number}-pkg{$packageNumber}.pdf";
            return Storage::download($labelPath, $filename);
        }

        // Single package or first label
        if (!$order->shipping_label_path) {
            abort(404, 'No shipping label found for this order');
        }

        if (!Storage::exists($order->shipping_label_path)) {
            abort(404, 'Shipping label file not found');
        }

        $filename = "label-{$order->order_number}.pdf";

        return Storage::download($order->shipping_label_path, $filename);
    }

    /**
     * Cancel/void a shipping label for an order.
     * Cancels the shipment with FedEx, clears tracking info, and removes tracking from eBay if applicable.
     */
    public function cancelLabel(Request $request, string $id): JsonResponse
    {
        $order = Order::with('salesChannel')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        if (!$order->tracking_number) {
            return response()->json([
                'success' => false,
                'message' => 'Order has no tracking number to cancel',
            ], 400);
        }

        $auditContext = app(\App\Support\AuditContext::class);

        try {
            DB::beginTransaction();
            $auditContext->beginAutoSummary();

            $trackingNumber = $order->tracking_number;
            $carrierName = $order->shipping_carrier;

            // Cancel the shipment with the carrier (FedEx)
            $cancelResult = $this->shippingService->cancelLabelForOrder($order);

            if (!$cancelResult['success']) {
                throw new Exception($cancelResult['message'] ?? 'Failed to cancel shipment with carrier');
            }

            // Clear shipping info from order and revert status
            $order->update([
                'tracking_number'      => null,
                'tracking_url'         => null,
                'shipping_label_path'  => null,
                'label_generated_at'   => null,
                'label_generated_by'   => null,
                'shipping_carrier'     => null,
                'shipping_id'          => null,
                'fulfillment_status'   => 'unfulfilled',
                'order_status'         => 'processing',
                'shipped_at'           => null,
            ]);

            // Restore inventory for all items (since we're un-shipping) —
            // reverses journal entries and re-syncs channel stock too, all
            // captured below as one audit row instead of one per model.
            foreach ($order->items as $item) {
                if ($item->inventory_updated) {
                    $item->restoreInventory();
                }
            }

            // One audit row for the whole action: order + line items + stock +
            // reversed journal entries + channel sync.
            app(\App\Services\AuditLogger::class)->flushAutoSummary('label_cancelled', [
                'cancelled_tracking_number' => $trackingNumber,
                'cancelled_carrier' => $carrierName,
            ], $order);

            DB::commit();

            // Remove tracking from eBay if this is an eBay order
            $ebayResult = null;
            if ($order->isEbayOrder() && !empty($order->channel_order_id)) {
                $ebayResult = $this->removeTrackingFromEbay($order);
            }

            $message = 'Shipping label cancelled successfully';
            if ($ebayResult) {
                if ($ebayResult['success']) {
                    $message .= ' and tracking removed from eBay';
                } else {
                    $message .= '. eBay tracking removal failed: ' . ($ebayResult['message'] ?? 'Unknown error');
                }
            }

            // Log the cancellation
            $order->setMeta('label_cancelled_' . time(), [
                'tracking_number' => $trackingNumber,
                'carrier' => $carrierName,
                'cancelled_at' => now()->toIso8601String(),
                'cancelled_by' => auth()->user()?->name ?? 'System',
                'ebay_result' => $ebayResult,
            ]);

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $order->fresh(['items']),
                'ebay_sync' => $ebayResult,
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            $auditContext->endAutoSummary();
            Log::error('Failed to cancel shipping label', [
                'order_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel shipping label: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove tracking information from eBay order.
     * Marks the order as not shipped on eBay.
     */
    protected function removeTrackingFromEbay(Order $order): array
    {
        try {
            $salesChannel = $order->salesChannel;
            if (!$salesChannel || !$salesChannel->isEbay()) {
                return [
                    'success' => false,
                    'message' => 'Not an eBay sales channel',
                ];
            }

            $ebayController = app(EbayController::class);

            // Get item ID and transaction ID from order items for fallback
            $firstItem = $order->items->first();
            $itemId = $firstItem?->channel_item_id;
            $transactionId = $firstItem?->channel_transaction_id;

            // Mark as not shipped (this removes the shipped status on eBay)
            // Note: eBay doesn't allow removing tracking once added, but marking as not shipped
            // effectively tells eBay the item hasn't been shipped yet
            $result = $ebayController->markOrderAsNotShipped(
                $salesChannel,
                $order->channel_order_id,
                $itemId,
                $transactionId
            );

            // Log the sync attempt
            $order->setMeta('ebay_tracking_removed_' . time(), [
                'result' => $result,
                'removed_at' => now()->toIso8601String(),
            ]);

            if (!$result['success']) {
                Log::warning('Failed to remove tracking from eBay', [
                    'order_id' => $order->id,
                    'channel_order_id' => $order->channel_order_id,
                    'result' => $result,
                ]);
            }

            return $result;

        } catch (Exception $e) {
            Log::error('Exception removing tracking from eBay', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Issue a full refund for a local (non-eBay) order.
     */
    public function refund(Request $request, string $id): JsonResponse
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        if ($order->isEbayOrder()) {
            return response()->json([
                'success' => false,
                'message' => 'Use the eBay API endpoints for eBay orders',
            ], 400);
        }

        if (!$order->canBeRefunded()) {
            return response()->json([
                'success' => false,
                'message' => 'Order cannot be refunded. It may already be refunded or not paid.',
            ], 400);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
            'comment' => 'nullable|string|max:1000',
        ]);

        try {
            $refundAmount = $order->getRefundableAmount();

            app(\App\Services\AuditLogger::class)->withEvent('order_refunded', $order, fn () => $order->update([
                'refund_status' => 'completed',
                'refund_amount' => $order->total,
                'total_refunded' => $order->total,
                'refund_initiated_at' => now(),
                'refund_completed_at' => now(),
                'payment_status' => 'refunded',
            ]), [
                'refund_amount' => $refundAmount,
                'reason' => $validated['reason'] ?? null,
                'comment' => $validated['comment'] ?? null,
            ]);

            // Log the refund
            $order->setMeta('refund_log_' . time(), [
                'type' => 'full_refund',
                'amount' => $refundAmount,
                'reason' => $validated['reason'] ?? null,
                'comment' => $validated['comment'] ?? null,
                'timestamp' => now()->toIso8601String(),
                'processed_by' => auth()->user()?->name ?? 'System',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Order refunded successfully',
                'refund_amount' => $refundAmount,
                'data' => $order->fresh(),
            ]);

        } catch (Exception $e) {
            Log::error('Failed to refund local order', [
                'order_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to refund order: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk delete orders
     */
    public function bulkDelete(Request $request): JsonResponse
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:orders,id',
        ]);

        try {
            $orders = Order::whereIn('id', $request->ids)->with('items')->get();
            $count = 0;

            foreach ($orders as $order) {
                // Restore inventory if items were deducted
                foreach ($order->items as $item) {
                    if ($item->inventory_updated) {
                        $item->restoreInventory();
                    }
                }
                $order->delete();
                $count++;
            }

            return response()->json([
                'success' => true,
                'message' => $count . ' order(s) deleted successfully.',
            ]);
        } catch (Exception $e) {
            Log::error('Failed to bulk delete orders', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while deleting orders: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Issue a partial refund for a local (non-eBay) order.
     */
    public function partialRefund(Request $request, string $id): JsonResponse
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        if ($order->isEbayOrder()) {
            return response()->json([
                'success' => false,
                'message' => 'Use the eBay API endpoints for eBay orders',
            ], 400);
        }

        $maxRefundable = $order->getRefundableAmount();

        if ($maxRefundable <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Order has already been fully refunded',
            ], 400);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', "max:{$maxRefundable}"],
            'reason' => 'nullable|string|max:500',
            'comment' => 'nullable|string|max:1000',
        ]);

        try {
            $amount = (float) $validated['amount'];

            // Record the partial refund
            app(\App\Services\AuditLogger::class)->withEvent('order_partially_refunded', $order, fn () => $order->recordPartialRefund($amount), [
                'refund_amount' => $amount,
                'reason' => $validated['reason'] ?? null,
                'comment' => $validated['comment'] ?? null,
            ]);

            // Log the refund
            $order->setMeta('refund_log_' . time(), [
                'type' => 'partial_refund',
                'amount' => $amount,
                'reason' => $validated['reason'] ?? null,
                'comment' => $validated['comment'] ?? null,
                'timestamp' => now()->toIso8601String(),
                'processed_by' => auth()->user()?->name ?? 'System',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Partial refund issued successfully',
                'refund_amount' => $amount,
                'total_refunded' => $order->fresh()->total_refunded,
                'data' => $order->fresh(),
            ]);

        } catch (Exception $e) {
            Log::error('Failed to issue partial refund for local order', [
                'order_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to issue partial refund: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Manually correct the refunded amount on an eBay order.
     *
     * eBay sometimes sends a refund notification without the actual amount,
     * causing the system to mark the whole order as refunded even when only
     * a partial refund was issued outside the app. This lets a user fix the
     * stored refund amount directly; downstream reports/accounting read
     * order_status/payment_status/total_refunded, so correcting those here
     * fixes those views too.
     */
    public function updateRefundAmount(Request $request, string $id): JsonResponse
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        if (!$order->isEbayOrder()) {
            return response()->json([
                'success' => false,
                'message' => 'This action is only available for eBay orders. Use the standard refund actions instead.',
            ], 400);
        }

        $validated = $request->validate([
            'refund_amount' => ['required', 'numeric', 'min:0', 'max:' . (float) $order->total],
            'note' => 'nullable|string|max:1000',
        ]);

        try {
            $order->correctRefundAmount((float) $validated['refund_amount'], $validated['note'] ?? null);

            return response()->json([
                'success' => true,
                'message' => 'Refund amount updated successfully',
                'data' => $order->fresh(),
            ]);
        } catch (Exception $e) {
            Log::error('Failed to correct refund amount', [
                'order_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update refund amount: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Manually trigger eBay order status sync.
     * Dispatches the UpdateEbayOrderStatusJob to sync cancel/refund/return statuses.
     */
    public function syncEbayOrderStatus(): JsonResponse
    {
        try {
            \App\Jobs\UpdateEbayOrderStatusJob::dispatch(90);

            return response()->json([
                'success' => true,
                'message' => 'eBay order status sync has been queued. Statuses will be updated shortly.',
            ]);
        } catch (Exception $e) {
            Log::error('Failed to dispatch eBay order status sync', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to start sync: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Close FedEx Ground shipments for the day (End of Day).
     * This commits shipments to FedEx and generates the manifest for pickup.
     */
    public function closeFedExShipments(Request $request): JsonResponse
    {
        try {
            // Get the default FedEx carrier
            $carrier = Shipping::where('type', 'fedex')
                ->where('active_status', '1')
                ->where('delete_status', '0')
                ->first();

            if (!$carrier) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active FedEx carrier found.',
                ], 404);
            }

            $fedexService = new \App\Services\FedexService($carrier);
            $closeDate = $request->input('close_date', date('Y-m-d'));

            $result = $fedexService->closeShipments($closeDate);

            // Save manifest if present
            if (!empty($result['manifest'])) {
                $filename = "fedex-manifests/manifest-{$closeDate}.pdf";
                Storage::put($filename, base64_decode($result['manifest']));
                $result['manifest_path'] = $filename;
            }

            return response()->json([
                'success' => $result['success'],
                'message' => $result['message'],
                'confirmation_number' => $result['confirmation_number'] ?? null,
                'manifest_path' => $result['manifest_path'] ?? null,
            ]);
        } catch (Exception $e) {
            Log::error('Failed to close FedEx shipments', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to close shipments: ' . $e->getMessage(),
            ], 500);
        }
    }
}
