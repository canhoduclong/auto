<?php

namespace App\Exports;

use App\Enums\ProductUnit;
use App\Support\QuantityByUnit;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class DailySalesExport extends DefaultValueBinder implements FromQuery, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithMapping, WithStrictNullComparison
{
    public function __construct(private readonly Builder $rows) {}

    public function query(): Builder
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Mã đơn', 'Ưu tiên', 'Ngày tạo', 'Ngày giao', 'Sale', 'Mã khách', 'Khách hàng',
            'Hàng hóa', 'Size', 'Số lượng', 'ĐVT', 'Khối lượng (kg)', 'Giá HL',
            'Đơn giá', 'Thành tiền', 'Phí giao hàng thu khách', 'Điều chỉnh',
        ];
    }

    public function map($row): array
    {
        $unit = ProductUnit::tryFrom($row->product_unit ?? '')?->label() ?? 'Cái';

        return [
            (string) ($row->order_code ?: '#'.$row->order_id_val),
            $row->daily_sequence === null ? null : (int) $row->daily_sequence,
            $row->created_date ? Date::dateTimeToExcel(Carbon::parse($row->created_date)->startOfDay()) : null,
            $row->delivery_date ? Date::dateTimeToExcel(Carbon::parse($row->delivery_date)->startOfDay()) : null,
            (string) $row->sale_name,
            (string) $row->customer_code,
            (string) $row->customer_name,
            (string) $row->product_name,
            (string) $row->variant_size,
            (float) $row->eff_qty,
            $unit,
            QuantityByUnit::hasWeight($unit) && (float) $row->eff_weight > 0 ? (float) $row->eff_weight : null,
            (float) $row->company_price,
            (float) $row->eff_price,
            (float) $row->eff_total,
            (float) $row->customer_shipping_fee,
            (float) $row->price_adjustment,
        ];
    }

    public function columnFormats(): array
    {
        return [
            'C' => 'dd/mm/yyyy', 'D' => 'dd/mm/yyyy',
            'J' => '#,##0.###', 'L' => '#,##0.###',
            'M' => '#,##0', 'N' => '#,##0', 'O' => '#,##0', 'P' => '#,##0', 'Q' => '#,##0',
        ];
    }

    public function columnWidths(): array
    {
        return ['A' => 22, 'B' => 10, 'C' => 13, 'D' => 13, 'E' => 20, 'F' => 14, 'G' => 32, 'H' => 30,
            'I' => 10, 'J' => 12, 'K' => 10, 'L' => 16, 'M' => 14, 'N' => 14, 'O' => 16, 'P' => 25, 'Q' => 14];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
