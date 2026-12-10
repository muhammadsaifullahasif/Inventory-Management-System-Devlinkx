<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BillController;
use App\Http\Controllers\EbayController;
use App\Http\Controllers\RackController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\MarketResearchSettingController;
use App\Http\Controllers\MessageSettingController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderReturnController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\MarketResearchController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\SalesChannelController;
use App\Http\Controllers\GeneralLedgerController;
use App\Http\Controllers\ChartOfAccountController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\ShippingSettingController;
use App\Http\Controllers\SystemHealthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BackupSettingController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuditSettingController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\GeneralSettingController;
use App\Http\Controllers\Auth\LoginOtpController;

Auth::routes([
    'register' => false,
]);

Route::middleware('guest')->group(function () {
    Route::get('login/verify', [LoginOtpController::class, 'showForm'])->name('login.otp.form');
    Route::post('login/verify', [LoginOtpController::class, 'verify'])->name('login.otp.verify')->middleware('throttle:10,1');
});

// Route::get('/home', [App\Http\Controllers\HomeController::class, 'index'])->name('home');

// Files attached to replies. Public on purpose: eBay downloads them from here (see MessageAttachmentController).
Route::get('/message-files/{token}/{name}', [\App\Http\Controllers\MessageAttachmentController::class, 'show'])
    ->middleware('throttle:120,1')->name('messages.file');

