<div class="card border-0 shadow-sm">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between gap-2">
        <div>
            <h2 class="h6 mb-1">{{ $isPurchaseHistory ? 'Lấy hàng Google Sheet' : 'Thanh toán Google Sheet' }}</h2>
            @if($sheetLoadedAt)
                <div class="small text-muted">Đồng bộ lúc {{ \Carbon\Carbon::parse($sheetLoadedAt)->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</div>
            @endif
        </div>
        <div>
            {{ number_format($sheetRows->total(), 0, ',', '.') }} dòng ·
            {{ $isPurchaseHistory ? 'Tiền hàng' : 'Thu ròng' }}
            <strong>{{ number_format($sheetAmount, 0, ',', '.') }} đ</strong>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th scope="col">Ngày</th>
                    <th scope="col">Nội dung</th>
                    <th scope="col">Mã đơn</th>
                    @if($isPurchaseHistory)
                        <th scope="col" class="text-end">Số lượng</th>
                        <th scope="col" class="text-end">Khối lượng / SL tính tiền</th>
                        <th scope="col" class="text-end">Đơn giá</th>
                        <th scope="col" class="text-end">Giảm trừ / tặng</th>
                    @endif
                    <th scope="col" class="text-end">{{ $isPurchaseHistory ? 'Tiền hàng' : 'Số tiền' }}</th>
                    <th scope="col">Nguồn Sheet</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sheetRows as $entry)
                    <tr>
                        <td class="text-nowrap">{{ \Carbon\Carbon::parse($entry['date'])->format('d/m/Y') }}</td>
                        <td>{{ ($entry['note'] ?? '') ?: '—' }}</td>
                        <td>{{ ($entry['order_code'] ?? '') ?: '—' }}</td>
                        @if($isPurchaseHistory)
                            <td class="text-end">{{ ($entry['sale_details']['quantity'] ?? '') ?: '—' }}</td>
                            <td class="text-end">{{ ($entry['sale_details']['total_quantity'] ?? '') ?: '—' }}</td>
                            <td class="text-end">{{ ($entry['sale_details']['unit_price'] ?? '') ?: '—' }}</td>
                            <td class="text-end text-nowrap">{{ empty($entry['gift']) ? '—' : number_format($entry['gift'], 0, ',', '.').' đ' }}</td>
                        @endif
                        <td class="text-end text-nowrap">{{ number_format($entry['amount'], 0, ',', '.') }} đ</td>
                        <td>{{ $entry['source_sheet'] ?? ($isPurchaseHistory ? 'nhatkybanhang' : 'Dongtienhoatdong') }} · Dòng {{ $entry['row'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $isPurchaseHistory ? 9 : 5 }}" class="text-center text-muted py-4">
                            Không có {{ $isPurchaseHistory ? 'dòng lấy hàng' : 'dòng thanh toán' }} Google Sheet trong khoảng đã lọc.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($sheetRows->hasPages())
        <div class="card-footer bg-white">{{ $sheetRows->links() }}</div>
    @endif
</div>
