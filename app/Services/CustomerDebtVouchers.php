<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerDebtVouchers
{
    public const OTHER_DISCOUNT = 'other_discount';
    public const REVIEW_TYPES = ['review' => 'Chờ đối chiếu', 'discount' => 'Xem xét chiết khấu', 'recover' => 'Thu hồi sau'];
    public const TYPES = ['receipt' => 'Phiếu thu', 'payment-request' => 'Đề nghị thanh toán'];

    public const STATUSES = ['unpaid' => 'Chưa thanh toán', 'partial' => 'Thanh toán một phần', 'paid' => 'Đã thanh toán', 'settled' => 'Đã tất toán', 'reviewed' => 'Đã phân bổ đủ'];

    private function prefix(array $customer): string
    {
        $source = config('services.google_sheets.debt_identity_spreadsheet_id', config('services.google_sheets.debt_spreadsheet_id'));
        $identity = app(CustomerDebtPolicyService::class)->identity($customer);

        return 'debt_voucher_'.hash('sha256', $source.'|'.$identity).'_';
    }

    public function repaymentPlan(array $customer): array
    {
        return json_decode($this->repaymentPlanValue($customer), true, flags: JSON_THROW_ON_ERROR);
    }

    public function repaymentDefaults(Collection $customerIds): Collection
    {
        return $this->repaymentPlansForCustomers($customerIds)
            ->map(fn ($value) => json_decode($value, true, flags: JSON_THROW_ON_ERROR))
            ->filter()
            ->map(fn ($plan) => (int) ($plan['amount'] ?? 0));
    }

    private function repaymentPlanValue(array $customer): string
    {
        if (empty($customer['customer_id'])) {
            return Setting::get($this->repaymentPlanKey($customer), '{}');
        }

        $id = (int) $customer['customer_id'];

        return $this->repaymentPlansForCustomers(collect([$id]))->get($id, '{}');
    }

    private function repaymentPlansForCustomers(Collection $customerIds): Collection
    {
        if ($customerIds->isEmpty()) {
            return collect();
        }

        $keys = $customerIds->mapWithKeys(fn ($id) => [$id => $this->repaymentPlanKey(['customer_id' => $id])]);
        $stored = Setting::query()->whereIn('key', $keys->values())->pluck('value', 'key');
        $missing = $keys->reject(fn ($key) => $stored->has($key));
        $sources = collect();
        if ($missing->isNotEmpty()) {
            $linked = collect(app(CustomerDebtSheetService::class)->mappings())
                ->filter(fn ($mapping) => empty($mapping['unlinked']) && $missing->has((int) ($mapping['customer_id'] ?? 0)));
            $sourceKeys = $linked->map(fn ($mapping, $source) => $this->repaymentPlanKey(['key' => $source]));
            $sourceValues = Setting::query()->whereIn('key', $sourceKeys->values())->pluck('value', 'key');
            $sources = $linked->map(fn ($mapping, $source) => [
                'customer_id' => (int) $mapping['customer_id'],
                'plan' => $sourceValues->get($sourceKeys[$source]),
            ])->filter(fn ($entry) => $entry['plan'] !== null && $entry['plan'] !== '{}')->groupBy('customer_id');
        }

        return $keys->map(function ($key, $id) use ($stored, $sources) {
            $linkedPlans = $sources->get($id, collect())->pluck('plan')->unique();

            return $stored->get($key) ?? ($linkedPlans->count() === 1 ? $linkedPlans->first() : '{}');
        });
    }

    public function promoteRepaymentPlan(string $sourceKey, int $customerId): void
    {
        $key = $this->repaymentPlanKey(['customer_id' => $customerId]);
        $source = Setting::get($this->repaymentPlanKey(['key' => $sourceKey, 'customer_id' => null]));
        if ($source !== null && Setting::get($key) === null) {
            Setting::set($key, $source);
        }
    }

    public function saveRepaymentPlan(array $customer, array $data): void
    {
        $key = $this->repaymentPlanKey($customer);
        $current = $this->repaymentPlanValue($customer);
        if (! hash_equals(hash('sha256', $current), $data['revision'])) {
            throw ValidationException::withMessages(['revision' => 'Phương án trả nợ đã thay đổi. Vui lòng mở lại để kiểm tra.']);
        }

        $plan = ['note' => trim($data['repayment_note'] ?? ''), 'amount' => (int) ($data['repayment_default'] ?? 0)];
        if (! array_key_exists('repayment_opening', $data)) {
            // Updating the default from an order must preserve the agreed balance.
            $plan += array_intersect_key(json_decode($current, true, flags: JSON_THROW_ON_ERROR), array_flip(['opening', 'start']));
        } elseif ($data['repayment_opening'] !== null && $data['repayment_opening'] !== '') {
            $plan['opening'] = (int) $data['repayment_opening'];
            $plan['start'] = $data['repayment_start'] ?? null;
        }
        Setting::set($key, json_encode($plan['note'] !== '' || $plan['amount'] > 0 || isset($plan['opening']) ? $plan : (object) [], JSON_THROW_ON_ERROR));
    }

    public function rememberRepaymentDefault(int $customerId, int $amount): void
    {
        $customer = ['customer_id' => $customerId];
        $current = $this->repaymentPlanValue($customer);
        $plan = json_decode($current, true, flags: JSON_THROW_ON_ERROR);

        $this->saveRepaymentPlan($customer, [
            'revision' => hash('sha256', $current),
            'repayment_note' => $plan['note'] ?? '',
            'repayment_default' => $amount,
        ]);
    }

    public function repaymentPlanRevision(array $customer): string
    {
        return hash('sha256', $this->repaymentPlanValue($customer));
    }

    private function repaymentPlanKey(array $customer): string
    {
        return 'debt_repayment_plan_'.hash('sha256', $this->prefix($customer));
    }

    private function orderCollections(array $customer): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_old_debt_collections as debt')
            ->join('orders', 'orders.id', '=', 'debt.order_id')
            ->where('debt.customer_id', $customer['customer_id'])
            ->whereColumn('orders.customer_id', 'debt.customer_id')
            ->where('debt.amount', '>', 0);
    }

    public function pendingRepayments(array $customer): Collection
    {
        if (empty($customer['customer_id'])) {
            return collect();
        }

        return $this->orderCollections($customer)->whereNull('debt.approved_at')
            ->whereNull('orders.trash_at')->where('orders.is_return_order', false)
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, 'canceled', Order::STATUS_REJECTED, 'draft'])
            ->orderByDesc('debt.order_id')
            ->get(['debt.order_id', 'orders.code', 'orders.status', 'debt.amount']);
    }

    public function repayments(array $customer, ?array $plan = null): Collection
    {
        $plan ??= $this->repaymentPlan($customer);
        $rows = $this->storedRows($customer)->whereNull('voided_at')->filter(function ($row) {
            // Only count the portion explicitly confirmed on the voucher.
            return ! empty($row['repayment_paid_at']) && $row['paid'] >= $row['new_amount'];
        })->values();

        if (! empty($customer['customer_id'])) {
            $approved = $this->orderCollections($customer)
                ->whereNotNull('debt.approved_at')
                ->orderBy('debt.order_id')
                ->get(['debt.order_id', 'orders.code', 'debt.amount', 'debt.approved_at']);
            foreach ($approved as $order) {
                $rows->push([
                    'id' => 'order-'.$order->order_id,
                    'number' => $order->code ?: '#'.$order->order_id,
                    'type' => 'order',
                    'repayment_paid_at' => $order->approved_at,
                    'repayment_amount' => (int) $order->amount,
                ]);
            }
        }

        $balance = $plan['opening'] ?? null;
        $from = empty($plan['start']) ? null : Carbon::parse($plan['start'], config('app.display_timezone'))->startOfDay();
        return $rows->sortBy(fn ($row) => Carbon::parse($row['repayment_paid_at'])->timestamp)
            ->map(function ($row) use (&$balance, $from) {
                $row['included'] = ! $from || Carbon::parse($row['repayment_paid_at'])->gte($from);
                if ($row['included'] && $balance !== null) {
                    $balance -= $row['repayment_amount'];
                }
                $row['remaining'] = $row['included'] ? $balance : null;

                return $row;
            })->reverse()->values();
    }

    public function rows(array $customer): Collection
    {
        return $this->balances($customer, $this->storedRows($customer)->whereNull('voided_at'));
    }

    public function paymentRequests(Collection $customers): Collection
    {
        $byPrefix = $customers->keyBy(fn ($customer) => $this->prefix($customer));
        return Setting::query()->where('key', 'like', 'debt_voucher_%')->get(['key', 'value'])
            ->groupBy(fn ($setting) => substr($setting->key, 0, -36))
            ->flatMap(function ($settings, $prefix) use ($byPrefix) {
                $customer = $byPrefix->get($prefix);
                if (! $customer) {
                    return [];
                }

                $rows = $settings->map(fn ($setting) => json_decode($setting->value, true, flags: JSON_THROW_ON_ERROR))
                    ->whereNull('voided_at')->sortBy('sequence');

                return $this->balances($customer, $rows)->where('type', 'payment-request')->map(fn ($row) => $row + [
                    'customer_name' => $customer['name'],
                    'customer_query' => $customer['customer_id'] ? ['system_customer' => $customer['customer_id']] : ['customer' => $customer['key']],
                ])->values();
            });
    }

    public function collectionSummary(Collection $requests): array
    {
        $open = $requests->filter(fn ($row) => $row['remaining'] > 0);
        $customers = $open->groupBy(fn ($row) => isset($row['customer_query']['system_customer'])
            ? 'system:'.$row['customer_query']['system_customer']
            : 'sheet:'.$row['customer_query']['customer'])
            ->map(fn ($group) => [
                'name' => $group->first()['customer_name'],
                'amount' => $group->sum('remaining'),
            ])->values();

        return [
            'customers' => $customers,
            'total' => $customers->sum('amount'),
            'count' => $open->count(),
            'firstDate' => $open->min('issued_date'),
            'lastDate' => $open->max('issued_date'),
        ];
    }

    public function newPaymentRequestCount(string $timezone): int
    {
        $today = today($timezone);
        $nearbyDates = [$today->copy()->subDay()->toDateString(), $today->toDateString(), $today->copy()->addDay()->toDateString()];

        return Setting::query()->where('key', 'like', 'debt_voucher_%')
            ->where('value', 'like', '%"type":"payment-request"%')
            ->where(function ($query) use ($nearbyDates) {
                foreach ($nearbyDates as $date) {
                    $query->orWhere('value', 'like', '%"created_at":"'.$date.'%');
                }
            })
            ->cursor()
            ->filter(function (Setting $setting) use ($today, $timezone) {
                $voucher = json_decode($setting->value, true);

                return ($voucher['type'] ?? null) === 'payment-request' && empty($voucher['voided_at'])
                    && !empty($voucher['created_at'])
                    && Carbon::parse($voucher['created_at'])->timezone($timezone)->isSameDay($today);
            })->count();
    }

    private function storedRows(array $customer): Collection
    {
        $prefix = $this->prefix($customer);

        return Setting::query()->where('key', 'like', $prefix.'%')->get(['key', 'value'])
            ->filter(fn ($setting) => str_starts_with($setting->key, $prefix))
            ->map(fn ($setting) => json_decode($setting->value, true, flags: JSON_THROW_ON_ERROR))
            ->keyBy('id')->sortBy('sequence');
    }

    private function balances(array $customer, Collection $rows): Collection
    {
        // Older vouchers saved selected carry dates without per-day amounts.
        $legacyDays = $rows->contains(fn ($row) => !empty($row['carried_purchase_days']))
            ? $this->purchaseDays($customer, collect(), applyReviews: false) : collect();
        $currentDays = $rows->isNotEmpty() ? $this->purchaseDays($customer, collect()) : collect();

        return $rows->map(function ($row) use ($legacyDays, $currentDays) {
            if (!empty($row['carried_purchase_days'])) {
                foreach (array_keys($row['carried_purchase_days']) as $date) {
                    $row['purchase_days'][$date] ??= max(0, $legacyDays->get($date)['remaining'] ?? 0);
                }
                ksort($row['purchase_days']);
                $row['new_amount'] = array_sum($row['purchase_days']);
                $row['by_purchase_days'] = true;
            }
            $total = $row['new_amount'];
            $reviewed = 0;
            $remaining = $total;
            $remainingPurchaseDays = [];
            foreach ($row['purchase_days'] ?? [] as $date => $amount) {
                $allocated = 0;
                if ($day = $currentDays->get($date)) {
                    $baseline = $row['fixed_amount_baselines'][$date] ?? null;
                    $allocated = min($amount, max(0, ($baseline['remaining'] ?? $amount) - $day['remaining']));
                    $held = $baseline === null ? $day['held'] : max(0, $day['held'] - $baseline['held']);
                    $reviewed += min($held, $allocated);
                    $remaining -= $allocated;
                }
                $remainingPurchaseDays[$date] = max(0, $amount - $allocated);
            }
            if (!empty($row['amount_only'])) {
                $remaining = $total - $row['paid'];
            } elseif (empty($row['purchase_days']) && !empty($row['through'])) {
                $cutoffDays = $currentDays->where('date', '<=', $row['through']);
                if ($cutoffDays->isNotEmpty()) {
                    $remaining = min($total, $cutoffDays->where('remaining', '>', 0)->sum('remaining'));
                }
            }
            $remaining = max(0, $remaining);
            $row['total'] = $total;
            $row['reviewed_amount'] = $reviewed;
            $row['remaining'] = $remaining;
            $row['remaining_purchase_days'] = $remainingPurchaseDays;
            $row['daily_allocated'] = empty($row['amount_only']) ? max(0, $total - $row['remaining'] - $reviewed) : 0;
            $row['status'] = $total === 0 ? 'settled'
                : ($remaining === 0 ? ($reviewed > 0 ? 'reviewed' : 'paid') : ($remaining < $total ? 'partial' : 'unpaid'));

            return $row;
        });
    }

    public function revision(array $customer, Collection $rows): string
    {
        return hash('sha256', json_encode([$this->prefix($customer), $customer['balance_revision'], $rows->all(),
            $customer['policy']['edit_version'] ?? null, app(CustomerDebtManualAllocationService::class)->records($customer), $this->reviews($customer),
        ], JSON_THROW_ON_ERROR));
    }

    public function reviews(array $customer): array
    {
        return json_decode(Setting::get($this->reviewKey($customer), '[]'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function reviewsForCustomers(Collection $customers): Collection
    {
        $keys = $customers->mapWithKeys(fn ($customer) => [$customer['identity'] => $this->reviewKey($customer)]);
        $settings = Setting::query()->whereIn('key', $keys->values())->pluck('value', 'key');

        return $keys->map(fn ($key) => json_decode($settings->get($key, '[]'), true, flags: JSON_THROW_ON_ERROR));
    }

    public function trackingTotals(int $balance, array $reviews, ?string $from = null, ?string $to = null): array
    {
        $active = collect($reviews)->whereNull('released_at');
        $amountInPeriod = function ($review) use ($from, $to) {
            if ($from === null && $to === null) {
                return $review['amount'];
            }

            return collect($review['days'] ?? [])->filter(
                fn ($amount, $date) => ($from === null || $date >= $from) && ($to === null || $date <= $to)
            )->sum();
        };
        $reviewTotal = $active->where('type', '!=', self::OTHER_DISCOUNT)->sum($amountInPeriod);
        $discountTotal = $active->where('type', self::OTHER_DISCOUNT)->sum($amountInPeriod);

        return ['reviewTotal' => $reviewTotal, 'trackedReceivable' => max(0, $balance - $reviewTotal - $discountTotal)];
    }

    public function reviewCredits(array $customer): array
    {
        $credits = [];
        foreach ($this->reviews($customer) as $review) {
            if (!isset($review['released_at']) && empty($review['order_allocations'])) {
                foreach ($review['days'] as $date => $amount) {
                    $credits[$date] = ($credits[$date] ?? 0) + $amount;
                }
            }
        }

        return $credits;
    }

    public function orderDiscountCredits(array $customer): array
    {
        $credits = [];
        foreach ($this->reviews($customer) as $review) {
            if (isset($review['released_at'])) {
                continue;
            }
            foreach ($review['order_allocations'] ?? [] as $order) {
                foreach ($order['lines'] as $line) {
                    $key = $line['key'];
                    $signature = $line['signature'];
                    $credits[$key][$signature] = ($credits[$key][$signature] ?? 0) + $line['amount'];
                }
            }
        }

        return $credits;
    }

    public function voucherDiscountsByDate(array $customer, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $reviews = collect($this->reviews($customer))->where('type', self::OTHER_DISCOUNT)->whereNull('released_at');
        if ($reviews->isEmpty()) {
            return [];
        }

        $dateKeys = array_fill_keys($dates, true);
        $allocator = app(CustomerDebtPaymentAllocation::class);
        $entries = collect($customer['entries'] ?? [])->where('type', 'sale')
            ->filter(fn ($entry) => isset($dateKeys[$entry['date']]))
            ->keyBy(fn ($entry) => $allocator->key($entry));
        $signatures = $entries->map(fn ($entry) => $allocator->signature($entry));
        $ordersPerDate = $entries->groupBy('date')->map(fn ($day) => $day
            ->map(fn ($entry) => trim($entry['order_code'] ?? '') !== ''
                ? 'code:'.mb_strtoupper(trim($entry['order_code']))
                : 'line:'.$allocator->key($entry))
            ->unique()->count());

        $discounts = [];
        foreach ($reviews as $review) {
            if (empty($review['order_allocations'])) {
                foreach (array_intersect_key($review['days'], $dateKeys) as $date => $amount) {
                    $discounts[$date][] = ['amount' => $amount, 'percent' => null, 'order' => null];
                }
                continue;
            }

            foreach ($review['order_allocations'] as $order) {
                $date = $order['date'];
                if (!isset($dateKeys[$date])) {
                    continue;
                }
                $amount = array_sum(array_column(array_filter($order['lines'],
                    fn ($line) => $signatures->get($line['key']) === $line['signature']), 'amount'));
                if ($amount > 0) {
                    $discounts[$date][] = [
                        'amount' => $amount,
                        'percent' => $order['mode'] === 'percent' && $amount === $order['amount'] ? $order['value'] : null,
                        'order' => $ordersPerDate->get($date, 0) > 1 ? $order['label'] : null,
                    ];
                }
            }
        }

        return $discounts;
    }

    private function reviewKey(array $customer): string
    {
        return 'debt_purchase_review_'.hash('sha256', $this->prefix($customer));
    }

    public function saveReview(array $customer, array $data, int $actor): void
    {
        $rows = $this->rows($customer);
        if (!hash_equals($this->revision($customer, $rows), $data['revision'])) {
            throw ValidationException::withMessages(['review' => 'Dữ liệu công nợ đã thay đổi. Vui lòng tải lại.']);
        }
        $reviews = $this->reviews($customer);
        if (isset($data['review_id'])) {
            $id = $data['review_id'];
            abort_unless(isset($reviews[$id]) && !isset($reviews[$id]['released_at']), 404);
            abort_unless(($reviews[$id]['type'] === self::OTHER_DISCOUNT) === !empty($data['other_discount']), 404);
            $reviews[$id]['released_at'] = now()->toIso8601String();
            $reviews[$id]['released_by'] = $actor;
        } elseif (isset($data['order_discounts'])) {
            $reviews[(string) Str::uuid()] = $this->orderDiscountReview($customer, $data, $actor);
        } elseif (isset($data['review_date'])) {
            $date = $data['review_date'];
            $day = $this->purchaseDays($customer, $rows)->get($date);
            if (!$day || !$day['can_review_paid']) {
                throw ValidationException::withMessages(['review' => 'Ngày mua đã được khoanh hoặc chưa được phân bổ đủ.']);
            }
            $reviews[(string) Str::uuid()] = [
                'amount' => $day['due'], 'days' => [$date => $day['due']], 'type' => 'review',
                'note' => 'Chờ xác nhận khoản đã phân bổ đủ', 'created_at' => now()->toIso8601String(), 'created_by' => $actor,
            ];
        } else {
            $isDiscount = !empty($data['other_discount']);
            $dates = $data['review_dates'] ?? [];
            $openDays = $this->purchaseDays($customer, $rows)->where('selectable', true)->sortKeys();
            if (!$isDiscount) {
                $openDays = $openDays->only($dates);
            }
            $amount = (int) $data['review_amount'];
            if ((!$isDiscount && $openDays->count() !== count($dates)) || $amount > $openDays->sum('remaining')) {
                if ($isDiscount) {
                    throw ValidationException::withMessages(['review_amount' => 'Chiết khấu không được vượt tổng số còn phải thu.']);
                }
                throw ValidationException::withMessages(['review_amount' => 'Chọn ngày mua còn phải thu và nhập số tiền không vượt số còn lại của các ngày đã chọn.']);
            }
            $left = $amount;
            $allocations = [];
            foreach ($openDays as $date => $day) {
                $applied = min($left, $day['remaining']);
                if ($applied === 0) {
                    break;
                }
                $allocations[$date] = $applied;
                $left -= $applied;
            }
            $reviews[(string) Str::uuid()] = [
                'amount' => $amount, 'days' => $allocations, 'type' => $isDiscount ? self::OTHER_DISCOUNT : $data['review_type'],
                'note' => $data['review_note'], 'created_at' => now()->toIso8601String(), 'created_by' => $actor,
            ];
        }
        Setting::set($this->reviewKey($customer), json_encode($reviews, JSON_THROW_ON_ERROR));
    }

    public function orderDiscountChoices(array $customer): Collection
    {
        $today = today()->toDateString();
        $entries = collect($customer['entries'] ?? [])->where('date', '<=', $today);
        $allocator = app(CustomerDebtPaymentAllocation::class);
        $lines = $this->purchaseAllocation($customer, $entries, $today)['lines'];

        return $entries->where('type', 'sale')->sortByDesc('date')->groupBy(function ($entry) use ($allocator) {
            $code = trim($entry['order_code'] ?? '');

            return hash('sha256', $entry['date'].'|'.($code !== '' ? 'code:'.mb_strtoupper($code) : 'line:'.$allocator->key($entry)));
        })->map(function (Collection $entries) use ($allocator, $lines) {
            $first = $entries->first();
            $orderLines = $entries->mapWithKeys(fn ($entry) => [$allocator->key($entry) => $lines[$allocator->key($entry)]]);
            $code = trim($first['order_code'] ?? '');

            return [
                'date' => $first['date'],
                'label' => $code !== '' ? $code : 'Dòng '.$first['row'],
                'base' => (int) $orderLines->sum('amount'),
                'remaining' => (int) $orderLines->sum(fn ($line) => max(0, $line['remaining'])),
                'lines' => $orderLines,
            ];
        })->filter(fn ($choice) => $choice['base'] > 0 && $choice['remaining'] > 0);
    }

    private function orderDiscountReview(array $customer, array $data, int $actor): array
    {
        $choices = $this->orderDiscountChoices($customer);
        $days = $allocations = [];
        foreach ($data['order_discounts'] as $index => $input) {
            $choice = $choices->get($input['order']);
            if (!$choice) {
                throw ValidationException::withMessages(["order_discounts.$index.order" => 'Đơn đã thay đổi hoặc không còn phải thu. Vui lòng tải lại danh sách.']);
            }
            $value = $input['value'];
            if ($input['mode'] === 'percent') {
                if ((float) $value > 100) {
                    throw ValidationException::withMessages(["order_discounts.$index.value" => 'Tỷ lệ chiết khấu không được vượt 100%.']);
                }
                $basisPoints = (int) round((float) $value * 100);
                $base = $choice['base'];
                $amount = intdiv($base, 10000) * $basisPoints + intdiv(($base % 10000) * $basisPoints + 5000, 10000);
            } else {
                $amount = (int) $value;
                if ((float) $value !== (float) $amount) {
                    throw ValidationException::withMessages(["order_discounts.$index.value" => 'Số tiền chiết khấu phải là số nguyên đồng.']);
                }
            }
            if ($amount < 1 || $amount > $choice['remaining']) {
                throw ValidationException::withMessages(["order_discounts.$index.value" => 'Chiết khấu phải từ 1 đ và không vượt số còn phải thu của '.$choice['label'].'.']);
            }

            $left = $amount;
            $applied = [];
            foreach ($choice['lines'] as $key => $line) {
                $part = min($left, max(0, $line['remaining']));
                if ($part > 0) {
                    $applied[] = ['key' => $key, 'signature' => $line['signature'], 'amount' => $part];
                    $left -= $part;
                }
            }
            $date = $choice['date'];
            $days[$date] = ($days[$date] ?? 0) + $amount;
            $allocations[] = [
                'date' => $date, 'label' => $choice['label'], 'base' => $choice['base'],
                'mode' => $input['mode'], 'value' => $value, 'amount' => $amount, 'lines' => $applied,
            ];
        }

        return [
            'amount' => array_sum($days), 'days' => $days, 'order_allocations' => $allocations, 'type' => self::OTHER_DISCOUNT,
            'note' => $data['review_note'], 'created_at' => now()->toIso8601String(), 'created_by' => $actor,
        ];
    }

    private function purchaseAllocation(array $customer, Collection $entries, string $today, bool $applyReviews = true, ?array $heldByDate = null): array
    {
        $policy = $customer['policy'];

        return app(CustomerDebtPaymentAllocation::class)->reconcile(
            $entries->values()->all(), $policy['settlement_method'], $customer['customer_id'],
            array_filter($policy['settlement_changes'], fn ($date) => $date <= $today, ARRAY_FILTER_USE_KEY),
            app(CustomerDebtManualAllocationService::class)->records($customer),
            reviewCredits: $applyReviews ? ($heldByDate ?? $this->reviewCredits($customer)) : [],
            orderDiscounts: $applyReviews ? $this->orderDiscountCredits($customer) : [],
        );
    }

    public function purchaseDays(array $customer, Collection $rows, bool $applyReviews = true): Collection
    {
        $today = today()->toDateString();
        $entries = collect($customer['entries'] ?? [])->where('date', '<=', $today);
        if ($entries->isEmpty()) {
            return collect();
        }
        $allocator = app(CustomerDebtPaymentAllocation::class);
        $heldByDate = $applyReviews ? $this->reviewCredits($customer) : [];
        $discountByDate = [];
        foreach ($applyReviews ? $this->reviews($customer) : [] as $review) {
            if ($review['type'] === self::OTHER_DISCOUNT && !isset($review['released_at']) && empty($review['order_allocations'])) {
                foreach ($review['days'] as $date => $amount) {
                    $discountByDate[$date] = ($discountByDate[$date] ?? 0) + $amount;
                }
            }
        }
        $allocations = $this->purchaseAllocation($customer, $entries, $today, $applyReviews, $heldByDate);

        return $entries->where('type', 'sale')->groupBy('date')->sortKeysDesc()
            ->map(function ($sales, $date) use ($allocator, $allocations, $rows, $heldByDate, $discountByDate) {
                $lines = $sales->map(fn ($entry) => $allocations['lines'][$allocator->key($entry)]);
                $remaining = (int) $lines->sum('remaining');
                $held = (int) $lines->sum('held');
                $discount = max(0, $held - (($heldByDate[$date] ?? 0) - ($discountByDate[$date] ?? 0)));
                $due = (int) $lines->sum('amount');
                $paid = (int) $lines->sum('paid');
                $previousVoucher = $rows->last(fn ($row) => isset($row['purchase_days'][$date])
                    || (empty($row['amount_only']) && empty($row['purchase_days']) && $row['new_amount'] > 0 && $date <= $row['through']));

                return [
                    'date' => $date,
                    'sales' => (int) $sales->sum('amount'),
                    'due' => $due,
                    'sale_offset' => (int) $lines->sum('sale_offset'),
                    'paid' => $paid,
                    'remaining' => $remaining,
                    'held' => $held,
                    'discount' => $discount,
                    'can_review_paid' => !isset($heldByDate[$date]) && $due > 0 && $remaining <= 0 && $paid >= $due,
                    'count' => $sales->count(),
                    'covered' => $previousVoucher !== null,
                    'selectable' => $remaining > 0,
                    'previous_voucher' => $previousVoucher ? ['id' => $previousVoucher['id'], 'number' => $previousVoucher['number']] : null,
                ];
            });
    }

    public static function periodicMenuCacheKey(): string
    {
        return 'customer-debt-periodic-menu:'.today(config('app.display_timezone') ?: config('app.timezone'))->toDateString();
    }

    public function scheduledOrderClose(array $customer, Collection $requests, Collection $uncovered): ?\Carbon\CarbonImmutable
    {
        $last = $requests->max('cycle_close');
        $start = $last ? \Carbon\CarbonImmutable::parse($last)->addDay()->toDateString()
            : collect($customer['entries'])->where('type', 'sale')->where('amount', '>', 0)->min('date');
        $purchase = $uncovered->where('date', '>=', $start)->min('date');
        if (! $purchase || ! $start) {
            return null;
        }
        $rules = app(CustomerDebtPolicyService::class);
        $policy = $customer['policy'];

        return $rules->cycleDates($policy, $rules->periodStart($policy, $start, $purchase))[0];
    }

    public function duePeriodicRequests(Collection $customers): Collection
    {
        $today = \Carbon\CarbonImmutable::today(config('app.display_timezone') ?: config('app.timezone'));
        $todayDate = $today->toDateString();
        $policies = app(CustomerDebtPolicyService::class);

        return $customers->filter(fn ($customer) => ($customer['balance'] ?? 0) > 0
            && CustomerDebtPolicyService::currentSettlementMethod($customer['policy'], $todayDate) === 'cycle'
            && ($customer['policy']['cycle_type'] === 'latest_order' || ($customer['alerts']['cycle_close_date'] ?? '9999-12-31') <= $todayDate))
            ->map(function (array $customer) use ($today, $todayDate, $policies) {
                $requests = $this->storedRows($customer)->whereNull('voided_at')->where('type', 'payment-request');
                if ($requests->contains(fn ($row) => Carbon::parse($row['created_at'])->timezone($today->timezone)->toDateString() === $todayDate)) {
                    return null;
                }

                $uncovered = $this->purchaseDays($customer, $requests)->where('selectable', true)->where('covered', false);
                if ($uncovered->isEmpty()) {
                    return null;
                }
                $policy = $customer['policy'];
                if ($policy['cycle_type'] === 'latest_order') {
                    $close = $this->scheduledOrderClose($customer, $requests, $uncovered);
                    if (! $close) {
                        return null;
                    }
                    $due = $close;
                } else {
                    $anchor = \Carbon\CarbonImmutable::parse($uncovered->min('date'));
                    while (true) {
                        [$close, $due] = $policies->cycleDates($policy, $anchor);
                        if (!$requests->contains('cycle_close', $close->toDateString())) {
                            break;
                        }
                        $anchor = $close->addDay();
                    }
                }
                if ($close->toDateString() > $todayDate || $requests->contains('cycle_close', $close->toDateString())
                    || $uncovered->where('date', '<=', $close->toDateString())->isEmpty()) {
                    return null;
                }

                return [
                    'name' => $customer['name'],
                    'identity' => $policies->identity($customer),
                    'closes_on' => $close,
                    'due_on' => $due,
                    'overdue' => $close->toDateString() < $todayDate,
                ];
            })->filter()->sortBy(fn ($row) => [$row['closes_on']->toDateString(), $row['name']])->values();
    }

    /** The caller holds the customer debt write lock. */
    public function closePeriodic(array $customer, string $close, string $due, int $actor, bool $scheduled = true): ?array
    {
        $requests = $this->storedRows($customer)->whereNull('voided_at')->where('type', 'payment-request');
        $timezone = config('app.display_timezone') ?: config('app.timezone');
        $today = today($timezone)->toDateString();
        if ($existing = $requests->last(fn ($row) => \Carbon\Carbon::parse($row['created_at'])->timezone($timezone)->toDateString() === $today)) {
            return ['id' => $existing['id'], 'outcome' => 'existing_today'];
        }
        if (($customer['policy']['cycle_type'] ?? null) === 'latest_order') {
            $days = $this->purchaseDays($customer, $requests)->where('selectable', true)->where('covered', false);
            $scheduled = $this->scheduledOrderClose($customer, $requests, $days)?->toDateString() === $close;
        }
        if (!$scheduled) {
            return null;
        }
        if ($existing = $requests->firstWhere('cycle_close', $close)) {
            return ['id' => $existing['id'], 'outcome' => 'existing_cycle'];
        }
        if ($this->purchaseDays($customer, collect())->where('date', '<=', $close)->where('selectable', true)->isEmpty()) {
            return null;
        }

        $voucher = $this->save($customer, [
            // Use the same computed values that the normal voucher editor validates.
            'revision' => $this->revision($customer, $this->rows($customer)), 'type' => 'payment-request', 'through' => $close,
            'cycle_close' => $close, 'cycle_due' => $due, 'paid' => 0,
        ], $actor);

        return ['id' => $voucher['id'], 'outcome' => 'created'];
    }

    /** The caller holds the customer debt write lock. */
    public function save(array $customer, array $data, int $actor): array
    {
        $stored = $this->storedRows($customer);
        $rows = $this->balances($customer, $stored->whereNull('voided_at'));
        if (! hash_equals($this->revision($customer, $rows), $data['revision'])) {
            throw ValidationException::withMessages(['revision' => 'Dữ liệu phiếu hoặc công nợ đã thay đổi. Vui lòng tải lại trang.']);
        }

        $id = $data['voucher_id'] ?? (string) Str::uuid();
        $existing = $rows->get($id);
        abort_if(isset($data['voucher_id']) && ! $existing, 404);
        $sequence = $existing['sequence'] ?? ((int) $stored->max('sequence') + 1);
        $dates = $data['purchase_dates'] ?? [];
        $amountOnly = (bool) ($existing['amount_only'] ?? ($data['amount_only'] ?? false));
        $through = $existing['through'] ?? ($amountOnly ? today()->toDateString() : ($dates === [] ? $data['through'] : max($dates)));

        $type = $existing['type'] ?? $data['type'];
        $number = mb_strtoupper(trim($data['number'] ?? ''));
        if ($number === '') {
            $number = $existing['number'] ?? sprintf('%s-%04d', $type === 'receipt' ? 'PT' : 'DNTT', $sequence);
        }
        if ($stored->except($id)->contains(fn ($row) => mb_strtoupper($row['number']) === $number)) {
            throw ValidationException::withMessages(['number' => 'Số phiếu này đã được sử dụng cho khách hàng.']);
        }

        $purchaseDays = $existing['purchase_days'] ?? [];
        $byPurchaseDays = $existing['by_purchase_days'] ?? ($purchaseDays !== []);
        $editPurchaseDays = $existing && !empty($data['edit_purchase_days']);
        if ($editPurchaseDays && isset($existing['fixed_amount'])) {
            throw ValidationException::withMessages(['purchase_dates' => 'Phiếu có số tiền nhập riêng giữ nguyên các ngày mua đã lập.']);
        }
        if ($editPurchaseDays && !$byPurchaseDays) {
            throw ValidationException::withMessages(['purchase_dates' => 'Phiếu cũ không có chi tiết ngày mua để sửa.']);
        }

        if ($amountOnly && !$existing) {
            $allDays = $this->purchaseDays($customer, collect());
        } elseif (!$existing || $editPurchaseDays) {
            $allDays = $this->purchaseDays($customer, collect());
            $available = $allDays->where('selectable', true);
            if (!$existing && $dates === []) {
                $dates = $available->where('date', '<=', $through)->keys()->all();
            }
            $addedDates = array_diff($dates, array_keys($purchaseDays));
            if ($available->only($addedDates)->count() !== count($addedDates)) {
                throw ValidationException::withMessages(['purchase_dates' => 'Có ngày hết số phải thu hoặc không còn trong danh sách mua hàng. Vui lòng kiểm tra lại.']);
            }
            $purchaseDays = $available->only($dates)->pluck('remaining', 'date')->all();
            ksort($purchaseDays);
            $byPurchaseDays = $editPurchaseDays || !empty($data['purchase_dates']);
            if ($dates !== []) {
                $through = max($through, max($dates));
            }
        }
        $fixedAmount = $existing['fixed_amount'] ?? ($data['fixed_amount'] ?? null);
        $fixedBaselines = $existing['fixed_amount_baselines'] ?? [];
        if ($amountOnly && !$existing) {
            $fixedAmount = (int) $fixedAmount;
            if ($type !== 'payment-request' || $fixedAmount < 1 || $fixedAmount > $allDays->sum('remaining')) {
                throw ValidationException::withMessages(['fixed_amount' => 'Nhập số tiền đề nghị lớn hơn 0 và không vượt tổng công nợ còn phải thu.']);
            }
        } elseif (!$existing && $fixedAmount !== null) {
            $fixedAmount = (int) $fixedAmount;
            if ($type !== 'payment-request' || $fixedAmount < 1 || $fixedAmount > array_sum($purchaseDays)) {
                throw ValidationException::withMessages(['fixed_amount' => 'Số tiền đề nghị phải lớn hơn 0 và không vượt số còn phải thu của các ngày mua.']);
            }

            $left = $fixedAmount;
            foreach ($purchaseDays as $date => $amount) {
                if ($left === 0) {
                    unset($purchaseDays[$date]);
                    continue;
                }
                $fixedBaselines[$date] = ['remaining' => $amount, 'held' => $allDays->get($date)['held']];
                $purchaseDays[$date] = min($amount, $left);
                $left -= $purchaseDays[$date];
            }
            $byPurchaseDays = true;
        }
        $newAmount = $amountOnly ? $fixedAmount : (!$existing || $byPurchaseDays ? array_sum($purchaseDays) : $existing['new_amount']);

        $repaymentAmount = array_key_exists('repayment_amount', $data)
            ? (int) $data['repayment_amount']
            : (int) ($existing['repayment_amount'] ?? 0);
        if ($repaymentAmount > $newAmount) {
            throw ValidationException::withMessages(['repayment_amount' => 'Thu công nợ không được vượt số phải thu của phiếu.']);
        }

        $voucher = [
            'id' => $id, 'sequence' => $sequence, 'type' => $type, 'number' => $number, 'through' => $through,
            'new_amount' => $newAmount, 'purchase_days' => $purchaseDays, 'by_purchase_days' => $byPurchaseDays,
            'paid' => (int) $data['paid'], 'method' => $data['method'] ?? null, 'note' => $data['note'] ?? null,
            'documents' => $existing['documents'] ?? [], 'created_at' => $existing['created_at'] ?? now()->toIso8601String(),
            'created_by' => $existing['created_by'] ?? $actor, 'updated_at' => now()->toIso8601String(), 'updated_by' => $actor,
        ];
        if ($amountOnly) {
            $voucher['amount_only'] = true;
            if (!$existing) {
                $voucher['paid'] = 0;
                $voucher['method'] = null;
            }
        }
        if ($fixedAmount !== null) {
            $voucher['fixed_amount'] = $fixedAmount;
            $voucher['fixed_amount_baselines'] = $fixedBaselines;
            if (!$existing) {
                $voucher['total_debt_at_issue'] = (int) $allDays->sum('remaining');
            } elseif (isset($existing['total_debt_at_issue'])) {
                $voucher['total_debt_at_issue'] = $existing['total_debt_at_issue'];
            }
        }
        $voucher += array_intersect_key($existing ?? $data, array_flip(['cycle_close', 'cycle_due']));
        if ($type === 'payment-request') {
            $voucher['collection_receipt_number'] = $existing['collection_receipt_number'] ?? 'PT-'.($existing['number'] ?? $number);
        }
        if ($type === 'payment-request' && $voucher['paid'] > 0) {
            $changedPayment = $voucher['paid'] !== ($existing['paid'] ?? 0);
            $voucher['payment_recorded_at'] = $changedPayment ? now()->toIso8601String() : ($existing['payment_recorded_at'] ?? null);
            $voucher['payment_recorded_by'] = $changedPayment ? $actor : ($existing['payment_recorded_by'] ?? $existing['updated_by'] ?? null);
        }
        if ((!$existing && $newAmount <= 0)
            || ($voucher['paid'] > $newAmount && ($voucher['paid'] !== ($existing['paid'] ?? null) || $newAmount !== $existing['new_amount']))) {
            throw ValidationException::withMessages(['paid' => 'Phiếu mới phải có số phải thu. Số tiền đã thu không được vượt số phải thu của phiếu.']);
        }
        if ($repaymentAmount > 0) {
            $voucher['repayment_amount'] = $repaymentAmount;
            if ($voucher['paid'] >= $newAmount) {
                $voucher['repayment_paid_at'] = $existing['repayment_paid_at'] ?? now()->toIso8601String();
            }
        }

        $files = $data['documents'] ?? [];
        if ($newAmount > 0 && $voucher['paid'] >= $newAmount && $voucher['documents'] === [] && $files === []) {
            throw ValidationException::withMessages(['documents' => 'Phiếu đã thanh toán đủ cần có chứng từ.']);
        }

        $disk = Storage::disk('local');
        $paths = [];
        try {
            foreach ($files as $file) {
                $documentId = (string) Str::uuid();
                $path = $disk->putFileAs("customer-debt-vouchers/{$id}", $file, $documentId.'.'.$file->extension(), 'private');
                if (! $path) {
                    throw new \RuntimeException('Không thể lưu chứng từ phiếu.');
                }
                $paths[] = $path;
                $name = preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName())));
                $voucher['documents'][] = ['id' => $documentId, 'path' => $path, 'name' => Str::limit($name ?: 'Chứng từ', 200, '')];
            }
            DB::transaction(fn () => Setting::set($this->prefix($customer).$id, json_encode($voucher, JSON_THROW_ON_ERROR)));
        } catch (\Throwable $exception) {
            $disk->delete($paths);

            throw $exception;
        }

        if ($type === 'payment-request') {
            Cache::forget(self::periodicMenuCacheKey());
        }

        return $voucher;
    }

    /** The caller holds the customer debt write lock. */
    public function void(array $customer, string $id, string $revision, int $actor): array
    {
        $stored = $this->storedRows($customer);
        $active = $stored->whereNull('voided_at');
        $voucher = $active->get($id);
        abort_unless($voucher, 404);
        if (! hash_equals($this->revision($customer, $this->balances($customer, $active)), $revision)) {
            throw ValidationException::withMessages(['revision' => 'Dữ liệu phiếu đã thay đổi. Vui lòng tải lại trang trước khi gỡ.']);
        }
        $voucher['voided_at'] = now()->toIso8601String();
        $voucher['voided_by'] = $actor;
        Setting::set($this->prefix($customer).$id, json_encode($voucher, JSON_THROW_ON_ERROR));

        if ($voucher['type'] === 'payment-request') {
            Cache::forget(self::periodicMenuCacheKey());
        }

        return $voucher;
    }

}
