<?php

namespace App\Providers;

use App\Http\Controllers\CustomerDebtMonitorController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderAdjustmentItem;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\WarehouseNote;
use App\Observers\CustomerObserver;
use App\Observers\OrderAdjustmentItemObserver;
use App\Observers\OrderAdjustmentObserver;
use App\Observers\OrderItemObserver;
use App\Observers\OrderObserver;
use App\Observers\ProductObserver;
use App\Services\CustomerDebtSheetService;
use App\Services\CustomerDebtVouchers;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Services\CustomerPrintTemplates::class);
    }

    public function boot(): void
    {
        Paginator::useBootstrap();

        Gate::define('edit-dashboard-product-prices', fn (User $user): bool => $user->canEditDashboardProductPrices());

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event): void {
            if ($event->user instanceof \App\Models\User) {
                app(\App\Services\UserActivitySummaryService::class)->recordLogin($event->user, request(), 'web');
            }
        });

        View::composer(['layouts.admin', 'layouts.admin-accounting'], function (): void {
            abort_unless(auth()->user()?->isAdmin(), 403, 'Giao diện quản trị chỉ dành cho Admin.');
        });

        // Chan brute-force theo tai khoan+IP; gioi han IP du rong cho van phong dung chung NAT.
        RateLimiter::for('login', function (HttpRequest $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perMinute(40)->by($request->ip()),
            ];
        });

        $agent = strtolower((string) Request::userAgent());
        $isMobileClient = preg_match('/iphone|ipod|android|blackberry|opera mini|windows phone|mobile|webos|iemobile|ipad/', $agent) === 1;
        View::share('isMobileClient', $isMobileClient);

        View::composer('layouts.accounting', function ($view): void {
            $pendingAdjustments = collect();

            if (auth()->check()
                && Schema::hasTable('order_adjustments')
                && Schema::hasTable('approval_orders')
                && Schema::hasTable('approval_steps')) {
                $pendingAdjustments = app(\App\Services\ApprovalService::class)
                    ->pendingAccountingAdjustments();
            }

            $notesReminderCount = 0;
            if (auth()->user()?->canManageCustomerDebt() && Schema::hasTable('warehouse_notes')) {
                $notesReminderCount = WarehouseNote::query()->where('user_id', auth()->id())->pendingReminder()->count();
            }

            $view->with('pendingAccountingAdjustments', $pendingAdjustments)
                ->with('pendingAccountingAdjustmentCount', $pendingAdjustments->count())
                ->with('notesReminderCount', $notesReminderCount);
        });

        View::composer(['layouts.accounting', 'layouts.sidebar'], function ($view): void {
            $request = request();
            if (!$request->user()?->canManageCustomerDebt()) {
                return;
            }

            $data = $view->getData();
            $count = isset($data['periodicAlerts']) && ($data['reportSource'] ?? 'sheet') === 'sheet'
                ? $data['periodicAlerts']->count()
                : rescue(fn () => Cache::remember(CustomerDebtVouchers::periodicMenuCacheKey(), 60, function () use ($request) {
                    $sheets = app(CustomerDebtSheetService::class);
                    $snapshot = $sheets->snapshot();
                    if (empty($snapshot['entries'])) {
                        return 0;
                    }

                    $reportRequest = clone $request;
                    $reportRequest->attributes->remove('own_customer_debt');
                    $context = app(CustomerDebtMonitorController::class)->debtContext($reportRequest, $sheets, snapshot: $snapshot);
                    $customers = collect($context['customerDebts'])->concat(
                        collect($context['groups'])->whereNull('customer_id')
                    );

                    return app(CustomerDebtVouchers::class)->duePeriodicRequests($customers)->count();
                }), 0);

            $view->with('periodicDebtMenuCount', $count);
        });

        View::composer('layouts.warehouse', function ($view): void {
            $view->with('warehouseMenuCounts',auth()->check()?\App\Support\WarehouseMenuIndicators::counts(auth()->user()):[]);
            $warehouseAdjustments = collect();

            if (auth()->check()
                && Schema::hasTable('order_adjustments')
                && Schema::hasTable('approval_orders')
                && Schema::hasTable('approval_steps')) {
                $warehouseAdjustments = app(\App\Services\ApprovalService::class)
                    ->warehouseAdjustmentQueue();
            }

            $view->with('warehouseAdjustmentQueue', $warehouseAdjustments)
                ->with('warehouseAdjustmentQueueCount', $warehouseAdjustments->count());
        });

        View::composer(['orders.index','orders.show','site.orders.show','products.index','products.show','products.edit','shipper.manage-fees','accounting.daily_orders'], fn($view)=>app(\App\Support\EntityProcessPresenter::class)->compose($view));

        Product::observe(ProductObserver::class);
        Customer::observe(CustomerObserver::class);
        Order::observe(OrderObserver::class);
        OrderItem::observe(OrderItemObserver::class);
        OrderAdjustment::observe(OrderAdjustmentObserver::class);
        OrderAdjustmentItem::observe(OrderAdjustmentItemObserver::class);

        Relation::morphMap([
            'product' => \App\Models\Product::class,
            'post' => \App\Models\Post::class,
            'user' => \App\Models\User::class,
            'role' => \App\Models\Role::class,
            'productvariant' => \App\Models\ProductVariant::class,
        ]);
    }
}
