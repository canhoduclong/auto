<?php

namespace App\Http\Controllers;

use App\Exports\DifficultCustomerDebtExport;
use App\Exports\DiscountedCustomerDebtExport;
use App\Services\CustomerDebtReportService;
use App\Services\CustomerDebtSheetService;
use App\Services\CustomerDebtVouchers;
use App\Services\DebtCollectionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class CustomerDebtReportController extends Controller
{
    private function authorizeDebtManagement(Request $request): void
    {
        abort_unless($request->user()->canManageCustomerDebt(), 403);
    }

    private function sourceData(Request $request, CustomerDebtSheetService $sheets, ?CustomerDebtReportService $report = null): array
    {
        if ($request->input('report_source', 'sheet') === 'system') {
            return [app(\App\Services\SystemCustomerDebtReportService::class)->rows(), ['source' => 'system', 'loaded_at' => now()->toIso8601String()]];
        }
        $context = app(CustomerDebtMonitorController::class)->debtContext($request, $sheets);

        return [($report ?? app(CustomerDebtReportService::class))->rows($context), $context['snapshot']];
    }

    public function index(Request $request, CustomerDebtSheetService $sheets, CustomerDebtReportService $report, DebtCollectionService $collections)
    {
        $this->authorizeDebtManagement($request);
        $data = $request->validate(['report_source' => 'nullable|in:sheet,system', 'payment_mode' => 'nullable|in:all,cycle', 'scope' => 'nullable|in:all,orders', 'from' => 'nullable|required_if:scope,orders|date_format:Y-m-d', 'to' => 'nullable|required_if:scope,orders|date_format:Y-m-d|after_or_equal:from', 'search' => 'nullable|string|max:150', 'sale' => 'nullable|string|max:100', 'balance' => 'nullable|in:debt,all,settled,credit', 'recovery' => 'nullable|in:normal,difficult,unrecoverable,discounted,all', 'status' => ['nullable', Rule::in(array_merge(array_keys(DebtCollectionService::STATUSES), ['all', 'follow_up_due']))], 'min_debt' => 'nullable|integer|min:0|max:999999999999999', 'per_page' => 'nullable|in:20,30,50,100,200,300', 'page' => 'nullable|integer|min:1', 'sort' => 'nullable|in:balance,period_increase,days_without_purchase,days_without_payment', 'direction' => 'nullable|in:asc,desc',
            'export' => 'nullable|in:xlsx',
            'selected' => 'sometimes|array|min:1|max:300',
            'selected.*' => 'required|string|max:150',
            'sort_order' => 'sometimes|array:balance,period_increase,days_without_purchase,days_without_payment',
            'sort_order.*' => 'required|in:asc,desc',
        ]);
        [$rows, $snapshot] = $this->sourceData($request, $sheets, $report);
        $reportSource = $request->input('report_source') ?: 'sheet';
        $purchaseReviews = collect($reportSource === 'sheet' ? ($snapshot['entries'] ?? []) : [])
            ->filter(fn ($entry) => isset($entry['purchase_review']))
            ->sortBy([
                fn ($a, $b) => ($b['purchase_review']['status'] === 'pending') <=> ($a['purchase_review']['status'] === 'pending'),
                ['date', 'desc'],
                ['row', 'asc'],
            ])
            ->values();
        $records = $collections->records($reportSource);
        $priorities = app(\App\Services\CustomerDebtPriorityService::class);
        $priorityRecords = $priorities->records();
        $sales = $rows->map(fn ($r) => ['key' => $r['sale_key'], 'label' => $r['sale_label']])->unique('key')->sortBy('label')->values();
        $rows = $rows->map(function ($row) use ($collections, $records, $priorities, $priorityRecords) {
            $collection = $collections->evaluate($row, $records);
            $remindedAt = $collection['latest']['record']->reminded_at ?? null;

            return $row + [
                'collection' => $collection,
                'priority' => $priorities->effective($row, $priorityRecords),
                'reminded_today' => $remindedAt !== null && Carbon::parse($remindedAt)->isToday(),
            ];
        });
        $filtered = $rows->filter(function ($row) use ($data, $sheets) {
            if (($data['payment_mode'] ?? 'all') === 'cycle' && \App\Services\CustomerDebtPolicyService::currentSettlementMethod($row['policy']) !== 'cycle') {
                return false;
            }

            // Use the same positive Sheet purchases as the last-purchase date / days column.
            if (($data['scope'] ?? 'all') === 'orders' && ! collect($row['entries'])->contains(fn ($e) => $e['type'] === 'sale' && $e['amount'] > 0 && $e['date'] >= $data['from'] && $e['date'] <= $data['to'])) {
                return false;
            }
            $balance = $data['balance'] ?? 'all';
            if ($balance === 'debt' && (! $row['data_available'] || $row['balance'] <= ($data['min_debt'] ?? 100000))) {
                return false;
            }
            if ($balance === 'settled' && (! $row['data_available'] || $row['balance'] != 0)) {
                return false;
            }
            if ($balance === 'credit' && (! $row['data_available'] || $row['balance'] >= 0)) {
                return false;
            }
            if (! empty($data['sale']) && $row['sale_key'] !== $data['sale']) {
                return false;
            }
            $status = $data['status'] ?? 'all';
            if ($status === 'follow_up_due' ? ! ($row['collection']['latest']['follow_up_due'] ?? false) : ($status !== 'all' && $row['collection']['status'] !== $status)) {
                return false;
            }
            $search = $sheets->normalize($data['search'] ?? '');

            return $search === '' || str_contains($sheets->normalize($row['search_text']), $search);
        });
        $vouchers = app(CustomerDebtVouchers::class);
        $periodicAlerts = $reportSource === 'sheet' ? $vouchers->duePeriodicRequests($rows) : collect();
        $reviews = $vouchers->reviewsForCustomers($filtered->where('data_available', true));
        $groups = [
            'all' => $filtered,
            'normal' => $filtered->filter(function ($row) use ($reportSource, $reviews, $vouchers) {
                if (!$row['data_available'] || $row['recovery']['status'] !== 'normal' || $row['balance'] <= 0) {
                    return false;
                }

                return $reportSource !== 'sheet'
                    || $vouchers->trackingTotals($row['balance'], $reviews->get($row['identity'], []))['trackedReceivable'] > 0;
            }),
            'difficult' => $filtered->where('recovery.status', 'difficult'),
            'unrecoverable' => $filtered->where('recovery.status', 'unrecoverable'),
            'discounted' => $filtered->filter(fn ($row) => collect($reviews->get($row['identity'], []))
                ->whereNull('released_at')->where('type', CustomerDebtVouchers::OTHER_DISCOUNT)->where('amount', '>', 0)->isNotEmpty()),
        ];
        $recoveryTabCounts = array_map(fn ($group) => $group->count(), $groups);
        $visible = $groups[$data['recovery'] ?? 'normal'];
        $periodEntries = $visible->flatMap(fn ($row) => $row['entries']);
        $periodFrom = $data['from'] ?? min(now()->toDateString(), $periodEntries->min('date') ?? now()->toDateString());
        $periodTo = $data['to'] ?? now()->toDateString();
        $hasPeriodFilter = ! empty($data['from']) && ! empty($data['to']);
        $hasTrackingDateFilter = isset($data['from']) || isset($data['to']);
        $visible = $visible->map(function ($row) use ($periodFrom, $periodTo, $reportSource, $sheets, $hasTrackingDateFilter, $vouchers, $reviews) {
            $entries = collect($row['entries'])->filter(fn ($entry) => $entry['date'] >= $periodFrom && $entry['date'] <= $periodTo);
            $row['period_increase'] = $row['data_available'] ? $entries->where('type', 'sale')->sum('amount')
                - $entries->where('type', 'sale')->sum('gift') - $entries->where('type', 'payment')->sum('amount')
                + $entries->where('type', 'adjustment')->sum('amount') : null;

            if ($reportSource === 'sheet' && $row['period_increase'] !== null) {
                $opening = collect($row['entries'])->where('date', '<', $periodFrom)
                    ->sum(fn ($entry) => $sheets->movement($entry));
                $row['period_increase'] = max(0, $row['period_increase'] + min(0, $opening));
            }

            $row['tracked_balance'] = null;
            if ($row['data_available']) {
                $balance = $hasTrackingDateFilter || $reportSource === 'sheet' ? $row['period_increase'] : $row['balance'];
                $row['tracked_balance'] = $vouchers->trackingTotals(
                    $balance,
                    $reportSource === 'sheet' ? $reviews->get($row['identity'], []) : [],
                    $hasTrackingDateFilter ? $periodFrom : null,
                    $hasTrackingDateFilter ? $periodTo : null,
                )['trackedReceivable'];
            }

            return $row;
        });
        $inPeriod = $periodEntries->filter(fn ($entry) => $entry['date'] >= $periodFrom && $entry['date'] <= $periodTo);
        $periodSales = $inPeriod->where('type', 'sale')->sum('amount');
        $periodGifts = $inPeriod->where('type', 'sale')->sum('gift');
        // Cumulative order payments have no reliable receipt date; never assign them to a period.
        $periodPayments = $inPeriod->where('type', 'payment')->sum('amount');
        $periodAdjustments = $inPeriod->where('type', 'adjustment')->sum('amount');
        $period = ['from' => $periodFrom, 'to' => $periodTo, 'sales' => $periodSales, 'gifts' => $periodGifts,
            'payments' => $periodPayments, 'adjustments' => $periodAdjustments,
            'increase' => $reportSource === 'sheet' ? $visible->sum('period_increase') : $periodSales - $periodGifts - $periodPayments + $periodAdjustments,
            'undated_payments' => $periodEntries->where('type', 'payment_summary')->sum('amount')];
        $summary = ['customers' => $visible->count(), 'sales' => $visible->where('data_available', true)->sum('sales'), 'balance' => $visible->where('balance', '>', 0)->sum('balance'), 'gifts' => $visible->where('data_available', true)->sum('gifts'), 'payments' => $visible->where('data_available', true)->sum('payments'), 'received' => $visible->sum(fn ($r) => $r['collection']['received_total'])];
        $sortColumns = ['balance' => 'Công nợ thực tế đang theo dõi'];
        if ($hasPeriodFilter) {
            $sortColumns['period_increase'] = 'Công nợ phát sinh';
        }
        $sortColumns += [
            'days_without_purchase' => 'Chưa mua',
            'days_without_payment' => 'Chưa thanh toán',
        ];
        $requestedOrder = array_intersect_key($data['sort_order'] ?? [], $sortColumns);
        $sort = $data['sort'] ?? 'balance';
        $sortOrder = $requestedOrder ?: (isset($data['sort']) || isset($data['direction'])
            ? [$sort => $data['direction'] ?? 'desc']
            : ['days_without_payment' => 'asc', 'days_without_purchase' => 'asc']);
        $customSort = $requestedOrder !== [] || count($sortOrder) > 1;
        $columnFirst = $customSort || in_array($sort, ['days_without_purchase', 'days_without_payment'], true);
        $visible = $visible->sort(function ($a, $b) use ($sortOrder, $columnFirst) {
            $priority = ($b['reminded_today'] <=> $a['reminded_today']) ?: ($b['priority']['stars'] <=> $a['priority']['stars']);
            if (!$columnFirst && $priority) {
                return $priority;
            }

            foreach ($sortOrder as $column => $direction) {
                $column = $column === 'balance' ? 'tracked_balance' : $column;
                $left = $a[$column];
                $right = $b[$column];
                $order = ($left === null || $right === null)
                    ? (($left === null) <=> ($right === null))
                    : ($left <=> $right) * ($direction === 'asc' ? 1 : -1);
                if ($order) {
                    return $order;
                }
            }

            return $priority ?: strcmp($a['name'], $b['name']) ?: strcmp($a['key'], $b['key']);
        });
        $compactDebtTable = ($data['recovery'] ?? 'normal') === 'difficult';
        if (($data['export'] ?? null) === 'xlsx') {
            if (($data['recovery'] ?? null) === 'discounted') {
                if (isset($data['selected'])) {
                    $visible = $visible->whereInStrict('identity', $data['selected']);
                }

                return Excel::download(
                    new DiscountedCustomerDebtExport($visible, $reviews, $data['from'] ?? null, $data['to'] ?? null),
                    "chiet-khau-khach-hang-".now()->format("Ymd-His").".xlsx",
                );
            }

            abort_unless($compactDebtTable, 404);

            return Excel::download(
                new DifficultCustomerDebtExport($visible->values(), $hasPeriodFilter),
                'cong-no-kho-thu-hoi-'.now()->format('Ymd-His').'.xlsx',
            );
        }

        $remindedCopyRows = $visible
            ->filter(fn ($row) => $row['data_available'] && $row['balance'] > 0 && $row['collection']['latest'])
            ->map(fn ($row) => [
                'key' => $row['key'], 'name' => $row['name'],
                'saleKey' => $row['sale_key'], 'saleLabel' => $row['sale_label'], 'trackedBalance' => $row['tracked_balance'],
                'periodIncrease' => $row['period_increase'] ?? '',
                'purchase' => $row['last_purchase_date'] ? Carbon::parse($row['last_purchase_date'])->format('j/n') : '',
                'purchaseDays' => $row['days_without_purchase'] ?? '',
                'paymentDays' => $row['days_without_payment'] ?? '',
            ])->values();
        $perPage = (int) ($data['per_page'] ?? 200);
        $page = min((int) ($data['page'] ?? 1), max(1, (int) ceil($visible->count() / $perPage)));
        $refresh = $request->expectsJson() && $request->header('X-Debt-Report-Refresh') === '1';
        $rows = new \Illuminate\Pagination\LengthAwarePaginator($visible->forPage($page, $perPage)->values(), $visible->count(), $perPage, $page, ['path' => $request->url(), 'query' => $request->except('page')]);

        if ($refresh) {
            $canManageReport = true;
            $table = view('customer-debt.report-table', compact('rows', 'hasPeriodFilter', 'hasTrackingDateFilter', 'reportSource', 'sortColumns', 'sortOrder', 'canManageReport', 'compactDebtTable') + ['customSort' => $customSort])->render();

            return response()->json([
                'table' => $table,
                'summary' => view('customer-debt.report-summary', compact('summary', 'period', 'reportSource'))->render(),
                'reminded' => $remindedCopyRows,
                'recoveryTabCounts' => $recoveryTabCounts,
                'from' => $hasPeriodFilter ? Carbon::parse($period['from'])->format('d/m') : '',
                'to' => $hasPeriodFilter ? Carbon::parse($period['to'])->format('d/m') : '',
                'page' => $page,
            ])->header('Cache-Control', 'no-store');
        }

        $pendingGoogleUpdate = $reportSource === 'sheet' && $request->user()->canManageCustomerDebt()
            ? $sheets->pendingGoogleRows($snapshot)
            : ['rows' => []];

        return view('customer-debt.report', ['rows' => $rows, 'periodicAlerts' => $periodicAlerts, 'recoveryTabCounts' => $recoveryTabCounts, 'sales' => $sales, 'summary' => $summary, 'period' => $period, 'hasPeriodFilter' => $hasPeriodFilter, 'hasTrackingDateFilter' => $hasTrackingDateFilter, 'pendingGoogleUpdate' => $pendingGoogleUpdate, 'purchaseReviews' => $purchaseReviews, 'snapshot' => $snapshot, 'canAdjust' => $reportSource === 'sheet', 'reportSource' => $reportSource, 'remindedCopyRows' => $remindedCopyRows, 'sortColumns' => $sortColumns, 'sortOrder' => $sortOrder, 'customSort' => $customSort, 'compactDebtTable' => $compactDebtTable]);
    }

    public function updatePriority(Request $request, CustomerDebtSheetService $sheets, \App\Services\CustomerDebtPriorityService $priorities)
    {
        $this->authorizeDebtManagement($request);
        $data = $request->validate($this->targetRules() + ['stars' => 'required|integer|min:0|max:5', 'priority_version' => 'required|string|size:64|regex:/^[a-f0-9]{64}$/']);
        Cache::lock('customer-debt-load', 60)->block(5, function () use ($request, $sheets, $priorities, $data) {
            DB::transaction(function () use ($request, $sheets, $priorities, $data) {
                [$row] = $this->resolveRow($request, $sheets);
                $priorities->save($row, (int) $data['stars'], $data['priority_version'], $request->user());
            });
        });

        return $request->expectsJson() ? response()->json(['message' => 'Đã lưu mức ưu tiên theo dõi.']) : back()->with('success', 'Đã lưu mức ưu tiên theo dõi.');
    }

    private function resolveRow(Request $request, CustomerDebtSheetService $sheets): array
    {
        [$rows, $snapshot] = $this->sourceData($request, $sheets);
        $row = $request->filled('customer_id') ? $rows->firstWhere('customer_id', (int) $request->input('customer_id')) : $rows->first(fn ($r) => in_array($request->input('source_key'), $r['source_keys'], true));
        abort_unless($row, 404);
        if ($request->filled('source_key') && ! in_array($request->input('source_key'), $row['source_keys'], true)) {
            throw ValidationException::withMessages(['customer' => 'Ghép khách đã thay đổi. Vui lòng tải lại trang.']);
        }

        return [$row, $snapshot];
    }

    private function targetRules(): array
    {
        return ['report_source' => 'nullable|in:sheet,system', 'source_key' => 'nullable|required_without:customer_id|string|size:64|regex:/^[a-f0-9]{64}$/', 'customer_id' => 'nullable|required_without:source_key|integer|min:1'];
    }

    private function normalizeMoney(Request $request, string $field): void
    {
        $value = preg_replace('/\s/u', '', trim((string) $request->input($field, '')));
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $value)) {
            $value = str_replace('.', '', $value);
        }
        $request->merge([$field => $value === '' ? null : $value]);
    }

    public function remind(Request $request, CustomerDebtSheetService $sheets, DebtCollectionService $collections)
    {
        abort_unless($collections->canRecord($request->user()), 403);
        $this->normalizeMoney($request, 'target_amount');
        $request->merge(['note' => trim((string) $request->input('note'))]);
        $data = $request->validate($this->targetRules() + ['request_id' => 'required|uuid', 'target_amount' => 'required|integer|min:1|max:999999999999999', 'channel' => ['required', Rule::in(array_keys(DebtCollectionService::CHANNELS))], 'note' => 'required|string|min:3|max:3000', 'promised_date' => 'nullable|date_format:Y-m-d|after_or_equal:today', 'follow_up_date' => 'nullable|date_format:Y-m-d|after_or_equal:today']);
        $id = Cache::lock('customer-debt-load', 60)->block(5, function () use ($request, $sheets, $collections, $data) {
            return DB::transaction(function () use ($request, $sheets, $collections, $data) {
                [$row,$snapshot] = $this->resolveRow($request, $sheets);

                return $collections->remind($row, $snapshot, $data, $request->user());
            });
        });

        return response()->json(['message' => 'Đã ghi nhận nhắc nợ.', 'id' => $id]);
    }

    public function history(Request $request, CustomerDebtSheetService $sheets, DebtCollectionService $collections)
    {
        abort_unless($collections->canRecord($request->user()), 403);
        $request->validate($this->targetRules() + ['history_page' => 'nullable|integer|min:1']);
        [$row,$snapshot] = $this->resolveRow($request, $sheets);
        $evaluation = $collections->evaluate($row, $collections->records($row['report_source']));
        $page = (int) $request->input('history_page', 1);
        $all = collect($evaluation['logs']);
        $logs = new \Illuminate\Pagination\LengthAwarePaginator($all->forPage($page, 10)->values(), $all->count(), 10, $page, ['path' => $request->url(), 'pageName' => 'history_page', 'query' => $request->except('history_page')]);

        $canRespond = $request->user()->canManageCustomerDebt();

        return response()->json(['html' => view('customer-debt.report-history-content', compact('row', 'snapshot', 'evaluation', 'logs', 'canRespond'))->render()])->header('Cache-Control', 'no-store');
    }

    public function updateRecovery(Request $request, CustomerDebtSheetService $sheets, \App\Services\CustomerDebtRecoveryService $recovery)
    {
        $this->authorizeDebtManagement($request);
        $data = $request->validate($this->targetRules() + ['recovery_status' => ['required', Rule::in(array_keys(\App\Services\CustomerDebtRecoveryService::LABELS))], 'recovery_note' => 'nullable|string|max:1000', 'recovery_version' => 'required|string|size:64']);
        $updated = Cache::lock('customer-debt-load', 60)->block(5, function () use ($request, $sheets, $recovery, $data) {
            [$row] = $this->resolveRow($request, $sheets);
            $recovery->save($row, $data, $request->user());

            return $request->expectsJson() ? $recovery->effective($row, $recovery->records()) : null;
        });

        $message = 'Đã cập nhật khả năng thu hồi.';

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'recovery' => $updated])
            : back()->with('success', $message);
    }

    public function discountBulk(Request $request, CustomerDebtSheetService $sheets, CustomerDebtVouchers $vouchers)
    {
        $this->authorizeDebtManagement($request);
        $data = $request->validate([
            'report_source' => 'required|in:sheet',
            'mode' => 'required|in:preview,apply',
            'note' => 'required_if:mode,apply|nullable|string|max:1000',
            'targets' => 'required|array|list|min:1|max:300',
            'targets.*' => 'required|array:identity,revision,amount',
            'targets.*.identity' => ['required', 'string', 'distinct', 'regex:/^(customer_[1-9][0-9]*|source_[a-f0-9]{64})$/'],
            'targets.*.revision' => ['required_if:mode,apply', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'targets.*.amount' => 'required_if:mode,apply|integer|min:0|max:999999999999999',
        ]);

        $applied = $data['mode'] === 'apply';
        $items = Cache::lock('customer-debt-load', 180)->block(5, function () use ($request, $sheets, $vouchers, $data, $applied) {
            [$rows] = $this->sourceData($request, $sheets);
            $customers = $rows->keyBy('identity');
            $policies = app(\App\Services\CustomerDebtPolicyService::class);

            return DB::transaction(function () use ($request, $vouchers, $data, $applied, $customers, $policies) {
                $items = [];
                foreach ($data['targets'] as $target) {
                    $row = $customers->get($target['identity']);
                    if (!$row || !$row['data_available']) {
                        throw ValidationException::withMessages(['targets' => 'Dữ liệu khách hàng đã thay đổi. Vui lòng tải lại báo cáo.']);
                    }
                    $items[] = $policies->withWriteLock($row, function () use ($request, $vouchers, $data, $applied, $row, $target) {
                        $rows = $vouchers->rows($row);
                        $revision = $vouchers->revision($row, $rows);
                        $remaining = (int) $vouchers->purchaseDays($row, $rows)->sum('remaining');
                        $tracked = $vouchers->trackingTotals((int) $row['balance'], $vouchers->reviews($row))['trackedReceivable'];
                        $amount = min($remaining, $tracked);
                        if ($applied) {
                            if (!hash_equals($revision, $target['revision']) || $amount !== (int) $target['amount']) {
                                throw ValidationException::withMessages(['targets' => 'Công nợ của '.$row['name'].' đã thay đổi. Vui lòng mở lại bản xem trước.']);
                            }
                            if ($amount > 0) {
                                $vouchers->saveReview($row, [
                                    'revision' => $revision, 'other_discount' => '1',
                                    'review_amount' => $amount, 'review_note' => $data['note'],
                                ], $request->user()->id);
                            }
                        }

                        return ['identity' => $row['identity'], 'name' => $row['name'], 'revision' => $revision, 'amount' => $amount];
                    });
                }

                return collect($items);
            });
        });

        if (!$applied) {
            return response()->json(['items' => $items]);
        }

        Cache::forget(CustomerDebtVouchers::periodicMenuCacheKey());
        $message = 'Đã ghi nhận chiết khấu cho '.$items->where('amount', '>', 0)->count().' khách hàng, tổng '.number_format($items->sum('amount'), 0, ',', '.').' đ.';
        $request->session()->flash('success', $message);

        return response()->json(['message' => $message]);
    }

    public function updateRecoveryBulk(Request $request, CustomerDebtSheetService $sheets, \App\Services\CustomerDebtRecoveryService $recovery)
    {
        $this->authorizeDebtManagement($request);
        $data = $request->validate([
            'report_source' => 'required|in:sheet,system',
            'recovery_status' => 'required|in:difficult,unrecoverable',
            'recovery_note' => 'nullable|string|max:1000',
            'targets' => 'required|array|list|min:1|max:300',
            'targets.*' => 'required|array:identity,version',
            'targets.*.identity' => ['required', 'string', 'distinct', 'regex:/^(customer_[1-9][0-9]*|source_[a-f0-9]{64})$/'],
            'targets.*.version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        Cache::lock('customer-debt-load', 60)->block(5, function () use ($request, $sheets, $recovery, $data) {
            [$rows] = $this->sourceData($request, $sheets);
            $customers = $rows->keyBy(fn ($row) => $recovery->identity($row));
            $targets = [];
            foreach ($data['targets'] as $target) {
                $row = $customers->get($target['identity']);
                if (!$row || !$row['data_available'] || $row['balance'] <= 0) {
                    throw ValidationException::withMessages(['targets' => 'Danh sách khách có công nợ đã thay đổi. Vui lòng tải lại báo cáo.']);
                }
                $targets[] = ['row' => $row, 'version' => $target['version']];
            }
            $recovery->saveBatch($targets, $data['recovery_status'], $data['recovery_note'] ?? null, $request->user());
        });

        return back()->with('success', 'Đã cập nhật khả năng thu hồi cho '.count($data['targets']).' khách hàng.');
    }

    public function respond(Request $request, CustomerDebtSheetService $sheets, DebtCollectionService $collections)
    {
        $this->authorizeDebtManagement($request);
        $this->normalizeMoney($request, 'promised_amount');
        $request->merge(['note' => trim((string) $request->input('note'))]);
        $data = $request->validate($this->targetRules() + ['request_id' => 'required|uuid', 'reminder_id' => 'required|integer|min:1', 'type' => 'required|in:response,payment_verified', 'note' => 'required|string|min:3|max:3000', 'promised_amount' => 'nullable|integer|min:1|max:999999999999999', 'promised_date' => 'nullable|date_format:Y-m-d|after_or_equal:today', 'receipt_token' => 'nullable|required_if:type,payment_verified|string|size:64|regex:/^[a-f0-9]{64}$/']);
        $id = Cache::lock('customer-debt-load', 60)->block(5, function () use ($request, $sheets, $collections, $data) {
            return DB::transaction(function () use ($request, $sheets, $collections, $data) {
                [$row] = $this->resolveRow($request, $sheets);

                return $collections->respond($row, $data, $request->user());
            });
        });

        return response()->json(['message' => 'Đã lưu lịch sử theo dõi.', 'id' => $id]);
    }
}
