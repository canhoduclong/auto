<?php

namespace App\Http\Controllers;

use App\Models\AdminEvent;
use App\Models\Customer;
use App\Models\CustomerType;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\ProductCuttingBatch;
use App\Models\ProductPriceLog;
use App\Models\ProductPriceRule;
use App\Models\ProductVariant;
use App\Models\ReturnItem;
use App\Models\Role;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class CeoDashboardController extends Controller
{
    /**
     * Báo cáo doanh thu của một khách hàng cho CEO
     */
    public function customerRevenueReport(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);

        $fromDate = $data['from_date'] ?? null;
        $toDate = $data['to_date'] ?? null;
        $perPage = (int) $request->input('per_page', 20);

        if (! in_array($perPage, [10, 20, 50, 100], true)) {
            $perPage = 20;
        }

        $query = Order::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_DELIVERED])
            ->when($fromDate, fn ($query) => $query->whereDate('created_at', '>=', $fromDate))
            ->when($toDate, fn ($query) => $query->whereDate('created_at', '<=', $toDate));

        $totalRevenue = (float) (clone $query)->sum('total');
        $orderCount = (clone $query)->count();
        $firstOrder = (clone $query)->orderBy('created_at')->orderBy('id')->first();
        $lastOrder = (clone $query)->orderByDesc('created_at')->orderByDesc('id')->first();
        $orders = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return view('ceo.customer_revenue_report', compact(
            'customer',
            'orders',
            'totalRevenue',
            'orderCount',
            'firstOrder',
            'lastOrder',
            'fromDate',
            'toDate',
            'perPage'
        ));

    }

    public function __construct()
    {
        $this->middleware(['auth', 'role:ceo,admin'])->except('customersList');
    }

    public function dashboard(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);
        $groupBy = $this->resolveGroupBy($request);

        $overview = $this->buildOverview($from, $to);
        $salesTop = $this->buildSalesTop($from, $to, 5);
        $customerTop = $this->buildCustomerTop($from, $to, 5);
        $shipperTop = $this->buildShipperTop($from, $to, 5);
        $alerts = $this->buildAlerts($overview);
        $trend = $this->buildPriceAndVolumeTrend($from, $to, $groupBy);

        return view('ceo.dashboard', compact('overview', 'salesTop', 'customerTop', 'shipperTop', 'alerts', 'from', 'to', 'rangeLabel', 'trend', 'groupBy'));
    }

    public function revenue(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $payments = Transaction::query()
            ->where('type', 'payment')
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount');

        $refunds = Transaction::query()
            ->where('type', 'refund')
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount');

        $netRevenue = (float) $payments - (float) $refunds;

        $dailySeries = Transaction::query()
            ->selectRaw('DATE(created_at) as day_key')
            ->selectRaw("SUM(CASE WHEN type='payment' THEN amount ELSE 0 END) as income")
            ->selectRaw("SUM(CASE WHEN type='refund' THEN amount ELSE 0 END) as refund")
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('day_key')
            ->orderBy('day_key')
            ->get();

        return view('ceo.section', [
            'pageTitle' => 'Tổng Quan Doanh Thu',
            'pageSubtitle' => 'Theo dõi doanh thu thuần, thu tiền và hoàn tiền theo kỳ.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Thu tiền', 'value' => number_format((float) $payments).' đ'],
                ['label' => 'Hoàn tiền', 'value' => number_format((float) $refunds).' đ'],
                ['label' => 'Doanh thu thuần', 'value' => number_format($netRevenue).' đ'],
            ],
            'tableTitle' => 'Diễn biến doanh thu theo ngày',
            'columns' => ['Ngày', 'Thu tiền', 'Hoàn tiền', 'Doanh thu thuần'],
            'rows' => $dailySeries->map(function ($row) {
                $net = (float) $row->income - (float) $row->refund;

                return [
                    Carbon::parse($row->day_key)->format('d/m/Y'),
                    number_format((float) $row->income).' đ',
                    number_format((float) $row->refund).' đ',
                    number_format($net).' đ',
                ];
            })->all(),
        ]);
    }

    public function orders(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $statusRows = Order::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('status')
            ->orderByDesc('total')
            ->get();

        $total = (int) $statusRows->sum('total');

        return view('ceo.section', [
            'pageTitle' => 'Tổng Đơn Hàng',
            'pageSubtitle' => 'Theo dõi pipeline đơn hàng theo trạng thái xử lý.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Tổng đơn', 'value' => number_format($total)],
                ['label' => 'Đơn hoàn thành', 'value' => number_format((int) $statusRows->whereIn('status', ['completed', 'delivered'])->sum('total'))],
                ['label' => 'Đơn trả/hủy', 'value' => number_format((int) $statusRows->whereIn('status', ['returning', 'returned_completed', 'returned', 'cancelled', 'rejected'])->sum('total'))],
            ],
            'tableTitle' => 'Phân bổ trạng thái đơn',
            'columns' => ['Trạng thái', 'Số đơn', 'Tỷ trọng'],
            'rows' => $statusRows->map(function ($row) use ($total) {
                $rate = $total > 0 ? round(((int) $row->total / $total) * 100, 1) : 0;

                return [
                    (string) $row->status,
                    number_format((int) $row->total),
                    $rate.'%',
                ];
            })->all(),
        ]);
    }

    public function sales(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $rows = $this->buildSalesTop($from, $to, 20);

        return view('ceo.section', [
            'pageTitle' => 'Hiệu Suất Sale',
            'pageSubtitle' => 'Bảng xếp hạng doanh số theo nhân sự kinh doanh.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Số sale có phát sinh', 'value' => number_format($rows->count())],
                ['label' => 'Tổng doanh số', 'value' => number_format((float) $rows->sum('total_amount')).' đ'],
                ['label' => 'Tổng số đơn', 'value' => number_format((int) $rows->sum('total_orders'))],
            ],
            'tableTitle' => 'Top sale theo doanh số',
            'columns' => ['Nhân sự', 'Số đơn', 'Doanh số'],
            'rows' => $rows->map(fn ($row) => [
                (string) $row->name,
                number_format((int) $row->total_orders),
                number_format((float) $row->total_amount).' đ',
            ])->all(),
        ]);
    }

    public function debts(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $hasAmountDue = Schema::hasColumn('orders', 'amount_due');

        $rows = collect();
        $totalDebt = 0;

        if ($hasAmountDue) {
            $rows = Order::query()
                ->select('customer_id', DB::raw('SUM(amount_due) as debt_total'), DB::raw('COUNT(*) as total_orders'))
                ->whereBetween('created_at', [$from, $to])
                ->whereNotNull('customer_id')
                ->where('amount_due', '>', 0)
                ->groupBy('customer_id')
                ->with('customer:id,name,phone')
                ->orderByDesc('debt_total')
                ->limit(20)
                ->get();

            $totalDebt = (float) Order::query()
                ->whereBetween('created_at', [$from, $to])
                ->where('amount_due', '>', 0)
                ->sum('amount_due');
        }

        return view('ceo.section', [
            'pageTitle' => 'Công Nợ Khách Hàng',
            'pageSubtitle' => 'Theo dõi nợ phải thu và nhóm khách cần ưu tiên xử lý.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Tổng công nợ', 'value' => number_format($totalDebt).' đ'],
                ['label' => 'Khách có nợ', 'value' => number_format($rows->count())],
                ['label' => 'Đơn còn nợ', 'value' => number_format((int) $rows->sum('total_orders'))],
            ],
            'tableTitle' => 'Top khách hàng công nợ',
            'columns' => ['Khách hàng', 'Điện thoại', 'Số đơn nợ', 'Tổng nợ'],
            'rows' => $rows->map(fn ($row) => [
                (string) ($row->customer?->name ?? 'N/A'),
                (string) ($row->customer?->phone ?? '-'),
                number_format((int) $row->total_orders),
                number_format((float) $row->debt_total).' đ',
            ])->all(),
        ]);
    }

    public function warehouse(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $rows = Warehouse::query()
            ->withCount(['inventories as sku_count'])
            ->withSum('inventories as stock_total', 'quantity')
            ->withSum('inventories as reserved_total', 'reserved_quantity')
            ->orderByDesc('stock_total')
            ->get();

        $lowStockCount = Inventory::query()
            ->where('quantity', '>', 0)
            ->whereRaw('quantity <= COALESCE(low_stock_threshold, 5)')
            ->count();

        $outOfStock = Inventory::query()->where('quantity', '<=', 0)->count();

        return view('ceo.section', [
            'pageTitle' => 'Hiệu Suất Kho',
            'pageSubtitle' => 'Theo dõi mức tồn, hàng giữ chỗ và cảnh báo thiếu hàng.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'SKU sắp hết', 'value' => number_format($lowStockCount)],
                ['label' => 'SKU hết hàng', 'value' => number_format($outOfStock)],
                ['label' => 'Tổng kho', 'value' => number_format($rows->count())],
            ],
            'tableTitle' => 'Hiệu suất theo kho',
            'columns' => ['Kho', 'Số SKU', 'Tồn kho', 'Giữ chỗ', 'Khả dụng'],
            'rows' => $rows->map(function ($row) {
                $stock = (int) ($row->stock_total ?? 0);
                $reserved = (int) ($row->reserved_total ?? 0);
                $available = max(0, $stock - $reserved);

                return [
                    (string) $row->name,
                    number_format((int) ($row->sku_count ?? 0)),
                    number_format($stock),
                    number_format($reserved),
                    number_format($available),
                ];
            })->all(),
        ]);
    }

    public function shipper(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $rows = Order::query()
            ->select('shipper_id', DB::raw('COUNT(*) as total_orders'))
            ->selectRaw("SUM(CASE WHEN status IN ('completed', 'delivered') THEN 1 ELSE 0 END) as success_orders")
            ->selectRaw("SUM(CASE WHEN status IN ('returning', 'returned', 'returned_completed') THEN 1 ELSE 0 END) as return_orders")
            ->whereNotNull('shipper_id')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('shipper_id')
            ->with('shipper:id,name')
            ->orderByDesc('total_orders')
            ->limit(20)
            ->get();

        return view('ceo.section', [
            'pageTitle' => 'Hiệu Suất Shipper',
            'pageSubtitle' => 'Đánh giá tỷ lệ giao thành công và tỷ lệ hoàn theo shipper.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Shipper hoạt động', 'value' => number_format($rows->count())],
                ['label' => 'Tổng đơn shipper', 'value' => number_format((int) $rows->sum('total_orders'))],
                ['label' => 'Đơn hoàn/trả', 'value' => number_format((int) $rows->sum('return_orders'))],
            ],
            'tableTitle' => 'Top shipper theo khối lượng đơn',
            'columns' => ['Shipper', 'Tổng đơn', 'Giao thành công', 'Hoàn/Trả', 'Tỷ lệ thành công'],
            'rows' => $rows->map(function ($row) {
                $total = (int) $row->total_orders;
                $success = (int) $row->success_orders;
                $rate = $total > 0 ? round(($success / $total) * 100, 1) : 0;

                return [
                    (string) ($row->shipper?->name ?? 'N/A'),
                    number_format($total),
                    number_format($success),
                    number_format((int) $row->return_orders),
                    $rate.'%',
                ];
            })->all(),
        ]);
    }

    public function shipperCosts(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $deliveryRows = Order::query()
            ->select('shipper_id')
            ->selectRaw('COUNT(*) as delivered_orders')
            ->selectRaw('SUM(CASE WHEN charge_shipping_fee = 0 THEN 0 ELSE COALESCE(shipping_fee, 0) END) as delivery_fee')
            ->whereNotNull('shipper_id')
            ->whereBetween('updated_at', [$from, $to])
            ->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->groupBy('shipper_id')
            ->with('shipper:id,name')
            ->get()
            ->keyBy('shipper_id');

        $returnRows = OrderReturn::query()
            ->join('orders', 'orders.id', '=', 'order_returns.order_id')
            ->select('orders.shipper_id')
            ->selectRaw('COUNT(order_returns.id) as return_orders')
            ->selectRaw('SUM(COALESCE(order_returns.return_shipping_fee, 0)) as return_fee')
            ->whereNotNull('orders.shipper_id')
            ->whereBetween('order_returns.updated_at', [$from, $to])
            ->groupBy('orders.shipper_id')
            ->get()
            ->keyBy('shipper_id');

        $shipperIds = $deliveryRows->keys()->merge($returnRows->keys())->unique();
        $rows = $shipperIds->map(function ($shipperId) use ($deliveryRows, $returnRows) {
            $delivery = $deliveryRows->get($shipperId);
            $return = $returnRows->get($shipperId);
            $deliveryFee = (float) ($delivery->delivery_fee ?? 0);
            $returnFee = (float) ($return->return_fee ?? 0);

            return [
                'name' => (string) ($delivery?->shipper?->name ?? User::find($shipperId)?->name ?? 'N/A'),
                'delivered_orders' => (int) ($delivery->delivered_orders ?? 0),
                'delivery_fee' => $deliveryFee,
                'return_orders' => (int) ($return->return_orders ?? 0),
                'return_fee' => $returnFee,
                'total_fee' => $deliveryFee + $returnFee,
            ];
        })->sortByDesc('total_fee')->values();

        return view('ceo.section', [
            'pageTitle' => 'Chi Phí Shipper',
            'pageSubtitle' => 'Theo dõi chi phí giao hàng và chi phí vận chuyển đơn hoàn trả.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Phí giao hàng', 'value' => number_format((float) $rows->sum('delivery_fee')).' đ'],
                ['label' => 'Phí hoàn trả', 'value' => number_format((float) $rows->sum('return_fee')).' đ'],
                ['label' => 'Tổng chi phí Shipper', 'value' => number_format((float) $rows->sum('total_fee')).' đ'],
            ],
            'tableTitle' => 'Chi phí theo shipper',
            'columns' => ['Shipper', 'Đơn giao', 'Phí giao', 'Đơn hoàn', 'Phí hoàn', 'Tổng chi phí'],
            'rows' => $rows->map(fn ($row) => [
                $row['name'],
                number_format($row['delivered_orders']),
                number_format($row['delivery_fee']).' đ',
                number_format($row['return_orders']),
                number_format($row['return_fee']).' đ',
                number_format($row['total_fee']).' đ',
            ])->all(),
        ]);
    }

    public function customers(Request $request)
    {
        $request->validate([
            'search'=>'nullable|string|max:200',
            'sort'=>'nullable|in:priority,name,phone,total_orders,total_amount,debt_total',
            'direction'=>'nullable|in:asc,desc', 'per_page'=>'nullable|in:10,20,50,100',
            'range'=>'nullable|in:day,week,month,year,custom',
            'from_date'=>'nullable|date_format:Y-m-d', 'to_date'=>'nullable|date_format:Y-m-d',
        ]);
        [$from, $to, $rangeLabel] = $this->resolveRange($request);
        $sales = Order::query()->select('customer_id')
            ->selectRaw('COUNT(*) as total_orders, SUM(total) as total_amount')
            ->whereBetween('created_at', [$from, $to])->groupBy('customer_id');
        $debts = Order::query()->select('customer_id')->selectRaw('SUM(amount_due) as debt_total')
            ->where('amount_due', '>', 0)->whereNotIn('status', ['cancelled', 'draft'])->groupBy('customer_id');
        $query = Customer::query()->leftJoinSub($sales, 'sales', 'sales.customer_id', '=', 'customers.id')
            ->leftJoinSub($debts, 'debts', 'debts.customer_id', '=', 'customers.id')
            ->select('customers.*')->selectRaw('COALESCE(sales.total_orders,0) as total_orders, COALESCE(sales.total_amount,0) as total_amount, COALESCE(debts.debt_total,0) as debt_total')
            ->where(fn($q)=>$q->whereNotNull('sales.customer_id')->orWhere('customers.is_pinned',true)->orWhereNotNull('debts.customer_id'))
            ->when($request->filled('search'),function($q)use($request){
                $term='%'.$request->search.'%';
                $q->where(fn($s)=>$s->where('customers.name','like',$term)->orWhere('customers.phone','like',$term)->orWhere('customers.customer_code','like',$term));
            });
        $totals=DB::query()->fromSub((clone $query)->toBase(),'customer_totals')
            ->selectRaw('COUNT(*) as customer_count, COALESCE(SUM(total_amount),0) as sales, COALESCE(SUM(total_orders),0) as orders, COALESCE(SUM(debt_total),0) as debt')->first();
        $summary=['count'=>$totals->customer_count,'sales'=>$totals->sales,'orders'=>$totals->orders,'debt'=>$totals->debt];
        $sort=$request->input('sort','priority');
        $direction=$request->input('direction',in_array($sort,['name','phone'],true)?'asc':'desc');
        if($sort==='priority') $query->orderBy('customers.is_pinned',$direction)->orderByDesc('total_amount');
        else $query->orderBy(in_array($sort,['name','phone'],true)?'customers.'.$sort:$sort,$direction);
        $customers=$query->orderBy('customers.id')->paginate((int)$request->input('per_page',20))->withQueryString();
        return view('ceo.customers',compact('customers','summary','from','to','rangeLabel','sort','direction'));
    }

    public function customerPriority(Request $request, Customer $customer)
    {
        abort_unless($request->user()->hasRole('admin') || $request->user()->roles->contains(fn($role)=>strtolower($role->name)==='ceo'),403);
        $data=$request->validate(['is_pinned'=>'required|boolean']);
        $customer->update(['is_pinned'=>(bool)$data['is_pinned']]);
        return back()->with('success',$data['is_pinned']?'Đã ưu tiên khách hàng.':'Đã bỏ ưu tiên khách hàng.');
    }

    public function customersList(Request $request)
    {
        abort_unless($request->routeIs('accounting.customers-list')
            ? $request->user()?->canManageCustomerDebt()
            : $request->user()?->hasRole(['ceo', 'admin']), 403);

        $query = Customer::with(['type', 'addresses', 'assignedTo', 'user', 'lastOrder']);
        $orderPeriod = null;

        if ($request->routeIs('ceo.customers-list')) {
            $orderFilters = $request->validate([
                'order_period' => ['nullable', Rule::in(['today', 'yesterday', 'last_7_days', 'last_15_days', 'custom'])],
                'order_from_date' => ['exclude_unless:order_period,custom', 'required', 'date_format:Y-m-d'],
                'order_to_date' => ['exclude_unless:order_period,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:order_from_date'],
            ], [
                'order_from_date.required' => 'Vui lòng chọn ngày bắt đầu lọc đơn.',
                'order_to_date.required' => 'Vui lòng chọn ngày kết thúc lọc đơn.',
                'order_to_date.after_or_equal' => 'Ngày kết thúc lọc đơn phải từ ngày bắt đầu trở đi.',
            ]);

            $orderPeriod = $orderFilters['order_period'] ?? null;
            if ($orderPeriod !== null) {
                $timezone = config('app.display_timezone', config('app.timezone'));
                $today = Carbon::today($timezone)->toImmutable();
                [$start, $end] = match ($orderPeriod) {
                    'today' => [$today, $today],
                    'yesterday' => [$today->subDay(), $today->subDay()],
                    'last_7_days' => [$today->subDays(6), $today],
                    'last_15_days' => [$today->subDays(14), $today],
                    'custom' => [
                        $today->setDateFrom($orderFilters['order_from_date']),
                        $today->setDateFrom($orderFilters['order_to_date']),
                    ],
                };
                $storageTimezone = config('app.timezone');
                $ordersInPeriod = fn ($orders) => $orders->validForCustomerHistory()
                    ->where('orders.created_at', '>=', $start->setTimezone($storageTimezone))
                    ->where('orders.created_at', '<', $end->addDay()->setTimezone($storageTimezone));
                $query->whereHas('orders', $ordersInPeriod)
                    ->withCount(['orders as orders_in_period_count' => $ordersInPeriod]);
            }
        }

        if ($request->filled('type_id')) {
            $query->where('customer_type_id', $request->input('type_id'));
        }

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->input('assigned_to'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        // Date range filter
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->input('to_date'));
        }

        if ($request->boolean('is_employee')) {
            $query->where('is_employee', true);
        } else {
            $query->where('is_employee', false);
        }

        if (! $request->boolean('is_employee') && $request->filled('ownership_status')) {
            if ($request->input('ownership_status') === 'free') {
                $query->free();
            }

            if ($request->input('ownership_status') === 'managed') {
                $query->managed();
            }
        }

        if ($search = $request->input('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $areaFilters = $request->validate(['area' => 'nullable|string|max:255', 'ward' => 'nullable|string|max:255']);
        $areaService = app(\App\Services\CustomerAreaService::class);
        $areaStats = $areaService->groups($query);
        $areaService->apply($query, $areaFilters['area'] ?? null, $areaFilters['ward'] ?? null);

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50, 100], true)) {
            $perPage = 15;
        }

        $customers = $query->orderBy('name')
            ->paginate($perPage)
            ->appends($request->query());

        $types = CustomerType::query()
            ->orderByDesc('priority_level')
            ->orderBy('name')
            ->get(['id', 'name']);

        $users = User::query()
            ->whereHas('roles', function ($q) {
                $q->whereIn(DB::raw('LOWER(name)'), ['sale', 'leader', 'leader_sale', 'sale_manager']);
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        $creatorUsers = User::query()
            ->whereIn('id', Customer::query()->select('user_id')->whereNotNull('user_id')->distinct())
            ->orderBy('name')
            ->get(['id', 'name']);

        $customerFreeDays = Customer::freeCustomerDays();

        // Get customer statistics by employee (sales only)
        $employeeStats = Customer::query()
            ->select('assigned_to', DB::raw('COUNT(*) as customer_count'))
            ->where('is_employee', false)
            ->whereNotNull('assigned_to')
            ->whereHas('assignedTo.roles', function ($q) {
                $q->whereIn(DB::raw('LOWER(name)'), ['sale', 'leader', 'leader_sale', 'sale_manager']);
            })
            ->groupBy('assigned_to')
            ->with('assignedTo:id,name')
            ->orderByDesc('customer_count')
            ->get()
            ->map(function ($stat) {
                return [
                    'employee_id' => $stat->assigned_to,
                    'employee_name' => optional($stat->assignedTo)->name ?? 'N/A',
                    'customer_count' => $stat->customer_count,
                ];
            })
            ->values();

        // Exclude users from statistics
        if ($request->filled('exclude_users')) {
            $excludeIds = array_filter((array) $request->input('exclude_users'), 'is_numeric');
            if (! empty($excludeIds)) {
                $employeeStats = $employeeStats->filter(function ($stat) use ($excludeIds) {
                    return ! in_array($stat['employee_id'], $excludeIds);
                })->values();
            }
        }

        return view('ceo.customers_list', compact(
            'customers',
            'types',
            'users',
            'creatorUsers',
            'customerFreeDays',
            'employeeStats',
            'areaStats',
            'orderPeriod'
        ));
    }

    public function usersList(Request $request)
    {
        $query = User::with('roles', 'warehouse', 'team');

        if ($request->filled('q')) {
            $search = $request->input('q');
            $query->where(function ($sub) use ($search) {
                $sub->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }

        if ($request->filled('team_id')) {
            $query->where('team_id', $request->input('team_id'));
        }

        if ($request->filled('role_id')) {
            $roleId = (int) $request->input('role_id');
            $query->whereHas('roles', function ($sub) use ($roleId) {
                $sub->where('roles.id', $roleId);
            });
        }

        $users = $query->orderBy('name')->paginate(15)->appends($request->query());
        $teams = Team::orderBy('name')->get(['id', 'name']);
        $roles = Role::orderBy('name')->get(['id', 'name']);

        $selectedUser = null;
        $activities = collect();
        if ($request->filled('user_id')) {
            $selectedUser = User::with('roles', 'team', 'warehouse', 'department')
                ->find($request->input('user_id'));
            if ($selectedUser && Schema::hasTable('admin_events')) {
                $activities = AdminEvent::where('actor_id', $selectedUser->id)
                    ->orderByDesc('created_at')
                    ->limit(50)
                    ->get();
            }
        }

        return view('ceo.users_list', compact('users', 'teams', 'roles', 'selectedUser', 'activities'));
    }

    public function alerts(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);
        $overview = $this->buildOverview($from, $to);
        $alerts = $this->buildAlerts($overview);

        return view('ceo.section', [
            'pageTitle' => 'Cảnh Báo CEO',
            'pageSubtitle' => 'Những vấn đề cần theo dõi và xử lý ở cấp điều hành.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Tổng cảnh báo', 'value' => number_format(count($alerts))],
                ['label' => 'Mức cao', 'value' => number_format(collect($alerts)->where('level', 'high')->count())],
                ['label' => 'Mức trung bình', 'value' => number_format(collect($alerts)->where('level', 'medium')->count())],
            ],
            'tableTitle' => 'Danh sách cảnh báo',
            'columns' => ['Mức độ', 'Tiêu đề', 'Mô tả'],
            'rows' => collect($alerts)->map(fn ($alert) => [
                strtoupper((string) $alert['level']),
                (string) $alert['title'],
                (string) $alert['description'],
            ])->all(),
        ]);
    }

    public function reports(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $monthly = Order::query()
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as period")
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw('SUM(total) as total_amount')
            ->where('created_at', '>=', now()->subMonths(6)->startOfMonth())
            ->groupBy('period')
            ->orderBy('period')
            ->get();

        return view('ceo.section', [
            'pageTitle' => 'Báo Cáo Điều Hành',
            'pageSubtitle' => 'Tổng hợp dữ liệu phục vụ họp điều hành theo kỳ.',
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'cards' => [
                ['label' => 'Số kỳ báo cáo', 'value' => number_format($monthly->count())],
                ['label' => 'Tổng đơn 6 tháng', 'value' => number_format((int) $monthly->sum('total_orders'))],
                ['label' => 'Tổng giá trị 6 tháng', 'value' => number_format((float) $monthly->sum('total_amount')).' đ'],
            ],
            'tableTitle' => 'Tổng hợp theo tháng',
            'columns' => ['Tháng', 'Số đơn', 'Tổng giá trị'],
            'rows' => $monthly->map(fn ($row) => [
                (string) $row->period,
                number_format((int) $row->total_orders),
                number_format((float) $row->total_amount).' đ',
            ])->all(),
        ]);
    }

    public function lossReport(Request $request)
    {
        $request->validate([
            'mode' => ['nullable', 'in:day,range'],
            'date' => ['nullable', 'date'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'stage' => ['nullable', 'in:cutting,transfer,return'],
            'location' => ['nullable', 'string', 'max:255'],
            'order' => ['nullable', 'string', 'max:100'],
            'keyword' => ['nullable', 'string', 'max:100'],
        ]);

        $mode = in_array((string) $request->input('mode'), ['day', 'range'], true)
            ? (string) $request->input('mode')
            : 'day';

        $selectedDate = $request->filled('date')
            ? Carbon::parse((string) $request->input('date'))->toDateString()
            : Carbon::today()->toDateString();

        $fromDate = $mode === 'range' && $request->filled('from_date')
            ? Carbon::parse((string) $request->input('from_date'))->toDateString()
            : $selectedDate;

        $toDate = $mode === 'range' && $request->filled('to_date')
            ? Carbon::parse((string) $request->input('to_date'))->toDateString()
            : $selectedDate;

        if (Carbon::parse($fromDate)->gt(Carbon::parse($toDate))) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        $cuttingBatches = ProductCuttingBatch::query()
            ->with([
                'warehouse:id,name',
                'order:id,code,customer_id',
                'order.customer:id,name',
                'targetVariant.product:id,name',
                'performer:id,name',
                'exportDocument.items.productVariant.product',
            ])
            ->where('status', ProductCuttingBatch::STATUS_COMPLETED)
            ->where('loss_weight', '>', 0)
            ->where(function ($query) use ($from, $to) {
                $query->whereBetween('completed_at', [$from, $to])
                    ->orWhere(function ($fallback) use ($from, $to) {
                        $fallback->whereNull('completed_at')->whereBetween('created_at', [$from, $to]);
                    });
            })
            ->get();

        $transfers = WarehouseTransfer::query()
            ->with([
                'order:id,code,customer_id',
                'order.customer:id,name',
                'order.items.variant.product',
                'sourceWarehouse:id,name',
                'targetWarehouse:id,name',
                'receiver:id,name',
            ])
            ->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED)
            ->where('weight_loss', '>', 0)
            ->whereBetween('received_at', [$from, $to])
            ->get();

        $returnItems = ReturnItem::query()
            ->with([
                'productVariant.product',
                'orderReturn.order:id,code,customer_id',
                'orderReturn.order.customer:id,name',
                'orderReturn.warehouse:id,name',
                'orderReturn.warehouseConfirmer:id,name',
            ])
            ->where('weight_loss', '>', 0)
            ->whereBetween('weight_confirmed_at', [$from, $to])
            ->get();

        $variantIds = $cuttingBatches
            ->flatMap(fn (ProductCuttingBatch $batch) => collect($batch->source_materials ?? [])->pluck('variant_id')
                ->push($batch->target_product_variant_id))
            ->merge($transfers->flatMap(fn (WarehouseTransfer $transfer) => $transfer->order?->items?->pluck('product_variant_id') ?? collect()))
            ->merge($returnItems->pluck('product_variant_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $variants = ProductVariant::query()
            ->with('product:id,name')
            ->whereIn('id', $variantIds)
            ->get()
            ->keyBy('id');

        $priceRules = ProductPriceRule::query()
            ->whereIn('product_variant_id', $variantIds)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('product_variant_id');

        $allEvents = $this->buildLossEvents($cuttingBatches, $transfers, $returnItems, $variants, $priceRules)
            ->sortByDesc('occurred_at')
            ->values();

        $stageFilter = (string) $request->input('stage', '');
        $locationFilter = trim((string) $request->input('location', ''));
        $orderFilter = trim((string) $request->input('order', ''));
        $keywordFilter = trim((string) $request->input('keyword', ''));
        $locationOptions = $allEvents->pluck('location')->filter()->unique()->sort()->values();

        $events = $allEvents
            ->when($stageFilter !== '', fn (Collection $rows) => $rows->where('stage_key', $stageFilter))
            ->when($locationFilter !== '', fn (Collection $rows) => $rows->where('location', $locationFilter))
            ->when($orderFilter !== '', function (Collection $rows) use ($orderFilter) {
                return $rows->filter(fn ($event) => $this->containsSearchText(
                    $event['order_label'].' '.$event['customer_name'],
                    $orderFilter
                ));
            })
            ->when($keywordFilter !== '', function (Collection $rows) use ($keywordFilter) {
                return $rows->filter(fn ($event) => $this->containsSearchText(
                    $event['product_name'].' '.$event['actor_name'],
                    $keywordFilter
                ));
            })
            ->values();

        $totalInput = (float) $events->sum('input_weight');
        $totalLoss = (float) $events->sum('loss_weight');
        $summary = (object) [
            'event_count' => $events->count(),
            'order_count' => $events->pluck('order_id')->filter()->unique()->count(),
            'input_weight' => $totalInput,
            'output_weight' => (float) $events->sum('output_weight'),
            'loss_weight' => $totalLoss,
            'loss_percent' => $totalInput > 0 ? round($totalLoss / $totalInput * 100, 3) : 0,
            'loss_value' => (float) $events->sum('loss_value'),
            'unpriced_event_count' => $events->where('min_price', '<=', 0)->count(),
        ];

        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 30;
        $lossEvents = new LengthAwarePaginator(
            $events->forPage($currentPage, $perPage)->values(),
            $events->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('ceo.loss_report', compact(
            'mode',
            'selectedDate',
            'fromDate',
            'toDate',
            'stageFilter',
            'locationFilter',
            'orderFilter',
            'keywordFilter',
            'locationOptions',
            'summary',
            'lossEvents'
        ));
    }

    private function buildLossEvents(
        Collection $cuttingBatches,
        Collection $transfers,
        Collection $returnItems,
        Collection $variants,
        Collection $priceRules
    ): Collection {
        $events = collect();

        foreach ($cuttingBatches as $batch) {
            $occurredAt = $batch->completed_at ?? $batch->created_at;
            $materials = collect($batch->source_materials ?? [])
                ->map(fn ($row) => [
                    'variant_id' => (int) ($row['variant_id'] ?? 0),
                    'weight' => max(0, (float) ($row['quantity'] ?? 0)),
                ])
                ->filter(fn ($row) => $row['variant_id'] > 0 && $row['weight'] > 0);

            if ($materials->isEmpty()) {
                $materials = collect([[
                    'variant_id' => (int) $batch->target_product_variant_id,
                    'weight' => max(0, (float) $batch->input_weight),
                ]]);
            }

            [$minPrice, $lossValue] = $this->valueLossByMaterials(
                $materials,
                (float) $batch->loss_weight,
                $occurredAt,
                $priceRules
            );

            $sourceNames = $materials->pluck('variant_id')
                ->map(fn ($id) => $this->variantName($variants->get($id)))
                ->unique()
                ->implode(', ');

            $events->push([
                'key' => 'cutting-'.$batch->id,
                'occurred_at' => $occurredAt,
                'stage_key' => 'cutting',
                'stage' => 'Pha lóc',
                'order_id' => $batch->order_id,
                'order_label' => $this->orderLabel($batch->order),
                'customer_name' => $batch->order?->customer?->name ?? '—',
                'location' => $batch->warehouse?->name ?? '—',
                'product_name' => $sourceNames ?: $this->variantName($batch->targetVariant),
                'actor_name' => $batch->performer?->name ?? '—',
                'input_weight' => (float) $batch->input_weight,
                'output_weight' => (float) $batch->actual_finished_weight + (float) $batch->actual_component_weight,
                'loss_weight' => (float) $batch->loss_weight,
                'min_price' => $minPrice,
                'loss_value' => $lossValue,
            ]);
        }

        foreach ($transfers as $transfer) {
            $occurredAt = $transfer->received_at;
            $receivedByItem = collect($transfer->received_weights ?? [])->keyBy(fn ($row) => (int) ($row['order_item_id'] ?? 0));
            $materials = collect($transfer->order?->items ?? [])->map(function ($item) use ($receivedByItem) {
                $packed = max(0, (float) ($item->packed_weight ?? $item->total_weight ?? 0));
                $received = max(0, (float) ($receivedByItem->get((int) $item->id)['received_weight'] ?? $packed));

                return [
                    'variant_id' => (int) $item->product_variant_id,
                    'weight' => max(0, $packed - $received),
                    'fallback_weight' => $packed,
                ];
            });
            $lossMaterials = $materials->filter(fn ($row) => $row['weight'] > 0);
            if ($lossMaterials->isEmpty()) {
                $lossMaterials = $materials->map(fn ($row) => [
                    'variant_id' => $row['variant_id'],
                    'weight' => $row['fallback_weight'],
                ])->filter(fn ($row) => $row['weight'] > 0);
            }

            [$minPrice, $lossValue] = $this->valueLossByMaterials(
                $lossMaterials,
                (float) $transfer->weight_loss,
                $occurredAt,
                $priceRules
            );

            $events->push([
                'key' => 'transfer-'.$transfer->id,
                'occurred_at' => $occurredAt,
                'stage_key' => 'transfer',
                'stage' => 'Điều chuyển kho',
                'order_id' => $transfer->order_id,
                'order_label' => $this->orderLabel($transfer->order),
                'customer_name' => $transfer->order?->customer?->name ?? '—',
                'location' => ($transfer->sourceWarehouse?->name ?? '—').' → '.($transfer->targetWarehouse?->name ?? '—'),
                'product_name' => $materials->pluck('variant_id')->map(fn ($id) => $this->variantName($variants->get($id)))->unique()->implode(', ') ?: '—',
                'actor_name' => $transfer->receiver?->name ?? '—',
                'input_weight' => (float) $transfer->packed_total_weight,
                'output_weight' => (float) $transfer->received_total_weight,
                'loss_weight' => (float) $transfer->weight_loss,
                'min_price' => $minPrice,
                'loss_value' => $lossValue,
            ]);
        }

        foreach ($returnItems as $item) {
            $occurredAt = $item->weight_confirmed_at;
            $variantId = (int) $item->product_variant_id;
            $minPrice = $this->minPriceAt($variantId, $occurredAt, $priceRules);
            $order = $item->orderReturn?->order;

            $events->push([
                'key' => 'return-'.$item->id,
                'occurred_at' => $occurredAt,
                'stage_key' => 'return',
                'stage' => 'Nhận hàng trả',
                'order_id' => $order?->id,
                'order_label' => $this->orderLabel($order),
                'customer_name' => $order?->customer?->name ?? '—',
                'location' => $item->orderReturn?->warehouse?->name ?? '—',
                'product_name' => $this->variantName($item->productVariant),
                'actor_name' => $item->orderReturn?->warehouseConfirmer?->name ?? '—',
                'input_weight' => (float) $item->original_weight,
                'output_weight' => (float) $item->received_weight,
                'loss_weight' => (float) $item->weight_loss,
                'min_price' => $minPrice,
                'loss_value' => round((float) $item->weight_loss * $minPrice, 2),
            ]);
        }

        return $events;
    }

    private function valueLossByMaterials(Collection $materials, float $lossWeight, Carbon $occurredAt, Collection $priceRules): array
    {
        $totalWeight = (float) $materials->sum('weight');
        if ($lossWeight <= 0 || $totalWeight <= 0) {
            return [0.0, 0.0];
        }

        $weightedPrice = (float) $materials->sum(function ($material) use ($occurredAt, $priceRules) {
            return (float) $material['weight']
                * $this->minPriceAt((int) $material['variant_id'], $occurredAt, $priceRules);
        }) / $totalWeight;

        return [round($weightedPrice, 2), round($lossWeight * $weightedPrice, 2)];
    }

    private function minPriceAt(int $variantId, Carbon $occurredAt, Collection $priceRules): float
    {
        $date = $occurredAt->toDateString();
        $rule = collect($priceRules->get($variantId, collect()))->first(function (ProductPriceRule $rule) use ($date, $occurredAt) {
            return (! $rule->created_at || $rule->created_at->lte($occurredAt))
                && (! $rule->start_date || $rule->start_date <= $date)
                && (! $rule->end_date || $rule->end_date >= $date);
        });

        return max(0, (float) ($rule?->min_price ?? 0));
    }

    private function containsSearchText(string $value, string $search): bool
    {
        return mb_stripos($value, $search) !== false;
    }

    private function variantName(?ProductVariant $variant): string
    {
        if (! $variant) {
            return 'Sản phẩm không xác định';
        }

        return trim(($variant->product?->name ?? 'Sản phẩm').' '.($variant->name ?: ''));
    }

    private function orderLabel(?Order $order): string
    {
        return $order ? ($order->code ?: ('#'.$order->id)) : 'Không gắn đơn';
    }

    private function resolveRange(Request $request): array
    {
        $range = (string) $request->input('range', 'month');
        $today = Carbon::today();

        $from = match ($range) {
            'day' => $today->copy()->startOfDay(),
            'week' => $today->copy()->startOfWeek(),
            'year' => $today->copy()->startOfYear(),
            'custom' => $request->filled('from_date')
                ? Carbon::parse((string) $request->input('from_date'))->startOfDay()
                : $today->copy()->startOfMonth(),
            default => $today->copy()->startOfMonth(),
        };

        $to = match ($range) {
            'day' => $today->copy()->endOfDay(),
            'week' => $today->copy()->endOfWeek(),
            'year' => $today->copy()->endOfYear(),
            'custom' => $request->filled('to_date')
                ? Carbon::parse((string) $request->input('to_date'))->endOfDay()
                : $today->copy()->endOfDay(),
            default => $today->copy()->endOfMonth(),
        };

        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        $rangeLabel = match ($range) {
            'day' => 'Theo ngày',
            'week' => 'Theo tuần',
            'year' => 'Theo năm',
            'custom' => 'Tùy chọn',
            default => 'Theo tháng',
        };

        return [$from, $to, $rangeLabel];
    }

    private function resolveGroupBy(Request $request): string
    {
        $groupBy = (string) $request->input('group_by', 'week');

        if (! in_array($groupBy, ['day', 'week', 'month', 'quarter', 'year'], true)) {
            $groupBy = 'week';
        }

        return $groupBy;
    }

    private function periodExpression(string $column, string $groupBy): string
    {
        return match ($groupBy) {
            'day' => "DATE({$column})",
            'week' => "DATE_FORMAT({$column}, '%x-W%v')",
            'month' => "DATE_FORMAT({$column}, '%Y-%m')",
            'quarter' => "CONCAT(YEAR({$column}), '-Q', QUARTER({$column}))",
            'year' => "DATE_FORMAT({$column}, '%Y')",
            default => "DATE_FORMAT({$column}, '%x-W%v')",
        };
    }

    private function formatPeriodLabel(string $periodKey, string $groupBy): string
    {
        return match ($groupBy) {
            'day' => Carbon::parse($periodKey)->format('d/m'),
            'week' => str_replace('-', ' ', $periodKey),
            'month' => Carbon::createFromFormat('Y-m', $periodKey)->format('m/Y'),
            'quarter' => preg_match('/^(\d{4})-Q([1-4])$/', $periodKey, $matches)
                ? ('Q'.$matches[2].'/'.$matches[1])
                : $periodKey,
            'year' => $periodKey,
            default => $periodKey,
        };
    }

    private function buildPriceAndVolumeTrend(Carbon $from, Carbon $to, string $groupBy): array
    {
        $pricePeriodExpr = $this->periodExpression('applied_at', $groupBy);
        $volumePeriodExpr = $this->periodExpression('orders.created_at', $groupBy);

        $priceRows = ProductPriceLog::query()
            ->selectRaw("{$pricePeriodExpr} as period_key")
            ->selectRaw('MIN(applied_at) as period_start')
            ->selectRaw('AVG(new_price) as avg_price')
            ->selectRaw('COUNT(*) as change_count')
            ->whereBetween('applied_at', [$from, $to])
            ->groupBy('period_key')
            ->orderBy('period_start')
            ->get();

        $volumeRows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->selectRaw("{$volumePeriodExpr} as period_key")
            ->selectRaw('MIN(orders.created_at) as period_start')
            ->selectRaw('SUM(order_items.quantity) as total_qty')
            ->whereBetween('orders.created_at', [$from, $to])
            ->whereNotIn('orders.status', ['cancelled', 'rejected'])
            ->groupBy('period_key')
            ->orderBy('period_start')
            ->get();

        $priceMap = $priceRows->keyBy('period_key');
        $volumeMap = $volumeRows->keyBy('period_key');

        // Chart should represent each price-change milestone.
        $periodKeys = $priceRows->pluck('period_key')->unique()->sort()->values();

        if ($periodKeys->isEmpty()) {
            // Fallback: when no price-change record exists in range, still show volume trend.
            $periodKeys = $volumeRows->pluck('period_key')->unique()->sort()->values();
        }

        $labels = [];
        $avgPrices = [];
        $priceChanges = [];
        $quantities = [];

        foreach ($periodKeys as $periodKey) {
            $labels[] = $this->formatPeriodLabel((string) $periodKey, $groupBy);
            $avgPrices[] = (float) ($priceMap[$periodKey]->avg_price ?? 0);
            $priceChanges[] = (int) ($priceMap[$periodKey]->change_count ?? 0);
            $quantities[] = (int) ($volumeMap[$periodKey]->total_qty ?? 0);
        }

        return [
            'group_by' => $groupBy,
            'labels' => $labels,
            'avg_prices' => $avgPrices,
            'price_changes' => $priceChanges,
            'quantities' => $quantities,
            'summary' => [
                'total_price_changes' => (int) $priceRows->sum('change_count'),
                'total_quantity' => (int) $volumeRows->sum('total_qty'),
                'avg_price_whole_period' => (float) $priceRows->avg('avg_price'),
            ],
        ];
    }

    private function buildOverview(Carbon $from, Carbon $to): array
    {
        $totalOrders = (int) Order::query()->whereBetween('created_at', [$from, $to])->count();
        $completedOrders = (int) Order::query()->whereBetween('created_at', [$from, $to])->whereIn('status', ['completed', 'delivered'])->count();
        $cancelledOrders = (int) Order::query()->whereBetween('created_at', [$from, $to])->whereIn('status', ['cancelled', 'rejected'])->count();
        $returningOrders = (int) Order::query()->whereBetween('created_at', [$from, $to])->whereIn('status', ['returning', 'returned', 'returned_completed'])->count();

        $grossRevenue = (float) Order::query()->whereBetween('created_at', [$from, $to])->sum('total');

        $income = (float) Transaction::query()->whereBetween('created_at', [$from, $to])->where('type', 'payment')->sum('amount');
        $refund = (float) Transaction::query()->whereBetween('created_at', [$from, $to])->where('type', 'refund')->sum('amount');

        $debtTotal = 0;
        if (Schema::hasColumn('orders', 'amount_due')) {
            $debtTotal = (float) Order::query()->whereBetween('created_at', [$from, $to])->where('amount_due', '>', 0)->sum('amount_due');
        }

        $completionRate = $totalOrders > 0 ? round(($completedOrders / $totalOrders) * 100, 1) : 0;

        $lowStockCount = (int) Inventory::query()
            ->where('quantity', '>', 0)
            ->whereRaw('quantity <= COALESCE(low_stock_threshold, 5)')
            ->count();

        $outOfStockCount = (int) Inventory::query()->where('quantity', '<=', 0)->count();

        return [
            'total_orders' => $totalOrders,
            'completed_orders' => $completedOrders,
            'cancelled_orders' => $cancelledOrders,
            'returning_orders' => $returningOrders,
            'gross_revenue' => $grossRevenue,
            'net_revenue' => $income - $refund,
            'debt_total' => $debtTotal,
            'completion_rate' => $completionRate,
            'low_stock_count' => $lowStockCount,
            'out_of_stock_count' => $outOfStockCount,
            'active_customers' => (int) Customer::query()->whereHas('orders', function ($q) use ($from, $to) {
                $q->whereBetween('created_at', [$from, $to]);
            })->count(),
            'total_warehouses' => (int) Warehouse::count(),
        ];
    }

    private function buildSalesTop(Carbon $from, Carbon $to, int $limit)
    {
        return Order::query()
            ->select('user_id', DB::raw('COUNT(*) as total_orders'), DB::raw('SUM(total) as total_amount'))
            ->whereNotNull('user_id')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('user_id')
            ->with('user:id,name')
            ->orderByDesc('total_amount')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $row->name = $row->user?->name ?? 'N/A';

                return $row;
            });
    }

    private function buildCustomerTop(Carbon $from, Carbon $to, int $limit)
    {
        return Order::query()
            ->select('customer_id', DB::raw('COUNT(*) as total_orders'), DB::raw('SUM(total) as total_amount'))
            ->whereNotNull('customer_id')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('customer_id')
            ->with('customer:id,name,phone')
            ->orderByDesc('total_amount')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $row->name = $row->customer?->name ?? 'N/A';
                $row->phone = $row->customer?->phone ?? '-';

                return $row;
            });
    }

    private function buildShipperTop(Carbon $from, Carbon $to, int $limit)
    {
        return Order::query()
            ->select('shipper_id', DB::raw('COUNT(*) as total_orders'))
            ->selectRaw("SUM(CASE WHEN status IN ('completed', 'delivered') THEN 1 ELSE 0 END) as success_orders")
            ->whereNotNull('shipper_id')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('shipper_id')
            ->with('shipper:id,name')
            ->orderByDesc('total_orders')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                $row->name = $row->shipper?->name ?? 'N/A';
                $row->success_rate = ((int) $row->total_orders) > 0
                    ? round(((int) $row->success_orders / (int) $row->total_orders) * 100, 1)
                    : 0;

                return $row;
            });
    }

    private function buildAlerts(array $overview): array
    {
        $alerts = [];

        if ($overview['debt_total'] > 50000000) {
            $alerts[] = [
                'level' => 'high',
                'title' => 'Công nợ vượt ngưỡng an toàn',
                'description' => 'Tổng công nợ đang vượt 50 triệu, cần kế hoạch thu hồi ưu tiên.',
            ];
        }

        if ($overview['completion_rate'] < 70) {
            $alerts[] = [
                'level' => 'high',
                'title' => 'Tỷ lệ hoàn tất đơn thấp',
                'description' => 'Tỷ lệ hoàn tất dưới 70%, cần rà soát quy trình bán hàng và vận hành.',
            ];
        }

        if ($overview['returning_orders'] > 0 && $overview['total_orders'] > 0) {
            $returnRate = round(($overview['returning_orders'] / $overview['total_orders']) * 100, 1);
            if ($returnRate >= 10) {
                $alerts[] = [
                    'level' => 'medium',
                    'title' => 'Tỷ lệ hoàn/trả tăng cao',
                    'description' => 'Đơn hoàn/trả đạt '.$returnRate.'%, cần kiểm tra nguyên nhân chất lượng hoặc vận chuyển.',
                ];
            }
        }

        if ($overview['out_of_stock_count'] > 0) {
            $alerts[] = [
                'level' => 'medium',
                'title' => 'Có SKU đã hết hàng',
                'description' => 'Hiện có '.number_format($overview['out_of_stock_count']).' SKU hết hàng, cần ưu tiên nhập kho.',
            ];
        }

        if (empty($alerts)) {
            $alerts[] = [
                'level' => 'low',
                'title' => 'Không có cảnh báo nghiêm trọng',
                'description' => 'Các chỉ số hiện tại đang trong ngưỡng theo dõi bình thường.',
            ];
        }

        return $alerts;
    }

    public function weeklyReport(Request $request)
    {
        $request->validate([
            'month'=>'nullable|date_format:Y-m', 'month_week'=>'nullable|integer|min:1|max:5',
            'week'=>'nullable|date_format:Y-m-d',
        ]);
        $selectedDate=$request->filled('week') ? Carbon::parse($request->week) : Carbon::today();
        $selectedMonth=$request->filled('month') ? Carbon::createFromFormat('!Y-m',$request->month) : $selectedDate->copy()->startOfMonth();
        $monthMode=$request->filled('month') || $request->filled('month_week');
        $selectedMonthWeek=$monthMode ? (int)$request->input('month_week',1) : null;
        if($monthMode){
            $firstDay=($selectedMonthWeek-1)*7+1;
            abort_if($firstDay>$selectedMonth->daysInMonth,422,'Tháng đã chọn không có tuần này.');
            $startOfWeek=$selectedMonth->copy()->day($firstDay)->startOfDay();
            $endOfWeek=$selectedMonth->copy()->day(min($firstDay+6,$selectedMonth->daysInMonth))->endOfDay();
        }else{
            $startOfWeek=$selectedDate->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $endOfWeek=$selectedDate->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        }
        $previousStart=$startOfWeek->copy()->subWeek();
        $previousEnd=$endOfWeek->copy()->subWeek();
        $days=[]; $dayDates=[];
        for($date=$startOfWeek->copy();$date->lte($endOfWeek);$date->addDay()){
            $label=$this->weekdayLabel($date->toDateString());
            $days[]=$label; $dayDates[$label]=$date->format('d/m');
        }
        $monthWeeks=[];
        for($number=1;$number<=5;$number++){
            $first=($number-1)*7+1;
            if($first>$selectedMonth->daysInMonth) break;
            $monthWeeks[]=['number'=>$number,'label'=>'Tuần '.$number.' ('.$first.'–'.min($first+6,$selectedMonth->daysInMonth).'/'.$selectedMonth->format('m').')'];
        }
        $validOrderStatuses = [
            Order::STATUS_COMPLETED,
            Order::STATUS_DELIVERED,
        ];

        $currentProductRows = $this->weeklyProductRows($startOfWeek, $endOfWeek, $validOrderStatuses);
        $previousProductRows = $this->weeklyProductRows($previousStart, $previousEnd, $validOrderStatuses);
        $previousProductTotals = $previousProductRows
            ->groupBy('product_key')
            ->map(fn ($rows) => [
                'quantity' => (float) $rows->sum('quantity'),
                'revenue' => (float) $rows->sum('revenue'),
            ]);

        $weeklyData = [];
        foreach ($currentProductRows->groupBy('product_key') as $productKey => $rows) {
            $firstRow = $rows->first();
            $productData = array_fill_keys($days, 0.0);

            foreach ($rows as $row) {
                $dayLabel = $this->weekdayLabel((string) $row->day_key);
                $productData[$dayLabel] = (float) $row->quantity;
            }

            $currentQuantity = (float) $rows->sum('quantity');
            $currentRevenue = (float) $rows->sum('revenue');
            $previousQuantity = (float) ($previousProductTotals[$productKey]['quantity'] ?? 0);
            $previousRevenue = (float) ($previousProductTotals[$productKey]['revenue'] ?? 0);

            $weeklyData[(string) $firstRow->product_name] = array_merge($productData, [
                'total' => $currentQuantity,
                'revenue' => $currentRevenue,
                'previous_total' => $previousQuantity,
                'previous_revenue' => $previousRevenue,
                'change_percent' => $this->percentChange($currentQuantity, $previousQuantity),
                'revenue_change_percent' => $this->percentChange($currentRevenue, $previousRevenue),
            ]);
        }

        uasort($weeklyData, fn ($a, $b) => ($b['revenue'] <=> $a['revenue']) ?: ($b['total'] <=> $a['total']));
        $variantWeeklyData = $weeklyData;
        uasort($variantWeeklyData, fn ($a, $b) => ($b['total'] <=> $a['total']) ?: ($b['revenue'] <=> $a['revenue']));

        $currentDailyRows = $this->weeklyDailyRows($startOfWeek, $endOfWeek, $validOrderStatuses)->keyBy('day_key');
        $previousDailyRows = $this->weeklyDailyRows($previousStart, $previousEnd, $validOrderStatuses)->keyBy('day_key');

        $dailyRevenue = [];
        $dailyQuantity = [];
        $previousDailyRevenue = [];
        $previousDailyQuantity = [];
        foreach ($days as $index => $day) {
            $currentDateKey = $startOfWeek->copy()->addDays($index)->toDateString();
            $previousDateKey = $previousStart->copy()->addDays($index)->toDateString();

            $dailyRevenue[$day] = (float) ($currentDailyRows[$currentDateKey]->revenue ?? 0);
            $dailyQuantity[$day] = (float) ($currentDailyRows[$currentDateKey]->quantity ?? 0);
            $previousDailyRevenue[$day] = (float) ($previousDailyRows[$previousDateKey]->revenue ?? 0);
            $previousDailyQuantity[$day] = (float) ($previousDailyRows[$previousDateKey]->quantity ?? 0);
        }

        $totalRevenue = array_sum($dailyRevenue);
        $previousRevenue = array_sum($previousDailyRevenue);
        $totalQuantity = array_sum($dailyQuantity);
        $previousQuantity = array_sum($previousDailyQuantity);

        $currentOrderStats = $this->weeklyOrderStats($startOfWeek, $endOfWeek, $validOrderStatuses);
        $previousOrderStats = $this->weeklyOrderStats($previousStart, $previousEnd, $validOrderStatuses);

        $summary = [
            'revenue' => [
                'current' => $totalRevenue,
                'previous' => $previousRevenue,
                'change_percent' => $this->percentChange($totalRevenue, $previousRevenue),
            ],
            'quantity' => [
                'current' => $totalQuantity,
                'previous' => $previousQuantity,
                'change_percent' => $this->percentChange($totalQuantity, $previousQuantity),
            ],
            'orders' => [
                'current' => (int) $currentOrderStats->order_count,
                'previous' => (int) $previousOrderStats->order_count,
                'change_percent' => $this->percentChange((float) $currentOrderStats->order_count, (float) $previousOrderStats->order_count),
            ],
            'average_order_value' => [
                'current' => (int) $currentOrderStats->order_count > 0 ? $totalRevenue / (int) $currentOrderStats->order_count : 0,
                'previous' => (int) $previousOrderStats->order_count > 0 ? $previousRevenue / (int) $previousOrderStats->order_count : 0,
                'change_percent' => $this->percentChange(
                    (int) $currentOrderStats->order_count > 0 ? $totalRevenue / (int) $currentOrderStats->order_count : 0,
                    (int) $previousOrderStats->order_count > 0 ? $previousRevenue / (int) $previousOrderStats->order_count : 0
                ),
            ],
        ];

        $chartData = [
            'labels' => $days,
            'revenue' => array_values($dailyRevenue),
            'previousRevenue' => array_values($previousDailyRevenue),
            'quantity' => array_values($dailyQuantity),
            'previousQuantity' => array_values($previousDailyQuantity),
        ];

        $period = [
            'selected' => $startOfWeek->toDateString(),
            'current_label' => $startOfWeek->format('d/m/Y').' - '.$endOfWeek->format('d/m/Y'),
            'previous_label' => $previousStart->format('d/m/Y').' - '.$previousEnd->format('d/m/Y'),
        ];

        return view('ceo.weekly_report', compact(
            'weeklyData',
            'dailyRevenue',
            'dailyQuantity',
            'previousDailyRevenue',
            'previousDailyQuantity',
            'totalRevenue',
            'totalQuantity',
            'variantWeeklyData',
            'summary',
            'chartData',
            'period', 'days', 'dayDates', 'selectedMonth', 'selectedMonthWeek', 'monthWeeks'
        ));
    }

    private function weeklyProductRows(Carbon $from, Carbon $to, array $statuses)
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->whereIn('orders.status', $statuses)
            ->selectRaw("COALESCE(CONCAT('variant:', order_items.product_variant_id), CONCAT('product:', order_items.product_id), 'unknown') as product_key")
            ->selectRaw("CONCAT(COALESCE(products.name, 'Sản phẩm không xác định'), COALESCE(CONCAT(' - ', NULLIF(product_variants.name, '')), COALESCE(CONCAT(' - ', NULLIF(product_variants.sku, '')), ''))) as product_name")
            ->selectRaw('DATE(orders.created_at) as day_key')
            ->selectRaw('SUM(COALESCE(order_items.quantity, 0)) as quantity')
            ->selectRaw('SUM(COALESCE(order_items.total, COALESCE(order_items.quantity, 0) * COALESCE(order_items.price, 0), 0)) as revenue')
            ->groupBy('product_key', 'product_name', 'day_key')
            ->orderByDesc('revenue')
            ->get();
    }

    private function weeklyDailyRows(Carbon $from, Carbon $to, array $statuses)
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->whereIn('orders.status', $statuses)
            ->selectRaw('DATE(orders.created_at) as day_key')
            ->selectRaw('SUM(COALESCE(order_items.quantity, 0)) as quantity')
            ->selectRaw('SUM(COALESCE(order_items.total, COALESCE(order_items.quantity, 0) * COALESCE(order_items.price, 0), 0)) as revenue')
            ->groupBy('day_key')
            ->get();
    }

    private function weeklyOrderStats(Carbon $from, Carbon $to, array $statuses): object
    {
        return Order::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', $statuses)
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('SUM(COALESCE(total, 0)) as revenue')
            ->first() ?? (object) ['order_count' => 0, 'revenue' => 0];
    }

    private function weekdayLabel(string $date): string
    {
        return match (Carbon::parse($date)->dayOfWeekIso) {
            1 => 'T2',
            2 => 'T3',
            3 => 'T4',
            4 => 'T5',
            5 => 'T6',
            6 => 'T7',
            default => 'CN',
        };
    }

    private function percentChange(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.00001) {
            return abs($current) < 0.00001 ? 0.0 : null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    public function weeklyCustomerReport(Request $request)
    {
        // Tính tuần hiện tại (từ thứ 2 đến chủ nhật)
        $now = Carbon::now();
        $startOfWeek = $now->copy()->startOfWeek(Carbon::MONDAY);
        $endOfWeek = $now->copy()->endOfWeek(Carbon::SUNDAY);

        // Dữ liệu mẫu khách hàng - thay thế bằng logic thực tế
        $customerWeeklyData = [
            'Công ty TNHH ABC' => [
                'T2' => 2500000,
                'T3' => 1800000,
                'T4' => 3200000,
                'T5' => 4100000,
                'T6' => 2800000,
                'T7' => 3500000,
                'CN' => 5200000,
                'total' => 23100000,
            ],
            'Cửa hàng XYZ' => [
                'T2' => 1200000,
                'T3' => 1500000,
                'T4' => 800000,
                'T5' => 2200000,
                'T6' => 1900000,
                'T7' => 2600000,
                'CN' => 3100000,
                'total' => 13300000,
            ],
            'Siêu thị DEF' => [
                'T2' => 3500000,
                'T3' => 4200000,
                'T4' => 3800000,
                'T5' => 5100000,
                'T6' => 4600000,
                'T7' => 5800000,
                'CN' => 7200000,
                'total' => 34200000,
            ],
            'Khách lẻ Online' => [
                'T2' => 800000,
                'T3' => 950000,
                'T4' => 1200000,
                'T5' => 1400000,
                'T6' => 1100000,
                'T7' => 1600000,
                'CN' => 2100000,
                'total' => 9150000,
            ],
        ];

        // Tính tổng doanh thu theo ngày
        $dailyRevenue = [];
        $totalRevenue = 0;
        $days = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'];

        foreach ($days as $day) {
            $dailyRevenue[$day] = 0;
            foreach ($customerWeeklyData as $customerName => $customerData) {
                $dailyRevenue[$day] += $customerData[$day] ?? 0;
            }
            $totalRevenue += $dailyRevenue[$day];
        }

        $totalCustomers = count($customerWeeklyData);
        $avgDailyRevenue = $totalRevenue / 7;

        return view('ceo.weekly_customer_report', compact('customerWeeklyData', 'dailyRevenue', 'totalRevenue', 'totalCustomers', 'avgDailyRevenue'));
    }

    public function financialReports(Request $request)
    {
        [$from, $to, $rangeLabel] = $this->resolveRange($request);

        $revenue = (float) Order::query()->whereBetween('created_at', [$from, $to])->sum('total');

        $received = (float) Transaction::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', Transaction::STATUS_APPROVED)
            ->where('type', 'payment')
            ->sum('amount');

        $cost = (float) Transaction::query()
            ->whereBetween('created_at', [$from, $to])
            ->where('status', Transaction::STATUS_APPROVED)
            ->whereIn('type', ['refund', 'expense'])
            ->sum('amount');

        $profit = $received - $cost;

        $series = Transaction::query()
            ->selectRaw('DATE(created_at) as day_key')
            ->selectRaw("SUM(CASE WHEN type = 'payment' THEN amount ELSE 0 END) as income")
            ->selectRaw("SUM(CASE WHEN type IN ('refund', 'expense') THEN amount ELSE 0 END) as expense")
            ->whereBetween('created_at', [$from, $to])
            ->where('status', Transaction::STATUS_APPROVED)
            ->groupBy('day_key')
            ->orderBy('day_key')
            ->get();

        $accountFilterId = $request->input('account_id');
        $catStatsQuery = Transaction::query()
            ->with([
                'transactionCategory:id,code,name,flow_direction',
                'customer:id,name',
                'account:id,name,type',
            ])
            ->whereBetween('created_at', [$from, $to])
            ->where('status', Transaction::STATUS_APPROVED)
            ->whereNotNull('transaction_category_id');

        if ($accountFilterId) {
            $catStatsQuery->where('account_id', $accountFilterId);
        }

        $allTransactionsByCategory = $catStatsQuery->get();

        $catStats = collect();
        foreach ($allTransactionsByCategory->groupBy('transaction_category_id') as $transactions) {
            $totalAmount = $transactions->sum('amount');
            $totalCount = $transactions->count();

            $customers = $transactions
                ->filter(fn ($t) => $t->customer_id)
                ->map(fn ($t) => ['id' => $t->customer_id, 'name' => $t->customer?->name ?? 'N/A'])
                ->unique('id')
                ->values();

            $accounts = $transactions
                ->filter(fn ($t) => $t->account_id)
                ->map(fn ($t) => ['id' => $t->account_id, 'name' => $t->account?->name ?? 'N/A', 'type' => $t->account?->type ?? 'N/A'])
                ->unique('id')
                ->values();

            $catStats->push((object) [
                'transaction_category_id' => $transactions->first()?->transaction_category_id,
                'transactionCategory' => $transactions->first()?->transactionCategory,
                'total_count' => $totalCount,
                'total_amount' => $totalAmount,
                'customers' => $customers,
                'accounts' => $accounts,
            ]);
        }

        $catStats = $catStats->sortByDesc('total_amount')->values();

        $accounts = \App\Models\Account::active()->orderBy('name')->get(['id', 'name', 'type']);

        return view('ceo.financial_reports', compact(
            'revenue', 'received', 'cost', 'profit',
            'series', 'from', 'to', 'rangeLabel',
            'catStats', 'accounts', 'accountFilterId'
        ));
    }

    public function dailySales(Request $request)
    {
        $fromDate = (string) $request->input('from_date', now()->toDateString());
        $toDate = (string) $request->input('to_date', now()->toDateString());
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $saleId = (int) $request->input('sale_id', 0);
        $customerId = (int) $request->input('customer_id', 0);
        $sort = (string) $request->input('sort', 'date_desc');

        $allowedPerPage = [10, 20, 40, 50, 100, 200];
        $perPage = (int) $request->input('per_page', 40);
        if (! in_array($perPage, $allowedPerPage, true)) {
            $perPage = 40;
        }

        // Sub-query: one approved adjustment item per order_item (latest id wins)
        $approvedAdjSub = DB::table('order_adjustment_items as oai_s')
            ->join('order_adjustments as oa_s', function ($j) {
                $j->on('oa_s.id', '=', 'oai_s.order_adjustment_id')
                    ->where('oa_s.status', '=', OrderAdjustment::STATUS_APPROVED);
            })
            ->selectRaw('oai_s.order_item_id, MAX(oai_s.id) as adj_item_id')
            ->groupBy('oai_s.order_item_id');

        $makeBase = function () use ($approvedAdjSub, $from, $to, $saleId, $customerId) {
            return DB::table('order_items')
                ->join('orders', 'order_items.order_id', '=', 'orders.id')
                ->join('products', 'order_items.product_id', '=', 'products.id')
                ->leftJoin('product_variants', 'order_items.product_variant_id', '=', 'product_variants.id')
                ->leftJoin('customers', 'orders.customer_id', '=', 'customers.id')
                ->leftJoin('users', 'orders.user_id', '=', 'users.id')
                ->leftJoin('accounting_reconciliations as ar', 'ar.order_id', '=', 'orders.id')
                ->leftJoinSub($approvedAdjSub, 'adj_max', 'adj_max.order_item_id', '=', 'order_items.id')
                ->leftJoin('order_adjustment_items as adj', 'adj.id', '=', 'adj_max.adj_item_id')
                ->whereBetween('orders.created_at', [$from, $to])
                ->when($saleId > 0, fn ($q) => $q->where('orders.user_id', $saleId))
                ->when($customerId > 0, fn ($q) => $q->where('orders.customer_id', $customerId));
        };

        // ── Paginated list ────────────────────────────────────────────
        $billableWeight = \App\Support\AccountingChargeAmounts::weightSql();
        $listQ = $makeBase()->select([
            'order_items.id',
            'orders.id as order_id_val',
            'orders.created_at as order_date',
            'orders.code as order_code',
            'orders.daily_sequence',
            'orders.status as order_status',
            'ar.status as reconciliation_status',
            'ar.recognized_revenue',
            'products.id as product_id',
            'products.name as product_name',
            'products.unit as product_unit',
            DB::raw("COALESCE(product_variants.size, '') as variant_size"),
            DB::raw("COALESCE(product_variants.name, '') as variant_name"),
            'customers.name as customer_name',
            DB::raw("COALESCE(customers.customer_code, '') as customer_code"),
            'users.name as sale_name',
            'order_items.quantity',
            'order_items.price',
            'order_items.total',
            'order_items.total_weight',
            'order_items.is_priced_by_kg',
            DB::raw('COALESCE(adj.adjusted_quantity, order_items.quantity) as eff_qty'),
            DB::raw('COALESCE(adj.adjusted_price,    order_items.price)    as eff_price'),
            DB::raw('COALESCE(adj.adjusted_weight,   order_items.total_weight) as eff_weight'),
            DB::raw('CASE WHEN adj.id IS NOT NULL THEN 1 ELSE 0 END as has_adj'),
            DB::raw('CASE WHEN adj.id IS NOT NULL THEN
                        CASE WHEN order_items.is_priced_by_kg = 1
                            THEN COALESCE(adj.adjusted_weight, order_items.total_weight) * COALESCE(adj.adjusted_price, order_items.price)
                            ELSE COALESCE(adj.adjusted_quantity, order_items.quantity)   * COALESCE(adj.adjusted_price, order_items.price)
                        END
                     ELSE order_items.total END as eff_total'),
            DB::raw("CASE
                WHEN ar.status = 'confirmed' AND orders.status NOT IN ('cancelled','rejected','returned','returning','returned_completed')
                    THEN COALESCE(order_items.packed_quantity, adj.adjusted_quantity, order_items.quantity)
                ELSE 0 END as actual_qty"),
            DB::raw("CASE
                WHEN ar.status = 'confirmed' AND orders.status NOT IN ('cancelled','rejected','returned','returning','returned_completed')
                    THEN COALESCE(({$billableWeight}), 0)
                ELSE 0 END as actual_weight"),
            DB::raw("CASE
                WHEN ar.status = 'confirmed' AND orders.status NOT IN ('cancelled','rejected','returned','returning','returned_completed')
                    THEN CASE WHEN order_items.is_priced_by_kg = 1
                        THEN COALESCE(({$billableWeight}), 0) * COALESCE(adj.adjusted_price, order_items.price)
                        ELSE COALESCE(order_items.packed_quantity, adj.adjusted_quantity, order_items.quantity) * COALESCE(adj.adjusted_price, order_items.price)
                    END
                ELSE 0 END as actual_total"),
        ]);

        match ($sort) {
            'date_asc' => $listQ->orderBy('orders.created_at'),
            'product_asc' => $listQ->orderBy('products.name')->orderByDesc('orders.created_at'),
            'product_desc' => $listQ->orderByDesc('products.name')->orderByDesc('orders.created_at'),
            'amount_asc' => $listQ->orderBy('order_items.total')->orderByDesc('orders.created_at'),
            'amount_desc' => $listQ->orderByDesc('order_items.total')->orderByDesc('orders.created_at'),
            'qty_asc' => $listQ->orderBy('order_items.quantity')->orderByDesc('orders.created_at'),
            'qty_desc' => $listQ->orderByDesc('order_items.quantity')->orderByDesc('orders.created_at'),
            'weight_asc' => $listQ->orderBy('order_items.total_weight')->orderByDesc('orders.created_at'),
            'weight_desc' => $listQ->orderByDesc('order_items.total_weight')->orderByDesc('orders.created_at'),
            default => $listQ->orderByDesc('orders.created_at'),
        };

        $items = $listQ->paginate($perPage)->appends($request->query());

        // ── Grand summary (all pages) ──────────────────────────────────
        $effTotalExpr = 'CASE WHEN adj.id IS NOT NULL THEN
            CASE WHEN order_items.is_priced_by_kg = 1
                THEN COALESCE(adj.adjusted_weight, order_items.total_weight) * COALESCE(adj.adjusted_price, order_items.price)
                ELSE COALESCE(adj.adjusted_quantity, order_items.quantity)   * COALESCE(adj.adjusted_price, order_items.price)
            END
         ELSE order_items.total END';

        $summary = $makeBase()->selectRaw("
            COUNT(DISTINCT order_items.id)                                                          as item_count,
            COUNT(DISTINCT order_items.order_id)                                                    as order_count,
            SUM(COALESCE(adj.adjusted_quantity,  order_items.quantity))                             as grand_qty,
            SUM(CASE WHEN LOWER(COALESCE(products.unit, 'cai')) IN ('bo','bộ','cai','cái') THEN 0 ELSE COALESCE(adj.adjusted_weight, order_items.total_weight) END) as grand_weight,
            SUM({$effTotalExpr})                                                                     as grand_total
        ")->first();

        $summary->actual_total = (float) DB::table('orders')
            ->join('accounting_reconciliations as ar', 'ar.order_id', '=', 'orders.id')
            ->where('ar.status', 'confirmed')
            ->whereBetween('orders.created_at', [$from, $to])
            ->when($saleId > 0, fn ($query) => $query->where('orders.user_id', $saleId))
            ->when($customerId > 0, fn ($query) => $query->where('orders.customer_id', $customerId))
            ->sum('ar.recognized_revenue');

        $orderCostSummary = DB::table('orders')
            ->whereBetween('orders.created_at', [$from, $to])
            ->when($saleId > 0, fn ($query) => $query->where('orders.user_id', $saleId))
            ->when($customerId > 0, fn ($query) => $query->where('orders.customer_id', $customerId))
            ->selectRaw('COALESCE(SUM(orders.total_discount), 0) as total_discount')
            ->selectRaw('COALESCE(SUM(orders.shipping_fee), 0) as total_shipping_fee')
            ->first();
        $summary->total_discount = (float) ($orderCostSummary->total_discount ?? 0);
        $summary->total_shipping_fee = (float) ($orderCostSummary->total_shipping_fee ?? 0);

        // ── Product stats ──────────────────────────────────────────────
        $productStats = $makeBase()->select([
            'products.id as product_id',
            'products.name as product_name',
            'products.unit as product_unit',
            DB::raw('SUM(COALESCE(adj.adjusted_quantity,  order_items.quantity))         as total_qty'),
            DB::raw('SUM(COALESCE(adj.adjusted_weight,    order_items.total_weight))     as total_weight'),
            DB::raw("SUM({$effTotalExpr})                                                as total_amount"),
            DB::raw("SUM(CASE WHEN ar.status = 'confirmed' AND orders.status NOT IN ('cancelled','rejected','returned','returning','returned_completed') THEN COALESCE(order_items.packed_quantity, adj.adjusted_quantity, order_items.quantity) ELSE 0 END) as actual_qty"),
            DB::raw("SUM(CASE WHEN ar.status = 'confirmed' AND orders.status NOT IN ('cancelled','rejected','returned','returning','returned_completed') THEN COALESCE(({$billableWeight}), 0) ELSE 0 END) as actual_weight"),
            DB::raw("SUM(CASE WHEN ar.status = 'confirmed' AND orders.status NOT IN ('cancelled','rejected','returned','returning','returned_completed') THEN CASE WHEN order_items.is_priced_by_kg = 1 THEN COALESCE(({$billableWeight}), 0) * COALESCE(adj.adjusted_price, order_items.price) ELSE COALESCE(order_items.packed_quantity, adj.adjusted_quantity, order_items.quantity) * COALESCE(adj.adjusted_price, order_items.price) END ELSE 0 END) as actual_amount"),
        ])->groupBy('products.id', 'products.name', 'products.unit')
            ->orderByDesc('total_amount')
            ->get();

        $sales = User::query()->orderBy('name')->select('id', 'name')->get();
        $customers = Customer::query()->orderBy('name')->select('id', 'name', 'customer_code')->get();

        // Get sales statistics by employee:
        // 1) aggregate each order total first, then
        // 2) aggregate by sale to keep order count/value consistent.
        $orderTotalsBySale = $makeBase()
            ->select([
                'orders.id as order_id',
                'orders.user_id',
                DB::raw('MAX(users.name) as sale_name'),
                DB::raw("SUM({$effTotalExpr}) as order_total"),
            ])
            ->groupBy('orders.id', 'orders.user_id');

        $salesStats = DB::query()
            ->fromSub($orderTotalsBySale, 'sale_orders')
            ->select([
                'sale_orders.user_id',
                DB::raw("COALESCE(sale_orders.sale_name, 'N/A') as sale_name"),
                DB::raw('COUNT(*) as order_count'),
                DB::raw('SUM(sale_orders.order_total) as total_value'),
            ])
            ->groupBy('sale_orders.user_id', 'sale_orders.sale_name')
            ->orderByDesc('total_value')
            ->get()
            ->map(function ($stat) {
                return [
                    'sale_id' => $stat->user_id,
                    'sale_name' => $stat->sale_name,
                    'order_count' => $stat->order_count,
                    'total_value' => $stat->total_value,
                ];
            })
            ->values();

        return view('ceo.daily_sales', compact(
            'items', 'productStats', 'summary',
            'fromDate', 'toDate', 'saleId', 'customerId',
            'sort', 'perPage', 'sales', 'customers', 'salesStats',
        ));
    }
}
