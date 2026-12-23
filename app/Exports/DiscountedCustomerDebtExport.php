<?php

namespace App\Exports;

use App\Services\CustomerDebtVouchers;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class DiscountedCustomerDebtExport implements WithMultipleSheets
{
    public function __construct(private readonly Collection $customers, private readonly Collection $reviews) {}

    public function sheets(): array
    {
        $summary = $details = [];
        foreach ($this->customers as $customer) {
            $identity = [count($summary) + 1, (string) $customer['code'], $customer['name'], $customer['sale_label']];
            $discounts = collect($this->reviews->get($customer['identity'], []))
                ->whereNull('released_at')->where('type', CustomerDebtVouchers::OTHER_DISCOUNT)->where('amount', '>', 0);
            $summary[] = [...$identity, $discounts->count(), $discounts->sum('amount')];

            foreach ($discounts as $discount) {
                $orders = $discount['order_allocations'] ?? [];
                $parts = $orders ?: collect($discount['days'] ?? [])
                    ->map(fn ($amount, $date) => ['date' => $date, 'amount' => $amount])->all();
                foreach ($parts ?: [$discount] as $part) {
                    $details[] = [
                        ...$identity, substr($discount['created_at'] ?? '', 0, 10), $part['date'] ?? '',
                        $orders ? $part['label'] : 'Chiết khấu chung',
                        $part['base'] ?? null,
                        ($part['mode'] ?? null) === 'percent' ? (float) $part['value'] / 100 : null,
                        $part['amount'], $discount['note'] ?? '',
                    ];
                }
            }
        }

        $columns = ['STT khách', 'Mã KH', 'Tên khách hàng', 'Sale'];

        return [
            new CustomerDiscountSheet('Tổng hợp', [...$columns, 'Số khoản', 'Tổng chiết khấu đang áp dụng (đ)'],
                $summary, ['F' => '#,##0']),
            new CustomerDiscountSheet('Chi tiết', [...$columns, 'Ngày tạo', 'Ngày mua', 'Đơn hàng', 'Giá trị tính chiết khấu (đ)', 'Tỷ lệ', 'Chiết khấu (đ)', 'Lý do'],
                $details, ['H' => '#,##0', 'I' => '0.00%', 'J' => '#,##0']),
        ];
    }
}
