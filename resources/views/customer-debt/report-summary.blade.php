<div data-report-summary>
<section class="collection-report-summary" aria-label="Tổng hợp báo cáo công nợ">
        <div class="collection-summary-panel"><header><h2>Tổng hợp danh sách khách đang lọc</h2><span>Toàn bộ lịch sử · Tất cả các trang</span></header><div class="collection-summary-metrics">
            <div><span>Tổng khách hàng</span><strong>{{ number_format($summary['customers'],0,',','.') }} <small>khách</small></strong></div>
            <div><span>Doanh thu bán hàng tổng</span><strong>{{ number_format($summary['sales'],0,',','.') }} <small>đ</small></strong></div>
            <div><span>Công nợ tổng</span><strong class="text-danger">{{ number_format($summary['balance'],0,',','.') }} <small>đ</small></strong></div>
        </div><p>Thanh toán tổng: <b>{{ number_format($summary['payments'],0,',','.') }} đ</b> · Thu ghi nhận sau nhắc: <b>{{ number_format($summary['received'],0,',','.') }} đ</b></p></div>
        <div class="collection-summary-panel collection-summary-period"><header><h2>Phát sinh trong kỳ</h2><span>Thống kê từ ngày <b>{{ \Carbon\Carbon::parse($period['from'])->format('d/m/Y') }}</b> đến ngày <b>{{ \Carbon\Carbon::parse($period['to'])->format('d/m/Y') }}</b></span></header><div class="collection-summary-metrics">
            <div><span>Doanh thu bán hàng</span><strong>{{ number_format($period['sales'],0,',','.') }} <small>đ</small></strong></div>
            <div><span>Thanh toán</span><strong class="text-success">{{ number_format($period['payments'],0,',','.') }} <small>đ</small></strong></div>
            <div><span>{{ $reportSource === 'sheet' ? 'Nợ phát sinh còn lại' : 'Công nợ phát sinh thêm' }}</span><strong class="{{ $period['increase']>0?'text-danger':'text-success' }}">{{ number_format($period['increase'],0,',','.') }} <small>đ</small></strong></div>
        </div><p>Tặng: <b>{{ number_format($period['gifts'],0,',','.') }} đ</b>@if($period['adjustments']!=0) · Điều chỉnh: <b>{{ number_format($period['adjustments'],0,',','.') }} đ</b>@endif · @if($reportSource === 'sheet') Tổng nợ mới còn lại của từng khách sau khi trừ thanh toán trong kỳ và tiền trả dư đầu kỳ. @else Phát sinh thêm = Doanh thu − Tặng − Thanh toán + Điều chỉnh. Số âm là giảm nợ. @endif</p></div>
    </section>
    @if($period['undated_payments']!=0)<div class="small text-muted mb-2">Có {{ number_format($period['undated_payments'],0,',','.') }} đ thanh toán tổng hợp chưa rõ ngày thu; đã tính vào số dư tổng, chưa đưa vào thanh toán trong kỳ.</div>@endif
</div>