Route::middleware(['auth'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    // Notifications page + bell dropdown
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
    Route::post('/notifications/{id}/mark-as-read', [NotificationController::class, 'markAsRead'])->name('notifications.mark-as-read');
    Route::post('/notifications/mark-all-as-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-as-read');

    // Dashboard Widget Settings
    Route::get('/dashboard/widgets', [DashboardController::class, 'widgetSettings'])->name('dashboard.widgets');
    Route::post('/dashboard/widgets', [DashboardController::class, 'updateWidgetSettings'])->name('dashboard.widgets.update');
    Route::post('/dashboard/widgets/toggle', [DashboardController::class, 'toggleWidget'])->name('dashboard.widgets.toggle');
    Route::post('/dashboard/widgets/reset', [DashboardController::class, 'resetWidgets'])->name('dashboard.widgets.reset');

    Route::post('/users/bulk-delete', [UserController::class, 'bulkDelete'])->name('users.bulk-delete');
    Route::resource('/users', UserController::class);
    Route::post('/roles/bulk-delete', [RoleController::class, 'bulkDelete'])->name('roles.bulk-delete');
    Route::resource('/roles', RoleController::class);
    Route::post('/permissions/bulk-delete', [PermissionController::class, 'bulkDelete'])->name('permissions.bulk-delete');
    Route::resource('/permissions', PermissionController::class);

    // System Health & Monitoring
    Route::prefix('system-health')->name('system-health.')->group(function () {
        Route::get('/', [SystemHealthController::class, 'index'])->name('index');
        Route::post('/failed-jobs/{id}/retry', [SystemHealthController::class, 'retryFailedJob'])->name('failed-jobs.retry');
        Route::delete('/failed-jobs/{id}', [SystemHealthController::class, 'deleteFailedJob'])->name('failed-jobs.delete');
        Route::post('/failed-jobs/clear', [SystemHealthController::class, 'clearFailedJobs'])->name('failed-jobs.clear');
        Route::post('/failed-jobs/bulk-retry', [SystemHealthController::class, 'bulkRetryFailedJobs'])->name('failed-jobs.bulk-retry');
        Route::post('/failed-jobs/bulk-delete', [SystemHealthController::class, 'bulkDeleteFailedJobs'])->name('failed-jobs.bulk-delete');
        Route::post('/uptime/check-now', [SystemHealthController::class, 'checkUptimeNow'])->name('uptime.check-now');
        Route::post('/crawl/run', [SystemHealthController::class, 'runCrawlNow'])->name('crawl.run');
    });

    // Backups
    Route::prefix('backups')->name('backups.')->group(function () {
        Route::get('/', [BackupController::class, 'index'])->name('index');
        Route::post('/run', [BackupController::class, 'run'])->name('run');
        Route::post('/monitor', [BackupController::class, 'monitor'])->name('monitor');
        Route::get('/{filename}/download', [BackupController::class, 'download'])->name('download')->where('filename', '[A-Za-z0-9._-]+\.zip');
        Route::delete('/{filename}', [BackupController::class, 'destroy'])->name('destroy')->where('filename', '[A-Za-z0-9._-]+\.zip');

    });

    // Audit Trail
    Route::prefix('audit-logs')->name('audit-logs.')->group(function () {
        Route::get('/{uuid}', [AuditLogController::class, 'show'])->name('show')->where('uuid', '[0-9a-fA-F-]{36}');
        Route::get('/', [AuditLogController::class, 'index'])->name('index');
    });

    // Settings (consolidated: Audit Log, Backup, Shipping)
    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::get('/general', [GeneralSettingController::class, 'edit'])->name('general.edit');
        Route::put('/general', [GeneralSettingController::class, 'update'])->name('general.update');
        Route::get('/audit-log', [AuditSettingController::class, 'edit'])->name('audit-log.edit');
        Route::put('/audit-log', [AuditSettingController::class, 'update'])->name('audit-log.update');
        Route::get('/backup', [BackupSettingController::class, 'edit'])->name('backup.edit');
        Route::put('/backup', [BackupSettingController::class, 'update'])->name('backup.update');
        Route::get('/shipping', [ShippingSettingController::class, 'edit'])->name('shipping.edit');
        Route::put('/shipping', [ShippingSettingController::class, 'update'])->name('shipping.update');
        Route::get('/market-research', [MarketResearchSettingController::class, 'edit'])->name('market-research.edit');
        Route::put('/market-research', [MarketResearchSettingController::class, 'update'])->name('market-research.update');
        Route::get('/messages', [MessageSettingController::class, 'edit'])->name('messages.edit');
        Route::put('/messages/auto-reply', [MessageSettingController::class, 'updateAutoReply'])->name('messages.auto-reply.update');
        Route::post('/messages/replies',[MessageSettingController::class, 'store'])->name('messages.replies.store');
        Route::put('/messages/replies/{reply}', [MessageSettingController::class, 'update'])->whereNumber('reply')->name('messages.replies.update');
        Route::delete('/messages/replies/{reply}', [MessageSettingController::class, 'destroy'])->whereNumber('reply')->name('messages.replies.destroy');
    });

    // Categories
    Route::post('/categories/bulk-delete', [CategoryController::class, 'bulkDelete'])->name('categories.bulk-delete');
    Route::resource('/categories', CategoryController::class);

    // Brands
    Route::post('/brands/bulk-delete', [BrandController::class, 'bulkDelete'])->name('brands.bulk-delete');
    Route::resource('/brands', BrandController::class);

    // Suppliers
    Route::post('/suppliers/bulk-delete', [SupplierController::class, 'bulkDelete'])->name('suppliers.bulk-delete');
    Route::resource('/suppliers', SupplierController::class);

    // Warehouses
    Route::post('/warehouses/bulk-delete', [WarehouseController::class, 'bulkDelete'])->name('warehouses.bulk-delete');
    Route::resource('/warehouses', WarehouseController::class);

    // Racks
    Route::get('/racks/print-label/{id}', [RackController::class, 'printLabel'])->name('racks.print-label');
    Route::get('/racks/label/print/{id}', [RackController::class, 'printLabelView'])->name('racks.label.print');
    Route::get('/racks/label/bulk', [RackController::class, 'bulkPrintLabelForm'])->name('racks.label.bulk-form');
    Route::post('/racks/label/bulk', [RackController::class, 'bulkPrintLabel'])->name('racks.label.bulk-print');
    Route::post('/racks/bulk-delete', [RackController::class, 'bulkDelete'])->name('racks.bulk-delete');
    Route::resource('/racks', RackController::class);
    Route::get('/warehouses/{warehouse}/racks', [RackController::class, 'getRacksByWarehouse'])->name('warehouses.racks');

    // Products
    Route::get('/products/import', [ProductController::class, 'import_products'])->name('products.import');
    Route::get('/products/import/template', [ProductController::class, 'downloadImportTemplate'])->name('products.import.template');
    Route::post('/products/import/preview', [ProductController::class, 'import_products_preview'])->name('products.import.preview');
    Route::get('/products/import/preview', [ProductController::class, 'import_products_preview_show'])->name('products.import.preview.show');
    Route::post('/products/import/store', [ProductController::class, 'import_products_store'])->name('products.import.store');
    Route::get('/products/bulk-update', [ProductController::class, 'bulkUpdateForm'])->name('products.bulk-update.form');
    Route::post('/products/bulk-update', [ProductController::class, 'bulkUpdate'])->name('products.bulk-update');
    Route::get('/products/search/{query}', [ProductController::class, 'search'])->name('products.search');
    Route::get('/products/print-barcode/{id}', [ProductController::class, 'printBarcode'])->name('products.print-barcode');
    Route::get('/products/barcode/print/{id}', [ProductController::class, 'printBarcodeView'])->name('products.barcode.print');
    Route::get('/products/barcode/bulk', [ProductController::class, 'bulkPrintBarcodeForm'])->name('products.barcode.bulk-form');
    Route::post('/products/barcode/bulk', [ProductController::class, 'bulkPrintBarcode'])->name('products.barcode.bulk-print');
    Route::post('/products/{id}/update-stock', [ProductController::class, 'updateStock'])->name('products.update-stock');
    Route::post('/products/bulk-delete', [ProductController::class, 'bulkDelete'])->name('products.bulk-delete');
    Route::post('/products/bulk-sync', [ProductController::class, 'bulkSync'])->name('products.bulk-sync');
    Route::get('/products/export', [ProductController::class, 'export'])->name('products.export');
    Route::resource('/products', ProductController::class);

    // Market Research (eBay competitor price comparison)
    Route::get('/market-research', [MarketResearchController::class, 'index'])->name('market-research.index');
    Route::get('/market-research/export', [MarketResearchController::class, 'export'])->name('market-research.export');
    Route::get('/market-research/{product}', [MarketResearchController::class, 'show'])->whereNumber('product')->name('market-research.show');
    Route::get('/market-research/{product}/export', [MarketResearchController::class, 'exportHistory'])->whereNumber('product')->name('market-research.export-history');

    // Product Bundle Stock Calculation (AJAX)
    Route::post('/bundles/calculate-stock', [ProductController::class, 'calculateStock'])->name('bundles.calculate-stock');

    // Purchases
    Route::get('/purchases/import', [PurchaseController::class, 'import_purchases'])->name('purchases.import');
    Route::get('/purchases/import/template', [PurchaseController::class, 'downloadImportTemplate'])->name('purchases.import.template');
    Route::post('/purchases/import/preview', [PurchaseController::class, 'import_purchase_preview'])->name('purchases.import.preview');
    Route::post('/purchases/import/store', [PurchaseController::class, 'import_purchases_store'])->name('purchases.import.store');
    Route::post('/purchases/bulk-delete', [PurchaseController::class, 'bulkDelete'])->name('purchases.bulk-delete');
    Route::resource('/purchases', PurchaseController::class);
    Route::get('/purchases/{id}/receive', [PurchaseController::class, 'receiveStock'])->name('purchases.receive');
    Route::post('/purchases/{id}/receive', [PurchaseController::class, 'processReceiveStock'])->name('purchases.receive.store');

    // Messages inbox (buyer conversations from every connected store)
    Route::get('/messages', [MessageController::class, 'index'])->name('messages.index');
    Route::get('/messages/feed', [MessageController::class, 'feed'])->name('messages.feed');
    Route::get('/messages/counts', [MessageController::class, 'counts'])->name('messages.counts');
    Route::get('/messages/{thread}', [MessageController::class, 'show'])->whereNumber('thread')->name('messages.show');
    Route::post('/messages/{thread}/refresh', [MessageController::class, 'refresh'])
        ->whereNumber('thread')->middleware('throttle:60,1')->name('messages.refresh');
    Route::middleware('throttle:60,1')->whereNumber(['thread', 'message'])->group(function () {
        Route::post('/messages/{thread}/reply', [MessageController::class, 'reply'])->name('messages.reply');
        Route::post('/messages/{thread}/messages/{message}/retry', [MessageController::class, 'retry'])->name('messages.retry');
        Route::post('/messages/{thread}/note', [MessageController::class, 'note'])->name('messages.note');
        Route::post('/messages/{thread}/status', [MessageController::class, 'status'])->name('messages.status');
        Route::post('/messages/{thread}/assign', [MessageController::class, 'assign'])->name('messages.assign');
        Route::post('/messages/{thread}/read', [MessageController::class, 'read'])->name('messages.read');
    });

    // Sales Channel
    Route::resource('/sales-channels', SalesChannelController::class);
    Route::get('/ebay/callback', [SalesChannelController::class, 'ebay_callback'])->name('ebay.callback');

    // eBay Notification Management
    Route::get('/ebay/notifications/status/{id}', [SalesChannelController::class, 'checkNotificationStatus'])->name('ebay.notifications.status');
    Route::post('/ebay/notifications/resubscribe/{id}', [SalesChannelController::class, 'resubscribeNotifications'])->name('ebay.notifications.resubscribe');
    Route::post('/ebay/notifications/disable/{id}', [SalesChannelController::class, 'disableNotifications'])->name('ebay.notifications.disable');

    // eBay Seller Listings (Trading API - GetSellerList)
    Route::get('/ebay/listings-all/active/{id}', [EbayController::class, 'getAllActiveListings'])->name('ebay.listings-all.active');

    // eBay Get Single Item Details (Trading API - GetItem)
    Route::get('/ebay/item/{id}/{itemId}', [EbayController::class, 'getItemDetails'])->name('ebay.item.details');

    // eBay Get Item Details by SKU (GetSellerList lookup + GetItem) — used to prefill listing fields before a local link exists
    Route::get('/ebay/item-by-sku/{id}', [EbayController::class, 'getItemDetailsBySku'])->name('ebay.item.details-by-sku');

    // eBay Update Listing (Trading API - ReviseItem)
    // Route::put('/ebay/listing/{id}/{itemId}', [EbayController::class, 'updateListing'])->name('ebay.listing.update');
    // Route::patch('/ebay/listing/{id}/{itemId}/quantity', [EbayController::class, 'updateListingQuantity'])->name('ebay.listing.update.quantity');
    // Route::patch('/ebay/listing/{id}/{itemId}/price', [EbayController::class, 'updateListingPrice'])->name('ebay.listing.update.price');

    // eBay Import Status
    Route::get('/ebay/import-status/{importLogId}', [EbayController::class, 'getImportStatus'])->name('ebay.import.status');
    Route::get('/ebay/import-logs', [EbayController::class, 'listImportLogs'])->name('ebay.import.logs');
    Route::get('/ebay/import-logs/latest/{salesChannelId}', [EbayController::class, 'getLatestImportLog'])->name('ebay.import.latest');

    // eBay Sync Listings (import new products only)
    Route::get('/ebay/listings/sync/{id}', [EbayController::class, 'syncListings'])->name('ebay.listings.sync');

    // eBay Orders
    Route::get('/ebay/orders/sync/{id}', [EbayController::class, 'syncOrders'])->name('ebay.orders.sync');
    Route::get('/ebay/orders/sync-queue/{id}', [EbayController::class, 'syncOrdersQueue'])->name('ebay.orders.sync.queue');
    Route::get('/ebay/orders/{id}', [EbayController::class, 'getOrders'])->name('ebay.orders.list');

    Route::get('/ebay/orders/import/{id}', [EbayController::class, 'getEbayOrders'])->name('ebay.orders.import');
    Route::get('/ebay/notifications/subscribed/{id}', [EbayController::class, 'getNotificationEvents'])->name('ebay.notifications.subscribed');

    // Orders Management
    Route::post('/orders/shipping-rates', [OrderController::class, 'getShippingRates'])->name('orders.shipping-rates');
    Route::get('/orders/{id}/rate-info', [OrderController::class, 'rateInfo'])->name('orders.rate-info');
    Route::get('/orders/export', [OrderController::class, 'export'])->name('orders.export');
    Route::post('/orders/bulk-delete',[OrderController::class, 'bulkDelete'])->name('orders.bulk-delete');
    Route::resource('/orders', OrderController::class);
    Route::get('/orders/ebay/{ebayOrderId}', [OrderController::class, 'getByEbayOrderId'])->name('orders.ebay');
    Route::post('/orders/{id}/ship', [OrderController::class, 'markAsShipped'])->name('orders.ship');
    Route::post('/orders/{id}/generate-label', [OrderController::class, 'generateShippingLabel'])->name('orders.generate-label');
    Route::post('/orders/{id}/generate-multi-labels', [OrderController::class, 'generateMultiPackageLabels'])->name('orders.generate-multi-labels');
    Route::post('/orders/{id}/cancel-label', [OrderController::class, 'cancelLabel'])->name('orders.cancel-label');
    Route::get('/orders/{id}/label', [OrderController::class, 'downloadLabel'])->name('orders.label');
    Route::post('/orders/{id}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
    Route::post('/orders/{id}/refund', [OrderController::class, 'refund'])->name('orders.refund');
    Route::post('/orders/{id}/refund/partial', [OrderController::class, 'partialRefund'])->name('orders.refund.partial');
    Route::post('/orders/{id}/refund/edit', [OrderController::class, 'updateRefundAmount'])->name('orders.refund.edit');
    Route::post('/orders/sync-ebay-status', [OrderController::class, 'syncEbayOrderStatus'])->name('orders.sync-ebay-status');
    Route::post('/orders/close-fedex-shipments', [OrderController::class, 'closeFedExShipments'])->name('orders.close-fedex-shipments');
    Route::get('/orders-statistics', [OrderController::class, 'statistics'])->name('orders.statistics');
    Route::get('/orders-returns-refunds', [OrderController::class, 'returnsRefunds'])->name('orders.returns-refunds');
    Route::get('/orders-returns-refunds/export', [OrderController::class, 'exportReturnsRefunds'])->name('orders.returns-refunds.export');
    Route::get('/orders-unmatched-skus', [OrderController::class, 'unmatchedSkus'])->name('orders.unmatched-skus');
    Route::get('/orders-out-of-stock', [OrderController::class, 'outOfStockOrders'])->name('orders.out-of-stock');
    Route::get('/orders-out-of-stock/export', [OrderController::class, 'exportOutOfStockOrders'])->name('orders.out-of-stock.export');
    Route::get('/orders-unmatched-skus/export', [OrderController::class, 'exportUnmatchedSkus'])->name('orders.unmatched-skus.export');
    Route::get('/orders-zero-shipping', [OrderController::class, 'zeroShippingOrders'])->name('orders.zero-shipping');
    Route::get('/orders-zero-shipping/{id}/add-shipping-cost', [OrderController::class, 'addShippingCost'])->whereNumber('id')->name('orders.shipping-cost.create');
    Route::post('/orders-zero-shipping/{id}/add-shipping-cost', [OrderController::class, 'storeShippingCost'])->whereNumber('id')->name('orders.shipping-cost.store');
    Route::get('/orders-zero-shipping/export', [OrderController::class, 'exportZeroShippingOrders'])->name('orders.zero-shipping.export');

    // Returns (manual + eBay, restock-tracked)
    Route::post('/orders/{orderId}/returns', [OrderReturnController::class, 'store'])->name('orders.returns.store');
    Route::post('/orders/returns/{returnId}/approve', [OrderReturnController::class, 'approve'])->name('orders.returns.approve');
    Route::post('/orders/returns/{returnId}/decline', [OrderReturnController::class, 'decline'])->name('orders.returns.decline');
    Route::post('/orders/returns/{returnId}/mark-received', [OrderReturnController::class, 'markReceived'])->name('orders.returns.mark-received');
    Route::post('/orders/returns/{returnId}/close', [OrderReturnController::class, 'close'])->name('orders.returns.close');


    // Shipping
    Route::post('/shipping/bulk-delete', [ShippingController::class, 'bulkDelete'])->name('shipping.bulk-delete');
    Route::resource('/shipping', ShippingController::class);
    Route::post('/shipping/{id}/toggle-status', [ShippingController::class, 'toggleStatus'])->name('shipping.toggle-status');
    Route::post('/shipping/validate-address', [ShippingController::class, 'validateAddress'])->name('shipping.validate-address');


    // Chart of Accounts
    Route::resource('chart-of-accounts', ChartOfAccountController::class);
    Route::get('chart-of-accounts-next-code/{parent}', [ChartOfAccountController::class, 'getNextCode'])->name('chart-of-accounts.next-code');
    Route::get('chart-of-accounts-by-group/{group}', [ChartOfAccountController::class, 'getByGroup'])->name('chart-of-accounts.by-group');
    Route::get('chart-of-accounts-expense', [ChartOfAccountController::class, 'getExpenseAccounts'])->name('chart-of-accounts.expense');
    Route::get('chart-of-accounts-bank-cash', [ChartOfAccountController::class, 'getBankCashAccounts'])->name('chart-of-accounts.bank-cash');
    Route::post('chart-of-accounts-quick-store', [ChartOfAccountController::class, 'quickStore'])->name('chart-of-accounts.quick-store');

    // Bills
    Route::resource('bills', BillController::class);
    Route::post('bills/{bill}/post', [BillController::class, 'post'])->name('bills.post');
    Route::get('bills-expense-accounts/{group}', [BillController::class, 'getExpenseAccountsByGroup'])
        ->name('bills.expense-accounts');

    // Payments
    Route::resource('payments', PaymentController::class)->except(['edit', 'update']);
    Route::get('payments-bill-details/{bill}', [PaymentController::class, 'getBillDetails'])
        ->name('payments.bill-details');

    // Journal Entries
    Route::resource('journal-entries', JournalEntryController::class)->only(['index', 'show']);

    // General Ledger
    Route::get('general-ledger', [GeneralLedgerController::class, 'index'])->name('general-ledger.index');

    // Reports
    Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
    Route::get('reports/trial-balance/export', [ReportController::class, 'exportTrialBalance'])->name('reports.trial-balance.export');
    Route::get('reports/expense', [ReportController::class, 'expenseReport'])->name('reports.expense');
    Route::get('reports/expense/export', [ReportController::class, 'exportExpenseReport'])->name('reports.expense.export');
    Route::get('reports/supplier-ledger', [ReportController::class, 'supplierLedger'])->name('reports.supplier-ledger');
    Route::get('reports/supplier-ledger/export', [ReportController::class, 'exportSupplierLedger'])->name('reports.supplier-ledger.export');
    Route::get('reports/bank-summary', [ReportController::class, 'bankSummary'])->name('reports.bank-summary');
    Route::get('reports/bank-summary/export', [ReportController::class, 'exportBankSummary'])->name('reports.bank-summary.export');
    Route::get('reports/purchase', [ReportController::class, 'purchaseReport'])->name('reports.purchase');
    Route::get('reports/purchase/export', [ReportController::class, 'exportPurchaseReport'])->name('reports.purchase.export');
    Route::get('reports/purchase/{purchase}/export-single', [ReportController::class, 'exportSinglePurchase'])->name('reports.purchase.export-single');
    Route::get('reports/inventory-valuation', [ReportController::class, 'inventoryValuation'])->name('reports.inventory-valuation');
    Route::get('reports/inventory-valuation/export', [ReportController::class, 'exportInventoryValuation'])->name('reports.inventory-valuation.export');
    Route::get('reports/shipping-checklist', [ReportController::class, 'shippingChecklist'])->name('reports.shipping-checklist');
    Route::get('reports/shipping-checklist/pdf', [ReportController::class, 'shippingChecklistPdf'])->name('reports.shipping-checklist.pdf');
    Route::get('reports/stock-movement', [ReportController::class, 'stockMovement'])->name('reports.stock-movement');
    Route::get('reports/out-of-stock', [ReportController::class, 'outOfStock'])->name('reports.out-of-stock');
    Route::get('reports/slow-moving-items', [ReportController::class, 'slowMovingItems'])->name('reports.slow-moving-items');
    Route::get('reports/frequently-ordered-items', [ReportController::class, 'frequentlyOrderedItems'])->name('reports.frequently-ordered-items');

    // Report Exports
    Route::get('reports/out-of-stock/export', [ReportController::class, 'exportOutOfStock'])->name('reports.out-of-stock.export');
    Route::get('reports/slow-moving-items/export', [ReportController::class, 'exportSlowMovingItems'])->name('reports.slow-moving-items.export');
    Route::get('reports/frequently-ordered-items/export', [ReportController::class, 'exportFrequentlyOrderedItems'])->name('reports.frequently-ordered-items.export');
    Route::get('reports/cogs', [ReportController::class, 'cogsReport'])->name('reports.cogs');
    Route::get('reports/cogs/export', [ReportController::class, 'exportCogsReport'])->name('reports.cogs.export');
    Route::get('reports/gross-profit', [ReportController::class, 'grossProfitReport'])->name('reports.gross-profit');
    Route::get('reports/gross-profit/export', [ReportController::class, 'exportGrossProfitReport'])->name('reports.gross-profit.export');
    Route::get('reports/comparison', [ReportController::class, 'comparisonReport'])->name('reports.comparison');
    Route::get('reports/comparison/export', [ReportController::class, 'exportComparisonReport'])->name('reports.comparison.export');
    Route::get('reports/revenue', [ReportController::class, 'revenueReport'])->name('reports.revenue');
    Route::get('reports/revenue/export', [ReportController::class, 'exportRevenueReport'])->name('reports.revenue.export');
    Route::get('reports/shipping-expenses', [ReportController::class, 'shippingExpensesReport'])->name('reports.shipping-expenses');
    Route::get('reports/shipping-expenses/export', [ReportController::class, 'exportShippingExpensesReport'])->name('reports.shipping-expenses.export');
    Route::get('reports/ebay-expenses', [ReportController::class, 'ebayExpensesReport'])->name('reports.ebay-expenses');
    Route::get('reports/ebay-expenses/export', [ReportController::class, 'exportEbayExpensesReport'])->name('reports.ebay-expenses.export');
    Route::get('reports/net-profit', [ReportController::class, 'netProfitReport'])->name('reports.net-profit');
    Route::get('reports/net-profit/export', [ReportController::class, 'exportNetProfitReport'])->name('reports.net-profit.export');
});

