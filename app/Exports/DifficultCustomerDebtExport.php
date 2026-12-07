<?php

namespace App\Exports;

use App\Services\CustomerDebtPolicyService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class DifficultCustomerDebtExport extends DefaultValueBinder implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithStrictNullComparison
{
    public function __construct(private readonly Collection $rows, private readonly bool $showPeriod) {}

    public function headings(): array
    {
        return array_merge(
            ['STT', 'Mã KH', 'Tên khách hàng', 'Sale', 'Doanh thu', 'Tặng', 'Thanh toán', 'Công nợ tổng', 'Công nợ thực tế đang theo dõi'],
            $this->showPeriod ? ['Công nợ phát sinh'] : [],
            ['Chưa mua (ngày)', 'Chưa thanh toán (ngày)', 'Trạng thái', 'Cảnh báo'],
        );
    }

    public function collection(): Collection
    {
        return $this->rows->map(function (array $row, int $index) {
            $alerts = $row['alerts'] ?? [];
            $warning = array_filter([
                CustomerDebtPolicyService::PAYMENT_FORMS[CustomerDebtPolicyService::currentSettlementMethod($row['policy'])],
                ($alerts['threshold_reached'] ?? false) ? (($alerts['above_threshold'] ?? false) ? 'Vượt ngưỡng công nợ' : 'Chạm ngưỡng công nợ') : null,
                ($alerts['overdue_days'] ?? 0) > 0 ? 'Trễ '.$alerts['overdue_days'].' ngày' : null,
                $row['recovery']['label'],
            ]);
            $available = $row['data_available'];

            return array_merge([
                $index + 1, (string) $row['code'], $row['name'], $row['sale_label'],
                $available ? $row['sales'] : null,
                $available ? $row['gifts'] : null,
                $available ? $row['payments'] : null,
                $available ? $row['balance'] : null,
                $row['tracked_balance'],
            ], $this->showPeriod ? [$row['period_increase']] : [], [
                $row['days_without_purchase'],
                $row['days_without_payment'] ?? (!empty($row['payment_date_unknown']) ? 'Chưa rõ ngày' : 'Chưa có'),
                $row['collection']['label'],
                implode(' · ', $warning),
            ]);
        });
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value) && (in_array($cell->getColumn(), ['B', 'C', 'D'], true) || ! is_numeric($value))) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnFormats(): array
    {
        return array_fill_keys(range('E', $this->showPeriod ? 'J' : 'I'), '#,##0');
    }
}
