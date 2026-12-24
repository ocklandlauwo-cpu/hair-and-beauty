<?php

use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AskedProductController;
use App\Http\Controllers\Api\V1\ChartController;
use App\Http\Controllers\Api\V1\Fleet\AssignmentController;
use App\Http\Controllers\Api\V1\Rent\RentalAgreementController;
use App\Http\Controllers\Api\V1\Rent\RentalContractController;
use App\Http\Controllers\Api\V1\Rent\RentPaymentController;
use App\Http\Controllers\Api\V1\Rent\RentReconciliationController;
use App\Http\Controllers\Api\V1\Rent\RentSuspensionController;
use App\Http\Controllers\Api\V1\Fleet\DriverController;
use App\Http\Controllers\Api\V1\Fleet\DriverPortalPinController;
use App\Http\Controllers\Api\V1\Fleet\FleetDocumentController;
use App\Http\Controllers\Api\V1\Fleet\FleetReminderController;
use App\Http\Controllers\Api\V1\Fleet\GuarantorController;
use App\Http\Controllers\Api\V1\Fleet\VehicleController;
use App\Http\Controllers\Api\V1\Fleet\VehicleDashboardController;
use App\Http\Controllers\Api\V1\Fleet\VehicleExpenseController;
use App\Http\Controllers\Api\V1\Fleet\VehicleIncidentController;
use App\Http\Controllers\Api\V1\Fleet\VehicleReportController;
use App\Http\Controllers\Api\V1\Fleet\VehicleStatusController;
use App\Http\Controllers\Api\V1\Fleet\VehicleTypeController;
use App\Http\Controllers\Api\V1\Auth\EndImpersonationController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\TwoFactorController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\BankController;
use App\Http\Controllers\Api\V1\BatchController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\SmsController;
use App\Http\Controllers\Api\V1\CancelDistributionController;
use App\Http\Controllers\Api\V1\ConfirmDistributionController;
use App\Http\Controllers\Api\V1\RevertDistributionController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DistributionController;
use App\Http\Controllers\Api\V1\DriverPortalController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\IncrementAskedProductController;
use App\Http\Controllers\Api\V1\FastestProductsController;
use App\Http\Controllers\Api\V1\ProductSaleRateController;
use App\Http\Controllers\Api\V1\BusinessSettingsController;
use App\Http\Controllers\Api\V1\BusinessSubscriptionController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\NewsController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PnlController;
use App\Http\Controllers\Api\V1\Platform\BusinessController;
use App\Http\Controllers\Api\V1\Platform\BusinessLocationController;
use App\Http\Controllers\Api\V1\Platform\BusinessLogoController;
use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use App\Http\Controllers\Api\V1\Platform\PlanController;
use App\Http\Controllers\Api\V1\Platform\RevenueController;
use App\Http\Controllers\Api\V1\Platform\SubscriptionEntryController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProviderController;
use App\Http\Controllers\Api\V1\PublicBusinessController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\PurchaseCorrectionController;
use App\Http\Controllers\Api\V1\ReconciliationController;
use App\Http\Controllers\Api\V1\VerifyReconciliationController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RevertSaleController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\SaloonSaleController;
use App\Http\Controllers\Api\V1\SaloonServiceController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\ProductMigrationController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\MachineReadingController;
use App\Http\Controllers\Api\V1\WastageController;
use App\Http\Controllers\Api\V1\CustomerOrderController;
use App\Http\Controllers\Api\V1\ClientPriceController;
use App\Http\Controllers\Api\V1\EmployeePerformanceController;
use App\Http\Controllers\Api\V1\MaterialUseController;
use App\Http\Controllers\Api\V1\ServiceController;
use App\Http\Controllers\Api\V1\SaloonToolController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\StockController;
use App\Http\Controllers\Api\V1\TopClientsController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('v1.')->group(function () {
    Route::get('/ping', fn () => response()->json(['status' => 'ok']))->name('ping');

    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('/login', LoginController::class)
            ->middleware('throttle:5,1')
            ->name('login');
        // Two-step login, second step: the challenge from /login plus an app or recovery code.
        Route::post('/two-factor/challenge', [TwoFactorController::class, 'challenge'])
            ->middleware('throttle:5,1,two-factor')
            ->name('two-factor.challenge');
        Route::middleware('auth:sanctum')->group(function () {
            Route::post('/logout', LogoutController::class)->name('logout');
            Route::get('/me', MeController::class)->name('me');
            // Two-step login settings of the signed-in user (any business state, and super admins).
            Route::get('/two-factor', [TwoFactorController::class, 'status'])->name('two-factor.status');
            Route::post('/two-factor/setup', [TwoFactorController::class, 'setup'])->middleware('throttle:10,1')->name('two-factor.setup');
            Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('two-factor.confirm');
            Route::post('/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware('throttle:10,1')->name('two-factor.recovery-codes');
            Route::delete('/two-factor', [TwoFactorController::class, 'disable'])->middleware('throttle:10,1')->name('two-factor.disable');
            // Outside business-access so an impersonation can always be ended, even on a read-only or inactive business.
            Route::post('/impersonation/end', EndImpersonationController::class)->name('impersonation.end');
        });
    });

    // Branded login page (Project 4): a business's name and logo by slug. No auth, no business context.
    Route::get('/public/businesses/{slug}', PublicBusinessController::class)
        ->middleware('throttle:30,1')
        ->name('public.businesses.show');

    // Driver portal (Vehicle V7): its own token (DriverPortalAuth), never a staff session.
    Route::prefix('driver-portal')->name('driver-portal.')->group(function () {
        Route::post('/login', [DriverPortalController::class, 'login'])->name('login');
        Route::middleware('driver-portal')->group(function () {
            Route::post('/logout', [DriverPortalController::class, 'logout'])->name('logout');
            Route::get('/me', [DriverPortalController::class, 'me'])->name('me');
            Route::get('/overview', [DriverPortalController::class, 'overview'])->name('overview');
            Route::get('/agreements/{agreement}/schedule', [DriverPortalController::class, 'schedule'])->whereNumber('agreement')->name('schedule');
            Route::get('/payments', [DriverPortalController::class, 'payments'])->name('payments');
            Route::get('/payments/{payment}/receipt', [DriverPortalController::class, 'receipt'])->whereNumber('payment')->name('receipt');
            Route::get('/requests', [DriverPortalController::class, 'requests'])->name('requests');
            Route::post('/suspensions', [DriverPortalController::class, 'storeSuspension'])->middleware('throttle:10,1')->name('suspensions.store');
            Route::post('/incidents', [DriverPortalController::class, 'storeIncident'])->middleware('throttle:10,1')->name('incidents.store');
        });
    });

    Route::middleware(['auth:sanctum', 'super-admin'])->prefix('platform')->name('platform.')->group(function () {
        Route::get('/businesses', [BusinessController::class, 'index'])->name('businesses.index');
        Route::post('/businesses', [BusinessController::class, 'store'])->name('businesses.store');
        Route::get('/businesses/{business}', [BusinessController::class, 'show'])->whereNumber('business')->name('businesses.show');
        Route::put('/businesses/{business}', [BusinessController::class, 'update'])->whereNumber('business')->name('businesses.update');
        Route::patch('/businesses/{business}/active', [BusinessController::class, 'setActive'])->whereNumber('business')->name('businesses.active');
        Route::patch('/businesses/{business}/plan', [BusinessController::class, 'setPlan'])->whereNumber('business')->name('businesses.plan');
        Route::patch('/businesses/{business}/modules', [BusinessController::class, 'setModules'])->whereNumber('business')->name('businesses.modules');
        Route::post('/businesses/{business}/logo', [BusinessLogoController::class, 'store'])->whereNumber('business')->name('businesses.logo.store');
        Route::delete('/businesses/{business}/logo', [BusinessLogoController::class, 'destroy'])->whereNumber('business')->name('businesses.logo.destroy');
        Route::post('/businesses/{business}/locations', [BusinessLocationController::class, 'store'])->whereNumber('business')->name('businesses.locations.store');
        Route::patch('/businesses/{business}/locations/{location}', [BusinessLocationController::class, 'update'])->whereNumber(['business', 'location'])->name('businesses.locations.update');
        Route::post('/businesses/{business}/impersonate', [ImpersonationController::class, 'store'])->whereNumber('business')->name('businesses.impersonate');
        Route::post('/businesses/{business}/entries', [SubscriptionEntryController::class, 'store'])->whereNumber('business')->name('businesses.entries.store');
        Route::post('/entries/{entry}/void', [SubscriptionEntryController::class, 'void'])->whereNumber('entry')->name('entries.void');
        Route::get('/plans', [PlanController::class, 'index'])->name('plans.index');
        Route::put('/plans/{plan}', [PlanController::class, 'update'])->whereNumber('plan')->name('plans.update');
        Route::get('/revenue', RevenueController::class)->name('revenue');
    });

    Route::middleware(['auth:sanctum', 'business-access'])->group(function () {
        // Shared by every business type (no business-type check).
        // Business settings, logo and subscription view
        Route::get('/business/subscription', [BusinessSubscriptionController::class, 'show'])->name('business.subscription');
        Route::put('/business/settings', [BusinessSettingsController::class, 'update'])->name('business.settings.update');
        Route::post('/business/logo', [BusinessSettingsController::class, 'storeLogo'])->name('business.logo.store');
        Route::delete('/business/logo', [BusinessSettingsController::class, 'destroyLogo'])->name('business.logo.destroy');

        // User Management
        Route::apiResource('/users', UserController::class)->only(['index', 'store', 'update']);

        // Roles (Project 4): writes need roles.manage; the reads also serve users.manage holders
        Route::get('/permissions', [RoleController::class, 'permissions'])->name('permissions.index');
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

        // SMS left this month: retail dashboard.business or vehicle rent.view (checked in the controller)
        Route::get('/sms/usage', [SmsController::class, 'usage'])->name('sms.usage');

        // Payment methods (Project 4): any business user lists the active ones; ?all=1 and writes need settings.manage
        Route::get('/payment-methods', [PaymentMethodController::class, 'index'])->name('payment-methods.index');
        Route::post('/payment-methods', [PaymentMethodController::class, 'store'])->name('payment-methods.store');
        Route::put('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->whereNumber('paymentMethod')->name('payment-methods.update');

        // Retail (hair & beauty distribution) only.
        // The retail engine: retail and stationery businesses.
        Route::middleware('business-type:retail,stationery')->group(function () {
            // Catalogue
            Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
            Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
            Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
            // Product migration: existing products with their current stock (preview with dry_run; checked in the controller).
            Route::post('/products/migrate', ProductMigrationController::class)->name('products.migrate');
            Route::apiResource('/products', ProductController::class);
            Route::get('/products/{product}/batches', [BatchController::class, 'index'])->name('products.batches.index');
            Route::post('/products/{product}/batches', [BatchController::class, 'store'])->name('products.batches.store');

            // Plan features and business modules gate routes below (feature:{key} / module:{key});
            // where a route has both, the module gate comes first.

            // Asked Products
            Route::middleware('feature:asked_products')->group(function () {
                Route::apiResource('/asked-products', AskedProductController::class)->only(['index', 'destroy']);
                Route::post('/asked-products/{askedProduct}/increment', IncrementAskedProductController::class)->name('asked-products.increment');
            });

            // Purchasing & Inventory
            Route::get('/locations', [LocationController::class, 'index'])->name('locations.index');
            Route::post('/locations', [LocationController::class, 'store'])->name('locations.store');
            Route::patch('/locations/{location}', [LocationController::class, 'update'])->name('locations.update');
            // Suppliers (the purchase form's list; writes need suppliers.manage, checked in the controller)
            Route::apiResource('/suppliers', SupplierController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::get('/purchases/forecast', [PurchaseController::class, 'forecast'])->middleware('feature:purchase_forecast')->name('purchases.forecast');
            Route::apiResource('/purchases', PurchaseController::class)->only(['index', 'show']);
            // Purchase corrections (admin only; within 30 days of the purchase date)
            Route::patch('/purchases/{purchase}/items/{item}', [PurchaseCorrectionController::class, 'update'])->whereNumber(['purchase', 'item'])->name('purchases.items.update');
            Route::delete('/purchases/{purchase}/items/{item}', [PurchaseCorrectionController::class, 'destroyItem'])->whereNumber(['purchase', 'item'])->name('purchases.items.destroy');
            Route::delete('/purchases/{purchase}', [PurchaseCorrectionController::class, 'destroy'])->whereNumber('purchase')->name('purchases.destroy');
            Route::get('/purchases/{purchase}/adjustments', [PurchaseCorrectionController::class, 'adjustments'])->whereNumber('purchase')->name('purchases.adjustments');
            Route::get('/purchases/{purchase}/items/{item}/availability', [PurchaseCorrectionController::class, 'availability'])->whereNumber(['purchase', 'item'])->name('purchases.items.availability');
            Route::get('/stock', [StockController::class, 'index'])->name('stock.index');
            Route::get('/stock/movements', [StockController::class, 'movements'])->name('stock.movements');
            Route::get('/stock/movements/history', [StockController::class, 'movementsHistory'])->name('stock.movements.history');
            Route::get('/stock/alerts/expiry', [StockController::class, 'expiry'])->middleware('module:expiry_tracking')->name('stock.expiry');
            Route::get('/stock/alerts/low', [StockController::class, 'low'])->name('stock.low');
            // Slow products is used only by the AI reports page.
            Route::get('/stock/alerts/slow', [StockController::class, 'slow'])->middleware('feature:ai_reports')->name('stock.slow');
            Route::get('/ai-reports/top-clients', TopClientsController::class)->middleware(['module:customers', 'feature:ai_reports'])->name('ai-reports.top-clients');
            Route::get('/ai-reports/fastest-products', FastestProductsController::class)->middleware('feature:ai_reports')->name('ai-reports.fastest-products');

            // Distribution (POST /distributions is in the no-dups group; a shop source also needs branch_transfers, checked in the controller)
            Route::middleware('module:distribution')->group(function () {
                Route::get('/distributions/suggested-movements', [DistributionController::class, 'suggestedMovements'])->middleware('feature:branch_transfers')->name('distributions.suggested-movements');
                Route::get('/distributions/pending', [DistributionController::class, 'pending'])->name('distributions.pending');
                Route::apiResource('/distributions', DistributionController::class)->only(['index', 'show']);
                Route::post('/distributions/{distribution}/confirm', ConfirmDistributionController::class)->name('distributions.confirm');
                Route::post('/distributions/{distribution}/revert', RevertDistributionController::class)->name('distributions.revert');
                Route::post('/distributions/{distribution}/cancel', CancelDistributionController::class)->name('distributions.cancel');
            });

            // POS (client_id on POST /sales needs the customers module: checked in StoreSaleRequest)
            Route::apiResource('/clients', ClientController::class)->only(['index', 'store', 'update', 'destroy'])->middleware('module:customers');
            // SMS (Beem): history for administrators; sending to customers needs sms.send (usage is shared, above)
            Route::get('/sms/messages', [SmsController::class, 'messages'])->name('sms.messages');
            Route::post('/sms/customers', [SmsController::class, 'sendToCustomers'])->middleware('module:customers')->name('sms.customers');
            Route::get('/sales/analysis', [SaleController::class, 'analysis'])->name('sales.analysis');
            Route::apiResource('/sales', SaleController::class)->only(['index', 'show']);
            Route::post('/sales/{sale}/revert', RevertSaleController::class)->name('sales.revert');

            // Saloon Center
            Route::apiResource('/providers', ProviderController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::middleware('module:saloon_center')->group(function () {
                Route::apiResource('/saloon-services', SaloonServiceController::class)->only(['index', 'store', 'update', 'destroy']);
                Route::get('/saloon-sales', [SaloonSaleController::class, 'index'])->name('saloon-sales.index');
                Route::get('/saloon-tools', [SaloonToolController::class, 'index'])->name('saloon-tools.index');
            });

            // Reconciliation
            Route::apiResource('/reconciliations', ReconciliationController::class)->only(['index']);
            Route::post('/reconciliations/{reconciliation}/verify', VerifyReconciliationController::class)->name('reconciliations.verify');

            // Expenses
            Route::apiResource('/expenses', ExpenseController::class)->only(['index', 'show']);

            // Duplicate-protected create routes (10-second idempotency window)
            Route::middleware('no-dups')->group(function () {
                Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
                Route::post('/purchases/{purchase}/items', [PurchaseCorrectionController::class, 'store'])->whereNumber('purchase')->name('purchases.items.store');
                Route::post('/stock/adjust', [StockController::class, 'adjust'])->name('stock.adjust');
                Route::post('/distributions', [DistributionController::class, 'store'])->middleware('module:distribution')->name('distributions.store');
                Route::post('/sales', [SaleController::class, 'store'])->name('sales.store');
                Route::post('/reconciliations', [ReconciliationController::class, 'store'])->name('reconciliations.store');
                Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
                Route::post('/asked-products', [AskedProductController::class, 'store'])->middleware('feature:asked_products')->name('asked-products.store');
                Route::post('/saloon-sales', [SaloonSaleController::class, 'store'])->middleware('module:saloon_center')->name('saloon-sales.store');
                Route::post('/saloon-tools', [SaloonToolController::class, 'store'])->middleware('module:saloon_center')->name('saloon-tools.store');
                Route::post('/bank-deposits', [BankController::class, 'storeDeposit'])->middleware('feature:bank_cash')->name('bank-deposits.store');
                Route::post('/bank-withdrawals', [BankController::class, 'storeWithdrawal'])->middleware('feature:bank_cash')->name('bank-withdrawals.store');
                Route::post('/bank-manual-deposits', [BankController::class, 'storeManualDeposit'])->middleware('feature:bank_cash')->name('bank-manual-deposits.store');
            });

            // News / Announcements
            Route::apiResource('/news', NewsController::class);

            // Attendance
            Route::middleware(['module:attendance', 'feature:attendance'])->group(function () {
                Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
                Route::post('/attendance', [AttendanceController::class, 'store'])->name('attendance.store');
            });

            // Reports (sales records stay on every plan; PDF downloads need excel_pdf_reports)
            Route::get('/reports/pnl', [PnlController::class, 'index'])->name('reports.pnl');
            Route::get('/reports/sales', [BankController::class, 'salesReport'])->name('reports.sales');
            Route::get('/reports/product-sale-rate', ProductSaleRateController::class)->name('reports.product-sale-rate');
            Route::get('/reports/weekly', [ReportController::class, 'weekly'])->middleware('feature:excel_pdf_reports')->name('reports.weekly');

            // Bank
            Route::get('/bank/summary', [BankController::class, 'summary'])->middleware('feature:bank_cash')->name('bank.summary');
            Route::get('/bank/transactions', [BankController::class, 'transactions'])->middleware('feature:bank_cash')->name('bank.transactions');
            Route::delete('/bank-deposits/{bankDeposit}', [BankController::class, 'destroyDeposit'])->middleware('feature:bank_cash')->name('bank-deposits.destroy');
            Route::get('/reports/monthly', [ReportController::class, 'monthly'])->middleware('feature:excel_pdf_reports')->name('reports.monthly');

            // Charts (Graphical View)
            Route::middleware('feature:branch_comparison')->group(function () {
                Route::get('/charts/sales-by-location',  [ChartController::class, 'salesByLocation'])->name('charts.sales');
                Route::get('/charts/profit-by-location', [ChartController::class, 'profitByLocation'])->name('charts.profit');
                Route::get('/charts/purchases-by-month', [ChartController::class, 'purchasesByMonth'])->name('charts.purchases');
            });

            // Dashboard (the "All shops" view needs consolidated_dashboard: checked in the controller)
            Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        });

        // Stationery only: services, their material recipes and the activities switched on.
        Route::middleware('business-type:stationery')->group(function () {
            Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
            Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
            Route::get('/services/activities', [ServiceController::class, 'activities'])->name('services.activities');
            Route::put('/services/activities', [ServiceController::class, 'updateActivities'])->name('services.activities.update');
            Route::put('/services/{service}', [ServiceController::class, 'update'])->whereNumber('service')->name('services.update');
            Route::get('/reports/material-use', MaterialUseController::class)->name('reports.material-use');
            // Phase 2: equipment register (equipment.manage, checked in the controller).
            Route::get('/assets', [AssetController::class, 'index'])->name('assets.index');
            Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
            Route::get('/assets/{asset}', [AssetController::class, 'show'])->whereNumber('asset')->name('assets.show');
            Route::put('/assets/{asset}', [AssetController::class, 'update'])->whereNumber('asset')->name('assets.update');
            Route::post('/assets/{asset}/maintenance', [AssetController::class, 'storeMaintenance'])->whereNumber('asset')->name('assets.maintenance.store');
            Route::get('/reports/depreciation', [AssetController::class, 'depreciation'])->name('reports.depreciation');
            // Phase 2: machine counter readings (counters.record / counters.review, checked in the controller).
            Route::get('/machine-readings', [MachineReadingController::class, 'index'])->name('machine-readings.index');
            Route::post('/machine-readings', [MachineReadingController::class, 'store'])->name('machine-readings.store');
            Route::put('/machine-readings/tolerance', [MachineReadingController::class, 'updateTolerance'])->name('machine-readings.tolerance');
            Route::post('/machine-readings/{reading}/review', [MachineReadingController::class, 'review'])->whereNumber('reading')->name('machine-readings.review');
            Route::get('/machine-readings/{reading}/edits', [MachineReadingController::class, 'edits'])->whereNumber('reading')->name('machine-readings.edits');
            Route::get('/reports/counters', [MachineReadingController::class, 'report'])->name('reports.counters');
            // Phase 2: wastage (wastage.record / wastage.approve, checked in the controller).
            Route::get('/wastage', [WastageController::class, 'index'])->name('wastage.index');
            Route::post('/wastage', [WastageController::class, 'store'])->name('wastage.store');
            Route::post('/wastage/{entry}/approve', [WastageController::class, 'approve'])->whereNumber('entry')->name('wastage.approve');
            Route::post('/wastage/{entry}/reject', [WastageController::class, 'reject'])->whereNumber('entry')->name('wastage.reject');
            Route::post('/wastage/{entry}/reverse', [WastageController::class, 'reverse'])->whereNumber('entry')->name('wastage.reverse');
            Route::get('/reports/wastage', [WastageController::class, 'report'])->name('reports.wastage');
            // Phase 3: employee performance (owner only: reports.sales, checked in the controller).
            Route::get('/reports/performance', EmployeePerformanceController::class)->name('reports.performance');
            // Phase 2: customer orders and debt (orders.manage / orders.cancel, checked in the controller; needs Customers).
            Route::middleware('module:customers')->group(function () {
                Route::get('/orders', [CustomerOrderController::class, 'index'])->name('orders.index');
                Route::post('/orders', [CustomerOrderController::class, 'store'])->name('orders.store');
                Route::get('/orders/{order}', [CustomerOrderController::class, 'show'])->whereNumber('order')->name('orders.show');
                Route::put('/orders/{order}', [CustomerOrderController::class, 'update'])->whereNumber('order')->name('orders.update');
                foreach (['confirm', 'start', 'complete', 'deliver', 'cancel'] as $step) {
                    Route::post("/orders/{order}/{$step}", [CustomerOrderController::class, $step])->whereNumber('order')->name("orders.{$step}");
                }
                Route::post('/orders/{order}/payments', [CustomerOrderController::class, 'pay'])->whereNumber('order')->name('orders.payments.store');
                Route::post('/orders/{order}/remind', [CustomerOrderController::class, 'remind'])->whereNumber('order')->name('orders.remind');
                Route::post('/orders/{order}/payments/{payment}/void', [CustomerOrderController::class, 'voidPayment'])->whereNumber(['order', 'payment'])->name('orders.payments.void');
                Route::get('/reports/orders', [CustomerOrderController::class, 'report'])->name('reports.orders');
                // P2-5: a client's agreed prices (services.manage / products.set_prices, checked in the controller).
                Route::get('/clients/{client}/prices', [ClientPriceController::class, 'index'])->whereNumber('client')->name('clients.prices.index');
                Route::post('/clients/{client}/prices', [ClientPriceController::class, 'store'])->whereNumber('client')->name('clients.prices.store');
                Route::delete('/clients/{client}/prices/{price}', [ClientPriceController::class, 'destroy'])->whereNumber(['client', 'price'])->name('clients.prices.destroy');
            });
        });

        // Vehicle (fleet) only: filled by the fleet routes (Vehicle V1 Tasks 6-9).
        Route::middleware('business-type:vehicle')->group(function () {
            // Vehicle types and vehicles: reads need fleet.view, writes fleet.manage.
            Route::get('/vehicle-types', [VehicleTypeController::class, 'index'])->middleware('permission:fleet.view')->name('vehicle-types.index');
            Route::put('/vehicle-types/{vehicleType}', [VehicleTypeController::class, 'update'])->whereNumber('vehicleType')->middleware('permission:fleet.manage')->name('vehicle-types.update');
            Route::delete('/vehicle-types/{vehicleType}', [VehicleTypeController::class, 'destroy'])->whereNumber('vehicleType')->middleware('permission:fleet.manage')->name('vehicle-types.destroy');

            Route::get('/vehicles', [VehicleController::class, 'index'])->middleware('permission:fleet.view')->name('vehicles.index');
            Route::get('/vehicles/summary', [VehicleController::class, 'summary'])->middleware('permission:fleet.view')->name('vehicles.summary');
            Route::get('/vehicles/{vehicle}', [VehicleController::class, 'show'])->whereNumber('vehicle')->middleware('permission:fleet.view')->name('vehicles.show');
            Route::put('/vehicles/{vehicle}', [VehicleController::class, 'update'])->whereNumber('vehicle')->middleware('permission:fleet.manage')->name('vehicles.update');
            Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->whereNumber('vehicle')->middleware('permission:fleet.manage')->name('vehicles.destroy');

            // Drivers and guarantors: reads need fleet.view, writes drivers.manage.
            Route::get('/drivers', [DriverController::class, 'index'])->middleware('permission:fleet.view')->name('drivers.index');
            Route::get('/drivers/{driver}', [DriverController::class, 'show'])->whereNumber('driver')->middleware('permission:fleet.view')->name('drivers.show');
            Route::put('/drivers/{driver}', [DriverController::class, 'update'])->whereNumber('driver')->middleware('permission:drivers.manage')->name('drivers.update');
            Route::delete('/drivers/{driver}', [DriverController::class, 'destroy'])->whereNumber('driver')->middleware('permission:drivers.manage')->name('drivers.destroy');
            Route::post('/drivers/{driver}/portal-pin', [DriverPortalPinController::class, 'store'])->whereNumber('driver')->middleware('permission:drivers.manage')->name('drivers.portal-pin.store');
            Route::delete('/drivers/{driver}/portal-pin', [DriverPortalPinController::class, 'destroy'])->whereNumber('driver')->middleware('permission:drivers.manage')->name('drivers.portal-pin.destroy');
            Route::put('/guarantors/{guarantor}', [GuarantorController::class, 'update'])->whereNumber('guarantor')->middleware('permission:drivers.manage')->name('guarantors.update');
            Route::delete('/guarantors/{guarantor}', [GuarantorController::class, 'destroy'])->whereNumber('guarantor')->middleware('permission:drivers.manage')->name('guarantors.destroy');

            Route::middleware('no-dups')->group(function () {
                Route::post('/drivers', [DriverController::class, 'store'])->middleware('permission:drivers.manage')->name('drivers.store');
                Route::post('/drivers/{driver}/guarantors', [GuarantorController::class, 'store'])->whereNumber('driver')->middleware('permission:drivers.manage')->name('guarantors.store');
                Route::post('/vehicle-types', [VehicleTypeController::class, 'store'])->middleware('permission:fleet.manage')->name('vehicle-types.store');
                Route::post('/vehicles', [VehicleController::class, 'store'])->middleware('permission:fleet.manage')->name('vehicles.store');
                Route::post('/assignments', [AssignmentController::class, 'store'])->middleware('permission:assignments.manage')->name('assignments.store');
                Route::post('/vehicle-expenses', [VehicleExpenseController::class, 'store'])->middleware('permission:fleet.expenses')->name('vehicle-expenses.store');
                Route::post('/vehicle-incidents', [VehicleIncidentController::class, 'store'])->middleware('permission:fleet.incidents')->name('vehicle-incidents.store');
                Route::post('/fleet-reminders', [FleetReminderController::class, 'store'])->middleware('permission:fleet.manage')->name('fleet-reminders.store');
                Route::post('/rental-agreements', [RentalAgreementController::class, 'store'])->middleware('permission:rent.manage')->name('rental-agreements.store');
                Route::post('/rental-agreements/{agreement}/terms', [RentalAgreementController::class, 'storeTerm'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rental-agreements.terms.store');
                Route::post('/rental-agreements/{agreement}/corrections', [RentalAgreementController::class, 'correct'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rental-agreements.corrections.store');
                Route::post('/rent-payments', [RentPaymentController::class, 'store'])->middleware('permission:payments.record')->name('rent-payments.store');
                Route::post('/rent-payments/{payment}/approve', [RentPaymentController::class, 'approve'])->whereNumber('payment')->middleware('permission:payments.approve')->name('rent-payments.approve');
                Route::post('/rent-payments/{payment}/sms', [RentPaymentController::class, 'resendSms'])->whereNumber('payment')->middleware('permission:payments.approve')->name('rent-payments.sms');
                Route::post('/rental-agreements/{agreement}/suspensions', [RentSuspensionController::class, 'store'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rent-suspensions.store');
                Route::post('/rental-agreements/{agreement}/transfer', [RentalAgreementController::class, 'transfer'])->whereNumber('agreement')->middleware(['permission:rent.manage', 'permission:fleet.manage'])->name('rental-agreements.transfer');
                Route::post('/rental-agreements/{agreement}/replace-vehicle', [RentalAgreementController::class, 'replaceVehicle'])->whereNumber('agreement')->middleware(['permission:rent.manage', 'permission:assignments.manage'])->name('rental-agreements.replace-vehicle');
                Route::post('/rent-reconciliations', [RentReconciliationController::class, 'store'])->middleware('permission:rent.reconcile')->name('rent-reconciliations.store');
            });

            // Rent payments: list and receipts need rent.view; approve / reject / resend SMS need payments.approve.
            Route::get('/rent-payments', [RentPaymentController::class, 'index'])->middleware('permission:rent.view')->name('rent-payments.index');
            Route::post('/rent-payments/{payment}/void', [RentPaymentController::class, 'void'])->whereNumber('payment')->middleware('permission:payments.void')->name('rent-payments.void');
            Route::post('/rent-payments/{payment}/reject', [RentPaymentController::class, 'reject'])->whereNumber('payment')->middleware('permission:payments.approve')->name('rent-payments.reject');
            Route::get('/rent-payments/{payment}/receipt', [RentPaymentController::class, 'receipt'])->whereNumber('payment')->middleware('permission:rent.view')->name('rent-payments.receipt');

            // Rent reconciliation (V4): the report and list need rent.view; close / reopen rent.reconcile.
            Route::get('/rent-reconciliation', [RentReconciliationController::class, 'report'])->middleware('permission:rent.view')->name('rent-reconciliation.report');
            Route::get('/rent-reconciliations', [RentReconciliationController::class, 'index'])->middleware('permission:rent.view')->name('rent-reconciliations.index');
            Route::post('/rent-reconciliations/{reconciliation}/reopen', [RentReconciliationController::class, 'reopen'])->whereNumber('reconciliation')->middleware('permission:rent.reconcile')->name('rent-reconciliations.reopen');

            // Rent suspensions (V4): decisions need suspensions.approve.
            Route::post('/rent-suspensions/{suspension}/approve', [RentSuspensionController::class, 'approve'])->whereNumber('suspension')->middleware('permission:suspensions.approve')->name('rent-suspensions.approve');
            Route::post('/rent-suspensions/{suspension}/reject', [RentSuspensionController::class, 'reject'])->whereNumber('suspension')->middleware('permission:suspensions.approve')->name('rent-suspensions.reject');
            Route::post('/rent-suspensions/{suspension}/cancel', [RentSuspensionController::class, 'cancel'])->whereNumber('suspension')->middleware('permission:suspensions.approve')->name('rent-suspensions.cancel');

            // Rent agreements: reads need rent.view; changes and corrections need rent.manage.
            Route::get('/rental-agreements', [RentalAgreementController::class, 'index'])->middleware('permission:rent.view')->name('rental-agreements.index');
            Route::get('/rental-agreements/{agreement}', [RentalAgreementController::class, 'show'])->whereNumber('agreement')->middleware('permission:rent.view')->name('rental-agreements.show');
            Route::get('/rental-agreements/{agreement}/contract', [RentalAgreementController::class, 'contract'])->whereNumber('agreement')->middleware(['permission:rent.view', 'permission:fleet.view'])->name('rental-agreements.contract');
            // Contract versions (FR-06): the PDFs show driver IDs and guarantors, so issue and read need fleet.view too.
            Route::get('/rental-agreements/{agreement}/contracts', [RentalContractController::class, 'index'])->whereNumber('agreement')->middleware('permission:rent.view')->name('rental-contracts.index');
            Route::post('/rental-agreements/{agreement}/cancel', [RentalAgreementController::class, 'cancel'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rental-agreements.cancel');
            Route::post('/rental-agreements/{agreement}/deposit-settlement', [RentalAgreementController::class, 'settleDeposit'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rental-agreements.deposit-settlement');
            Route::post('/rental-agreements/{agreement}/contracts', [RentalContractController::class, 'store'])->whereNumber('agreement')->middleware(['permission:rent.manage', 'permission:fleet.view'])->name('rental-contracts.store');
            Route::get('/rental-contracts/{contract}/pdf', [RentalContractController::class, 'pdf'])->whereNumber('contract')->middleware(['permission:rent.view', 'permission:fleet.view'])->name('rental-contracts.pdf');
            Route::post('/rental-contracts/{contract}/approve', [RentalContractController::class, 'approve'])->whereNumber('contract')->middleware('permission:contracts.approve')->name('rental-contracts.approve');
            Route::patch('/rental-agreements/{agreement}', [RentalAgreementController::class, 'update'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rental-agreements.update');
            Route::get('/rental-agreements/{agreement}/terms/preview', [RentalAgreementController::class, 'previewTerm'])->whereNumber('agreement')->middleware('permission:rent.manage')->name('rental-agreements.terms.preview');
            Route::delete('/rental-agreements/{agreement}/terms/{term}', [RentalAgreementController::class, 'destroyTerm'])->whereNumber(['agreement', 'term'])->middleware('permission:rent.manage')->name('rental-agreements.terms.destroy');
            Route::post('/vehicles/{vehicle}/status', [VehicleStatusController::class, 'store'])->whereNumber('vehicle')->middleware('permission:fleet.manage')->name('vehicles.status');

            // V6: dashboard (fleet.view or rent.view) and reports (per-report permissions); checked in the controllers.
            Route::get('/vehicle-dashboard', [VehicleDashboardController::class, 'show'])->name('vehicle-dashboard');
            Route::get('/vehicle-reports/{report}', [VehicleReportController::class, 'show'])->where('report', '[a-z-]+')->name('vehicle-reports.show');

            // V5: expenses (fleet.expenses), incidents (fleet.incidents), reminders (fleet.manage); reads need fleet.view.
            Route::get('/vehicle-expenses', [VehicleExpenseController::class, 'index'])->middleware('permission:fleet.view')->name('vehicle-expenses.index');
            Route::post('/vehicle-expenses/{expense}/void', [VehicleExpenseController::class, 'void'])->whereNumber('expense')->middleware('permission:fleet.expenses')->name('vehicle-expenses.void');
            Route::get('/vehicle-incidents', [VehicleIncidentController::class, 'index'])->middleware('permission:fleet.view')->name('vehicle-incidents.index');
            Route::patch('/vehicle-incidents/{incident}', [VehicleIncidentController::class, 'update'])->whereNumber('incident')->middleware('permission:fleet.incidents')->name('vehicle-incidents.update');
            Route::post('/vehicle-incidents/{incident}/resolve', [VehicleIncidentController::class, 'resolve'])->whereNumber('incident')->middleware('permission:fleet.incidents')->name('vehicle-incidents.resolve');
            Route::get('/fleet-reminders', [FleetReminderController::class, 'index'])->middleware('permission:fleet.view')->name('fleet-reminders.index');
            Route::get('/fleet-reminders/due', [FleetReminderController::class, 'dueList'])->middleware('permission:fleet.view')->name('fleet-reminders.due');
            Route::patch('/fleet-reminders/{reminder}', [FleetReminderController::class, 'update'])->whereNumber('reminder')->middleware('permission:fleet.manage')->name('fleet-reminders.update');
            Route::post('/fleet-reminders/{reminder}/done', [FleetReminderController::class, 'done'])->whereNumber('reminder')->middleware('permission:fleet.manage')->name('fleet-reminders.done');
            Route::delete('/fleet-reminders/{reminder}', [FleetReminderController::class, 'destroy'])->whereNumber('reminder')->middleware('permission:fleet.manage')->name('fleet-reminders.destroy');

            // Assignments: reads need fleet.view, writes assignments.manage.
            Route::get('/assignments', [AssignmentController::class, 'index'])->middleware('permission:fleet.view')->name('assignments.index');
            Route::post('/assignments/{assignment}/end', [AssignmentController::class, 'end'])->whereNumber('assignment')->middleware('permission:assignments.manage')->name('assignments.end');

            // Private documents: reads need fleet.view; upload/delete check the owner type's write
            // permission in the controller (fleet.manage for vehicles, drivers.manage otherwise).
            // No no-dups here: it hashes the body without the file, so two different files would clash.
            Route::get('/fleet-documents', [FleetDocumentController::class, 'index'])->middleware('permission:fleet.view')->name('fleet-documents.index');
            Route::post('/fleet-documents', [FleetDocumentController::class, 'store'])->name('fleet-documents.store');
            Route::get('/fleet-documents/{document}/file', [FleetDocumentController::class, 'file'])->whereNumber('document')->middleware('permission:fleet.view')->name('fleet-documents.file');
            Route::delete('/fleet-documents/{document}', [FleetDocumentController::class, 'destroy'])->whereNumber('document')->name('fleet-documents.destroy');
        });
    });
});
