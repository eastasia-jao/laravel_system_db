<?php

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\ConfigurationController;
use App\Http\Controllers\MarketingDashboardController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventInventoryController;
use App\Http\Controllers\FullyBookedOrderController;
use App\Http\Controllers\HubController;
use App\Http\Controllers\InventoryTransactionController;
use App\Http\Controllers\NationalInventoryController;
use App\Http\Controllers\NationalPulloutController;
use App\Http\Controllers\PrivateApiController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductFileRequestController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RetailController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SalesReportController;
use App\Http\Controllers\StaffActivityLogController;
use App\Http\Controllers\StockAllocationController;
use App\Http\Controllers\TrustedDeviceController;
use App\Http\Controllers\UnitTypeController;
use App\Http\Controllers\UserController;
use App\Models\StaffActivityLog;
use App\Models\StoreHub;
use Illuminate\Support\Facades\Route;

// 1. Public Routes
Route::get('/', function () {
    return redirect()->route('login');
});

Route::view('/privacy', 'privacy')->name('privacy');

require __DIR__.'/auth.php';

// 2. Protected Routes
Route::middleware(['auth', 'trusted-device', 'idle-timeout', 'password.changed'])->group(function () {
    Route::prefix('api')->name('api.')->group(function () {
        Route::get('/me', [PrivateApiController::class, 'me'])->name('me');
        Route::get('/products', [PrivateApiController::class, 'products'])->middleware('can:view-products')->name('products.index');
        Route::get('/products/search', [PrivateApiController::class, 'productSearch'])->middleware('can:view-products')->name('products.search');
        Route::get('/hubs/{hubId}/products/import-status', [PrivateApiController::class, 'importStatus'])->middleware(['hub.access', 'can:manage-inventory'])->name('hubs.products.import-status');
        Route::get('/notifications', [PrivateApiController::class, 'notifications'])->name('notifications.index');
        Route::post('/notifications/read-all', [PrivateApiController::class, 'readAllNotifications'])->name('notifications.read-all');
        Route::post('/notifications/{notification}/read', [PrivateApiController::class, 'readNotification'])->name('notifications.read');
    });

    Route::get('/product-catalog', [CatalogController::class, 'index'])->middleware('can:manage-shared-catalog')->name('catalog.index');
    Route::post('/product-catalog/assign', [CatalogController::class, 'assign'])->middleware('can:manage-shared-catalog')->name('catalog.assign');
    Route::get('/sales/order-number-preview', [SalesController::class, 'previewOrderNumber'])->middleware('can:access-sales')->name('sales.order-number-preview');
    Route::get('/product-file-requests', [ProductFileRequestController::class, 'index'])->middleware('can:view-products')->name('product-file-requests.index');
    // Legacy detail routes remain available for previously created records.
    // New Admin/Inventory Staff imports and exports do not use an approval flow.
    Route::get('/product-file-requests/{fileRequest}', [ProductFileRequestController::class, 'show'])->middleware('can:view-products')->name('product-file-requests.show');
    Route::post('/product-file-requests/{fileRequest}/review', [ProductFileRequestController::class, 'review'])->middleware('can:verify-inventory')->name('product-file-requests.review');
    Route::get('/product-file-requests/{fileRequest}/download', [ProductFileRequestController::class, 'download'])->middleware('can:view-products')->name('product-file-requests.download');
    Route::post('/notifications/read-all', function () {
        auth()->user()->unreadNotifications->markAsRead();

        return back();
    })->name('notifications.read-all');

    Route::get('/notifications', function () {
        $notifications = auth()->user()->notifications()->latest()->paginate(20);
        $notificationHubIds = $notifications->getCollection()
            ->pluck('data.hub_id')
            ->filter()
            ->unique()
            ->values();
        $notificationHubs = StoreHub::whereIn('id', $notificationHubIds)->get()->keyBy('id');

        return view('notifications.index', compact('notifications', 'notificationHubs'));
    })->name('notifications.index');

    Route::get('/notifications/feed', function () {
        $notifications = auth()->user()->notifications()->latest()->limit(10)->get();
        $notificationHubIds = $notifications->pluck('data.hub_id')->filter()->unique()->values();
        $notificationHubs = StoreHub::whereIn('id', $notificationHubIds)->get()->keyBy('id');

        return response()->json([
            'unread_count' => auth()->user()->unreadNotifications()->count(),
            'html' => view('layouts.notification-feed', compact('notifications', 'notificationHubs'))->render(),
        ]);
    })->name('notifications.feed');

    Route::post('/session/activity', function () {
        session(['last_user_activity_at' => now()->timestamp]);

        return response()->noContent();
    })->name('session.activity');

    Route::get('/notifications/{notification}/read', function (string $notification) {
        $record = auth()->user()->notifications()->whereKey($notification)->firstOrFail();
        $record->markAsRead();

        if (auth()->user()?->role === 'sales_associate'
            && in_array($record->data['event'] ?? null, ['branch_transfer_approved', 'branch_transfer_rejected'], true)) {
            $reference = $record->data['reference'] ?? null;
            if (! $reference && preg_match('/Transfer Document ([^ ]+)/', $record->data['message'] ?? '', $matches)) {
                $reference = $matches[1];
            }
            $hasVisibleTransferLog = $reference && StaffActivityLog::where('action_type', 'branch_transfer_sent')
                ->whereIn('store_hub_id', auth()->user()->accessibleStoreHubIds())
                ->where('description', 'like', '%'.$reference.'%')
                ->exists();

            if ($hasVisibleTransferLog) {
                return redirect()->route('staff-logs.index', ['search' => $reference]);
            }
        }

        $destination = $record->data['url'] ?? route('dashboard');
        if (($record->data['event'] ?? null) === 'confirmed') {
            $notificationChannel = $record->data['channel'] ?? null;
            if (! $notificationChannel && is_string($destination)) {
                parse_str((string) parse_url($destination, PHP_URL_QUERY), $destinationQuery);
                $notificationChannel = $destinationQuery['channel'] ?? null;
            }
            $notificationChannel = strtolower(str_replace(['-', ' '], '_', (string) $notificationChannel));

            if (in_array($notificationChannel, ['shopee', 'lazada', 'tiktok'], true) && ! empty($record->data['hub_id'])) {
                $destination = route('hub.marketplace-orders', [
                    'hub' => $record->data['hub_id'],
                    'channel' => $notificationChannel,
                ]);
            }
        }
        if (($record->data['event'] ?? null) === 'return_recorded') {
            $returnChannel = $record->data['channel'] ?? null;
            if (! $returnChannel && is_string($destination)) {
                parse_str((string) parse_url($destination, PHP_URL_QUERY), $destinationQuery);
                $returnChannel = $destinationQuery['channel'] ?? null;
            }
            $returnChannel = strtolower(str_replace(['-', ' '], '_', (string) $returnChannel));
            if (! empty($record->data['hub_id'])) {
                $destination = match ($returnChannel) {
                    'shopee', 'lazada' => route('hub.marketplace-returns', [
                        'hub' => $record->data['hub_id'],
                        'channel' => $returnChannel,
                    ]),
                    'tiktok' => route('hub.tiktok-returns', ['hub' => $record->data['hub_id']]),
                    'fully_booked' => route('hub.fully-booked-returns', ['hub' => $record->data['hub_id']]),
                    default => $destination,
                };
            }
        }
        if (! in_array(auth()->user()?->role, ['admin', 'inventory_staff'], true)
            && str_contains($destination, '/pending-sales')) {
            return redirect()->route('dashboard')->with('notification_error',
                'Access restricted. The Inventory Verification Queue is only available to inventory staff and admins. You can read the verification update in your notifications.');
        }

        return redirect()->to($destination);
    })->name('notifications.read');

    // Dashboard
    Route::get('/dashboard', [HubController::class, 'inventoryIndex'])->middleware('can:access-dashboard')->name('dashboard');
    Route::get('/marketing-dashboard', [MarketingDashboardController::class, 'index'])
        ->middleware('marketing.channel')
        ->name('marketing.dashboard');
    Route::get('/dashboard/inventory-alerts', [HubController::class, 'inventoryAlerts'])
        ->middleware('can:access-dashboard')
        ->name('dashboard.inventory-alerts');

    // Configuration Panel & Master Data (admin only)
    Route::middleware(['can:manage-master-data'])->group(function () {
        Route::get('/configuration', [ConfigurationController::class, 'index'])->name('configuration');

        // Store Hub Routes
        Route::prefix('storehub')->name('storehub.')->group(function () {
            Route::post('/', [ConfigurationController::class, 'storeHub'])->name('storeHub');
            Route::put('/{id}', [ConfigurationController::class, 'updateHub'])->name('update');
            Route::patch('/{id}/toggle', [ConfigurationController::class, 'toggleHubStatus'])->name('toggle-status');
            Route::delete('/{id}', [ConfigurationController::class, 'destroyHub'])->name('destroy');
        });
        Route::post('/configuration/store-hub', [ConfigurationController::class, 'storeHub'])->name('units.storeHub');

        Route::post('/documentation-branches', [ConfigurationController::class, 'storeDocumentationBranch'])
            ->name('documentation-branches.store');
        Route::patch('/documentation-branches/{documentationBranch}/toggle', [ConfigurationController::class, 'toggleDocumentationBranchStatus'])
            ->name('documentation-branches.toggle');

        // Unit Type Routes
        Route::prefix('unittypes')->name('unittypes.')->group(function () {
            Route::post('/', [UnitTypeController::class, 'store'])->name('store');
            Route::patch('/{id}/toggle-status', [UnitTypeController::class, 'toggleStatus'])->name('toggle-status');
            Route::delete('/{id}', [UnitTypeController::class, 'destroy'])->name('destroy');
        });
        Route::post('/unit-types', [UnitTypeController::class, 'store']);

        // Retail Department & Group Routes
        Route::prefix('retail')->name('retail.')->group(function () {
            Route::post('/department/store', [RetailController::class, 'storeDept'])->name('storeDept');
            Route::post('/group/store', [RetailController::class, 'storeGroup'])->name('storeGroup');
        });

        // Brands & Configuration Deletions
        Route::post('/brands', [ConfigurationController::class, 'storeBrand'])->name('brands.store');
        Route::delete('/brands/{id}', [ConfigurationController::class, 'destroyBrand'])->name('brands.destroy');
        Route::delete('/configuration/departments/{id}', [ConfigurationController::class, 'destroyDepartment'])->name('department.destroy');
        Route::delete('/configuration/groups/{id}', [ConfigurationController::class, 'destroyGroup'])->name('group.destroy');

    });

    Route::middleware(['can:full-access'])->group(function () {
        Route::resource('users', UserController::class)->except(['create', 'show']);
        Route::put('/users/{id}/toggle', [UserController::class, 'toggleStatus'])->name('users.toggleStatus');
        Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
        Route::get('/trusted-devices', [TrustedDeviceController::class, 'index'])->name('trusted-devices.index');
        Route::patch('/trusted-devices/{trustedDevice}/approve', [TrustedDeviceController::class, 'approve'])->name('trusted-devices.approve');
        Route::patch('/trusted-devices/{trustedDevice}/reject', [TrustedDeviceController::class, 'reject'])->name('trusted-devices.reject');
        Route::patch('/trusted-devices/{trustedDevice}/revoke', [TrustedDeviceController::class, 'revoke'])->name('trusted-devices.revoke');
    });

    // Product viewing (admin + inventory staff + sales staff)
    Route::middleware(['can:view-inventory'])->group(function () {
        Route::get('/products', [ProductController::class, 'index'])->middleware('can:view-products')->name('products.index');
        Route::get('/stock-allocation', [StockAllocationController::class, 'index'])->middleware('can:manage-stock-allocation')->name('stock-allocation.index');
        Route::get('/inventory-transactions', [InventoryTransactionController::class, 'index'])
            ->middleware('can:view-transaction-logs')
            ->name('inventory-transactions.index');
        Route::get('/inventory-transactions/sales/{salesTransaction}/order-slip', [InventoryTransactionController::class, 'salesOrderSlip'])
            ->middleware('can:view-transaction-logs')
            ->name('inventory-transactions.sales-order-slip');
        Route::get('/inventory-transactions/fully-booked', [FullyBookedOrderController::class, 'index'])
            ->middleware('can:view-fully-booked-orders')
            ->name('inventory-transactions.fully-booked.index');
        Route::get('/inventory-transactions/fully-booked/{fullyBookedOrder}/attachment', [FullyBookedOrderController::class, 'attachment'])
            ->middleware('can:view-fully-booked-orders')
            ->name('inventory-transactions.fully-booked.attachment');
        Route::patch('/inventory-transactions/fully-booked/{fullyBookedOrder}/review', [FullyBookedOrderController::class, 'review'])
            ->middleware('can:manage-fully-booked-orders')
            ->name('inventory-transactions.fully-booked.review');
        Route::patch('/inventory-transactions/fully-booked/{fullyBookedOrder}/reject', [FullyBookedOrderController::class, 'reject'])
            ->middleware('can:manage-fully-booked-orders')
            ->name('inventory-transactions.fully-booked.reject');
        Route::get('/inventory-transactions/fully-booked/{fullyBookedOrder}/export-worksheet', [FullyBookedOrderController::class, 'exportWorksheet'])
            ->middleware('can:view-fully-booked-orders')
            ->name('inventory-transactions.fully-booked.export-worksheet');
        Route::post('/inventory-transactions/fully-booked/{fullyBookedOrder}/pull-out', [FullyBookedOrderController::class, 'pullOut'])
            ->middleware('can:manage-fully-booked-orders')
            ->name('inventory-transactions.fully-booked.pull-out');
    });

    // Product creating/editing/deleting inventory (admin + inventory staff)
    Route::middleware(['can:manage-inventory'])->group(function () {
        Route::get('/event-inventory', [EventInventoryController::class, 'index'])->name('event-inventory.index');
        Route::get('/event-inventory/transactions', [EventInventoryController::class, 'transactions'])->name('event-inventory.transactions');
        Route::get('/event-inventory/{eventPullout}/sales/create', [EventInventoryController::class, 'createSale'])->name('event-inventory.sales.create');
        Route::post('/event-inventory/{eventPullout}/sales', [EventInventoryController::class, 'storeSale'])->name('event-inventory.sales.store');
        Route::get('/event-inventory/sales/{transaction}/attachments/{type}/{index}', [EventInventoryController::class, 'saleAttachment'])
            ->whereIn('type', ['order-slip', 'item-image', 'payment-proof', 'promotion-proof', 'image'])
            ->whereNumber('index')
            ->name('event-inventory.sales.attachment');
        Route::patch('/event-inventory/{eventPullout}/close', [EventInventoryController::class, 'close'])->name('event-inventory.close');
        Route::get('/products/national', [NationalInventoryController::class, 'index'])->name('national-inventory.index');
        Route::post('/products/national/import', [NationalInventoryController::class, 'import'])->name('national-inventory.import');
        Route::post('/products/national/import/confirm', [NationalInventoryController::class, 'confirmImport'])->name('national-inventory.import.confirm');
        Route::post('/products/national/import/cancel', [NationalInventoryController::class, 'cancelImport'])->name('national-inventory.import.cancel');
        Route::get('/products/national/export', [NationalInventoryController::class, 'export'])->name('national-inventory.export');
        Route::put('/products/national/{nationalProduct}', [NationalInventoryController::class, 'update'])->name('national-inventory.update');
        Route::patch('/products/national/{nationalProduct}/toggle', [NationalInventoryController::class, 'toggleStatus'])->name('national-inventory.toggle');
        Route::delete('/products/national/{nationalProduct}', [NationalInventoryController::class, 'destroy'])->name('national-inventory.destroy');
        Route::get('/inventory-transactions/national-pullout/create', [NationalPulloutController::class, 'create'])->name('national-pullouts.create');
        Route::post('/inventory-transactions/national-pullout', [NationalPulloutController::class, 'store'])->name('national-pullouts.store');
        Route::get('/inventory-transactions/national-pullout/worksheet', [NationalPulloutController::class, 'worksheet'])->name('national-pullouts.worksheet');
        Route::get('/inventory-transactions/national-pullout/worksheet/excel', [NationalPulloutController::class, 'excelWorksheet'])->name('national-pullouts.excel-worksheet');
        Route::post('/inventory-transactions/national-pullout/worksheet/excel/import', [NationalPulloutController::class, 'importExcelWorksheet'])->name('national-pullouts.import-excel-worksheet');
        Route::post('/inventory-transactions/national-pullout/worksheet/excel/export', [NationalPulloutController::class, 'exportExcelWorksheet'])->name('national-pullouts.export-excel-worksheet');
        Route::get('/inventory-transactions/national-pullout/{nationalPullout}/export', [NationalPulloutController::class, 'export'])->name('national-pullouts.export');
        Route::prefix('products')->name('products.')->group(function () {
            Route::post('/bulk-activate', [ProductController::class, 'bulkActivate'])->name('bulk-activate');
            Route::post('/bulk-deactivate', [ProductController::class, 'bulkDeactivate'])->name('bulk-deactivate');
            Route::post('/bulk-destroy', [ProductController::class, 'bulkDestroy'])->middleware('can:full-access')->name('bulk-destroy');
            Route::patch('/{id}/toggle', [ProductController::class, 'toggleStatus'])->name('toggle');
        });
        Route::resource('products', ProductController::class)->only(['update']);
        Route::delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('can:full-access')->name('products.destroy');
        Route::post('/inventory/add-stock', [ProductController::class, 'addStock'])->name('inventory.addStock');
        Route::get('/inventory-transactions/transfer/head-office-to-branch/create', [InventoryTransactionController::class, 'create'])
            ->defaults('type', 'stock_transfer')->defaults('direction', 'ho_to_branch')
            ->name('inventory-transactions.transfer.ho-to-branch.create');
        Route::get('/inventory-transactions/transfer/branch-to-head-office/create', [InventoryTransactionController::class, 'create'])
            ->defaults('type', 'stock_transfer')->defaults('direction', 'branch_to_ho')
            ->name('inventory-transactions.transfer.branch-to-ho.create');
        Route::get('/inventory-transactions/transfer/create/{type?}', [InventoryTransactionController::class, 'create'])->defaults('type', 'stock_transfer')->name('inventory-transactions.transfer.create');
        Route::get('/inventory-transactions/create', fn () => redirect()->route('inventory-transactions.transfer.create'))->name('inventory-transactions.create');
        Route::get('/inventory-transactions/restock/create', [InventoryTransactionController::class, 'create'])->defaults('type', 'restock')->name('inventory-transactions.restock.create');
        Route::post('/inventory-transactions', [InventoryTransactionController::class, 'store'])->name('inventory-transactions.store');
    });

    Route::post('/stock-allocation', [StockAllocationController::class, 'update'])
        ->middleware('can:manage-stock-allocation')
        ->name('stock-allocation.update');
    Route::post('/stock-allocation/export', [StockAllocationController::class, 'export'])
        ->middleware('can:manage-stock-allocation')
        ->name('stock-allocation.export');
    Route::post('/stock-allocation/import', [StockAllocationController::class, 'import'])
        ->middleware('can:manage-stock-allocation')
        ->name('stock-allocation.import');
    Route::post('/stock-allocation/import/confirm', [StockAllocationController::class, 'confirmImport'])
        ->middleware('can:manage-stock-allocation')
        ->name('stock-allocation.import.confirm');
    Route::post('/stock-allocation/import/cancel', [StockAllocationController::class, 'cancelImport'])
        ->middleware('can:manage-stock-allocation')
        ->name('stock-allocation.import.cancel');

    Route::get('/inventory-transactions/sponsor-workshop/create', [InventoryTransactionController::class, 'create'])
        ->middleware(['can:view-inventory', 'can:view-sponsor-workshop'])
        ->defaults('type', 'sponsor_workshop')
        ->name('inventory-transactions.sponsor.create');
    Route::get('/inventory-transactions/sponsor-workshop/worksheet', [InventoryTransactionController::class, 'downloadEventWorksheet'])
        ->middleware(['can:view-inventory', 'can:view-sponsor-workshop'])
        ->name('inventory-transactions.sponsor.worksheet');
    Route::post('/inventory-transactions/sponsor-workshop/worksheet/import', [InventoryTransactionController::class, 'importEventWorksheet'])
        ->middleware(['can:view-inventory', 'can:view-sponsor-workshop'])
        ->name('inventory-transactions.sponsor.worksheet.import');
    Route::post('/inventory-transactions/sponsor-workshop/worksheet/export', [InventoryTransactionController::class, 'exportEventItems'])
        ->middleware(['can:view-inventory', 'can:view-sponsor-workshop'])
        ->name('inventory-transactions.sponsor.worksheet.export');
    Route::post('/fully-booked-orders', [FullyBookedOrderController::class, 'store'])
        ->middleware(['can:view-inventory', 'can:request-fully-booked-orders'])
        ->name('fully-booked-orders.store');

    Route::middleware(['can:manage-branch-returns'])->group(function () {
        Route::get('/inventory-transactions/return/create', [InventoryTransactionController::class, 'create'])->defaults('type', 'return')->name('inventory-transactions.return.create');
        Route::get('/inventory-transactions/return/sales', [InventoryTransactionController::class, 'returnSalesLookup'])->name('inventory-transactions.return.sales');
        Route::post('/inventory-transactions/return', [InventoryTransactionController::class, 'store'])->name('inventory-transactions.return.store');
    });

    Route::get('/inventory-transactions/product-worksheet', [InventoryTransactionController::class, 'downloadProductWorksheet'])
        ->middleware('can:manage-branch-transfers')
        ->name('inventory-transactions.product-worksheet');
    Route::get('/inventory-transactions/items-workbook', [InventoryTransactionController::class, 'downloadInventoryItemsWorkbook'])
        ->middleware('can:view-inventory')
        ->name('inventory-transactions.items-workbook');
    Route::post('/inventory-transactions/items-workbook/import', [InventoryTransactionController::class, 'importInventoryItemsWorkbook'])
        ->middleware('can:view-inventory')
        ->name('inventory-transactions.items-workbook.import');
    Route::post('/inventory-transactions/items-workbook/export', [InventoryTransactionController::class, 'exportInventoryItemsWorkbook'])
        ->middleware('can:view-inventory')
        ->name('inventory-transactions.items-workbook.export');

    Route::post('/inventory-transactions/branch-transfer/{batch}/review', [InventoryTransactionController::class, 'reviewBranchTransfer'])
        ->middleware('can:review-branch-transfers')
        ->name('inventory-transactions.branch-transfer.review');

    // Hub Specific Routes (Protected securely via hub.access middleware)
    Route::middleware(['hub.access', 'can:access-sales'])->group(function () {
        Route::prefix('hub/{hub}')->name('hub.')->group(function () {
            Route::get('/products/export', [ProductController::class, 'export'])->middleware('can:manage-inventory')->name('products.export');
            Route::post('/products/import', [ProductController::class, 'importCsv'])->middleware('can:manage-inventory')->name('products.import');
            Route::get('/products/import-status', [ProductController::class, 'importStatus'])->middleware('can:manage-inventory')->name('products.import-status');
            Route::get('/report', [SalesReportController::class, 'report'])->middleware('can:view-sales-reports')->name('report');
            Route::get('/marketplace-orders', [SalesController::class, 'marketplaceOrders'])->name('marketplace-orders');
            Route::get('/tiktok-returns', [SalesReportController::class, 'tiktokReturns'])->middleware('can:view-sales-reports')->name('tiktok-returns');
            Route::get('/online-returns', [SalesReportController::class, 'onlineReturns'])->middleware('can:view-sales-reports')->name('online-returns');
            Route::get('/online-store-returns', [SalesReportController::class, 'onlineStoreReturns'])->middleware('can:view-sales-reports')->name('online-store-returns');
            Route::get('/wholesale-returns', [SalesReportController::class, 'wholesaleReturns'])->middleware('can:view-sales-reports')->name('wholesale-returns');
            Route::get('/walk-in-returns', [SalesReportController::class, 'walkInReturns'])->middleware('can:view-sales-reports')->name('walk-in-returns');
            Route::get('/marketplace-returns', [SalesReportController::class, 'marketplaceReturns'])->name('marketplace-returns');
            Route::get('/branch-returns', [SalesReportController::class, 'branchReturns'])->name('branch-returns');
            Route::get('/fully-booked-returns', [SalesReportController::class, 'fullyBookedReturns'])->middleware('can:view-sales-reports')->name('fully-booked-returns');
            Route::get('/fully-booked-rejected', [FullyBookedOrderController::class, 'rejected'])->name('fully-booked-rejected');
            Route::get('/report/replacements/{replacement}/attachments/{type}/{index}', [SalesReportController::class, 'replacementAttachment'])
                ->whereIn('type', ['payment-proof', 'replacement-slip'])
                ->whereNumber('index')
                ->middleware('can:view-sales-reports')
                ->name('report.replacement-attachment');
            Route::get('/report/wholesale/{transaction}/payment-proof', [SalesReportController::class, 'wholesalePaymentAttachment'])
                ->middleware('can:view-sales-reports')
                ->name('report.wholesale.payment-attachment');
            Route::get('/report/sales/{transaction}/attachments/{type}/{index}', [SalesReportController::class, 'salesAttachment'])
                ->whereIn('type', ['payment-proof', 'quotation-proof', 'walkin-payment-proof'])
                ->whereNumber('index')
                ->middleware('can:view-sales-reports')
                ->name('report.sales-attachment');
            Route::get('/report/payment-records/{paymentRecord}/attachments/{index}', [SalesReportController::class, 'paymentRecordAttachment'])
                ->whereNumber('index')
                ->middleware('can:view-sales-reports')
                ->name('report.payment-record-attachment');
            Route::patch('/report/tiktok/{transaction}', [SalesReportController::class, 'updateTikTokFields'])->middleware('can:view-sales-reports')->name('report.tiktok.update');
            Route::patch('/report/tiktok/{transaction}/returns/{item}', [SalesReportController::class, 'updateTikTokReturn'])->middleware('can:view-sales-reports')->name('report.tiktok.return.update');
            Route::post('/report/tiktok/{transaction}/replacements/{item}', [SalesReportController::class, 'replaceWholesaleItem'])->middleware('can:manage-sales-status')->name('report.tiktok.replacement.store');
            Route::post('/report/online/{transaction}/replacements/{item}', [SalesReportController::class, 'replaceWholesaleItem'])->middleware('can:manage-sales-status')->name('report.online.replacement.store');
            Route::post('/report/online/{transaction}/refund', [SalesReportController::class, 'refundOnlineOrder'])->middleware('can:manage-sales-status')->name('report.online.refund');
            Route::post('/report/walk-in/{transaction}/replacements/{item}', [SalesReportController::class, 'replaceWholesaleItem'])->middleware('can:request-walk-in-replacements')->name('report.walk-in.replacement.store');
            Route::post('/report/walk-in/{transaction}/refund', [SalesReportController::class, 'refundWalkInOrder'])->middleware('can:manage-sales-status')->name('report.walk-in.refund');
            Route::post('/report/walk-in/{transaction}/replacement-payment', [SalesReportController::class, 'recordWalkInReplacementPayment'])->middleware('can:manage-sales-status')->name('report.walk-in.replacement-payment.store');
            Route::post('/report/wholesale/{transaction}/items/{item}/replace', [SalesReportController::class, 'replaceWholesaleItem'])->middleware('can:manage-sales-status')->name('report.wholesale.replace');
            Route::post('/report/wholesale/{transaction}/refund', [SalesReportController::class, 'refundWholesaleOrder'])->middleware('can:manage-sales-status')->name('report.wholesale.refund');
            Route::get('/wholesale-report', [SalesReportController::class, 'wholesaleReport'])->middleware('can:view-wholesale-reports')->name('wholesale.report');
        });

        Route::get('/hub/{id}/dashboard', [DashboardController::class, 'dashboard'])->name('hub.dashboard');
        Route::get('/hub/{hubId}/products/search-ajax', [ProductController::class, 'searchAjax'])->name('hub.products.search.ajax');
        Route::get('/hub/{hubId}/pending-sales', [SalesController::class, 'pendingSalesIndex'])->name('hub.sales.pending');

        Route::get('/products/create/{hub_id}', [ProductController::class, 'create'])
            ->middleware('can:manage-inventory')
            ->name('products.create.hub');
        Route::post('/products/{hub_id}/store', [ProductController::class, 'store'])->middleware('can:manage-inventory')->name('products.store.hub');
    });

    Route::middleware(['can:view-rejected-sales'])->group(function () {
        Route::get('/my-rejected-sales', [SalesController::class, 'rejectedSalesIndex'])->name('sales.rejected');
        Route::get('/my-rejected-sales/{id}/order-slip', [SalesController::class, 'rejectedOrderSlip'])->name('sales.rejected-order-slip');
    });

    Route::middleware(['can:record-channel-sales'])->group(function () {
        Route::post('/inventory/record-sale', [SalesController::class, 'storeMultiChannelSale'])->name('sales.record');
        Route::post('/sales', [SalesController::class, 'store'])->name('sales.store');
        Route::post('/multichannel-sales/store', [SalesController::class, 'storeMultiChannelSale'])->name('sales.storeMultiChannelSale');
        Route::post('/multichannel-sales/store-alt', [SalesController::class, 'storeMultiChannelSale'])->name('multichannel.sales.store');
        Route::get('/hub/{hubId}/sales/customers', [SalesController::class, 'customerLookup'])->name('hub.sales.customers');
    });

    Route::middleware(['can:verify-inventory'])->group(function () {
        Route::get('/pending-sales', [SalesController::class, 'pendingSalesIndex'])->name('sales.pending');
        Route::get('/pending-sales/{id}/order-slip', [SalesController::class, 'orderSlip'])->name('sales.order-slip');
        Route::get('/pending-sales/{id}/attachments/{type}/{index}', [SalesController::class, 'pendingAttachment'])
            ->whereIn('type', ['payment-proof', 'quotation-proof', 'walkin-payment-proof'])
            ->whereNumber('index')
            ->name('sales.pending-attachment');
        Route::get('/pending-sales/{hub}/replacements/{replacement}/attachments/{type}/{index}', [SalesReportController::class, 'replacementAttachment'])
            ->whereIn('type', ['payment-proof', 'replacement-slip'])
            ->whereNumber('index')
            ->name('sales.pending-replacement-attachment');
        Route::post('/pending-sales/{id}/confirm', [SalesController::class, 'confirmPendingSale'])->name('sales.confirmPending');
        Route::post('/pending-sales/{id}/reject', [SalesController::class, 'rejectPendingSale'])->name('sales.rejectPending');
        Route::post('/wholesale-replacements/{replacement}/approve', [SalesReportController::class, 'approveWholesaleReplacement'])->name('wholesale-replacements.approve');
        Route::post('/wholesale-replacements/{replacement}/reject', [SalesReportController::class, 'rejectWholesaleReplacement'])->name('wholesale-replacements.reject');
    });

    Route::middleware(['can:manage-sales-status'])->group(function () {
        Route::patch('/sales/{id}/status', [SalesController::class, 'updateStatus'])->name('sales.status.update');
    });

    Route::get('/staff-logs', [StaffActivityLogController::class, 'index'])
        ->middleware('can:view-staff-logs')
        ->name('staff-logs.index');
    Route::get('/staff-logs/{staffLog}', [StaffActivityLogController::class, 'show'])
        ->middleware('can:view-staff-logs')
        ->name('staff-logs.show');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

});
