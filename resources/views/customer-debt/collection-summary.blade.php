@php
    $start = \Carbon\Carbon::parse($from ?: $summary['firstDate'])->format('d/m/Y');
    $end = \Carbon\Carbon::parse($to ?: $summary['lastDate'])->format('d/m/Y');
    $periodLabel = $start === $end ? 'Ngày '.$start : 'Từ '.$start.' đến '.$end;
    $money = fn ($value) => number_format($value, 0, ',', '.');
    $fileName = 'bang-ke-thu-'.str_replace('/', '-', $start.($start === $end ? '' : '_'.$end));
@endphp
<style id="collection-sheet-style">
    .collection-sheet {
        box-sizing:border-box; width:100%; max-width:940px; margin:auto; padding:3% 4%;
        background:#faf7f2; color:#4c2826; font:16px/1.45 Arial,sans-serif;
        print-color-adjust:exact; -webkit-print-color-adjust:exact;
    }
    .collection-sheet h2 {font:bold 26px/1.3 Arial,sans-serif; text-align:center; margin:0; color:inherit}
    .collection-sheet .period {text-align:center; margin:8px 0 20px}
    .collection-sheet table {width:100%; border-spacing:0; border-collapse:separate; color:inherit; font:inherit}
    .collection-sheet th, .collection-sheet td {padding:12px 16px; text-align:left; vertical-align:middle}
    .collection-sheet th {background:#4c2826; color:white; font-weight:bold}
    .collection-sheet th:first-child {border-radius:9px 0 0 9px}
    .collection-sheet th:last-child {border-radius:0 9px 9px 0}
    .collection-sheet tr {break-inside:avoid}
    .collection-sheet td {background:white; font-size:20px; font-weight:bold}
    .collection-sheet tbody tr:nth-child(even) td {background:#efe9dc}
    .collection-sheet tr > :first-child {text-align:center; width:1%}
    .collection-sheet td:first-child {font-weight:normal}
    .collection-sheet td:nth-child(2) {overflow-wrap:anywhere}
    .collection-sheet tr > :last-child {text-align:right}
    .collection-sheet td:last-child {white-space:nowrap; font-variant-numeric:tabular-nums}
    .collection-sheet .grand {display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between;
        gap:8px; margin-top:16px; padding:14px 20px; border-radius:9px; background:#4c2826; color:white; font-weight:bold; break-inside:avoid}
    .collection-sheet .grand strong {color:#ffe669; font-size:28px}
    .collection-sheet footer {margin-top:22px; font-size:14px; break-before:avoid}
    @media screen and (max-width:600px) {
        .collection-sheet {font-size:12px; padding:14px 8px}
        .collection-sheet h2 {font-size:18px}
        .collection-sheet td {font-size:14px}
        .collection-sheet th,.collection-sheet td {padding:9px 5px}
        .collection-sheet .grand {padding:10px}
        .collection-sheet .grand strong {font-size:19px}
    }
    @media print {
        .collection-sheet {padding:0; font-size:12px}
        .collection-sheet h2 {font-size:21px}
        .collection-sheet td {font-size:15px}
        .collection-sheet .grand strong {font-size:21px}
    }
</style>
<section class="card mt-3" aria-labelledby="collection-title">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="small text-muted me-auto">Gộp số tiền còn lại theo khách hàng trên tất cả các trang đã lọc.</span>
            <button type="button" class="btn btn-outline-primary" id="collection-png">Tải ảnh PNG</button>
            <button type="button" class="btn btn-primary" id="collection-print">In / Lưu PDF</button>
        </div>
        <article class="collection-sheet" id="collection-sheet" data-file="{{ $fileName }}">
            <h2 id="collection-title">BẢNG KÊ CÔNG NỢ CẦN THEO DÕI THU</h2>
            <div class="period">{{ $periodLabel }} &nbsp; • &nbsp; Đơn vị: VNĐ</div>
            <table>
                <thead><tr><th scope="col">STT</th><th scope="col">KHÁCH HÀNG</th><th scope="col">SỐ TIỀN CẦN THU</th></tr></thead>
                <tbody>
                    @foreach($summary['customers'] as $customer)
                        <tr><td>{{ $loop->iteration }}</td><td>{{ $customer['name'] }}</td><td>{{ $money($customer['amount']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <div class="grand">
                <span>TỔNG CỘNG &nbsp;•&nbsp; {{ sprintf('%02d', $summary['customers']->count()) }} KHÁCH HÀNG</span>
                <strong>{{ $money($summary['total']) }} đ</strong>
            </div>
            <footer>Nguồn: {{ sprintf('%02d', $summary['count']) }} phiếu đề nghị thanh toán còn phải thu {{ mb_strtolower($periodLabel) }}.</footer>
        </article>
    </div>
</section>
<script defer src="{{ asset('js/html2canvas.min.js') }}"></script>
<script>
(() => {
    const sheet = document.getElementById('collection-sheet');
    const download = document.getElementById('collection-png');
    document.getElementById('collection-print').addEventListener('click', () => {
        const frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;left:-10000px;width:940px;height:800px;border:0';
        document.body.append(frame);
        const doc = frame.contentDocument;
        doc.title = sheet.dataset.file;
        doc.head.append(document.getElementById('collection-sheet-style').cloneNode(true));
        doc.body.append(sheet.cloneNode(true));
        frame.contentWindow.onafterprint = () => frame.remove();
        frame.contentWindow.print();
    });

    download.addEventListener('click', async () => {
        download.disabled = true;
        try {
            const canvas = await window.html2canvas(sheet, {
                logging: false, windowWidth: 1024, scale: Math.min(2, 16000 / sheet.offsetHeight),
                onclone(doc, copy) {
                    const style = doc.getElementById('collection-sheet-style');
                    doc.head.replaceChildren(style);
                    doc.body.replaceChildren(copy);
                    doc.body.style.cssText = 'display:block;margin:0;width:940px';
                }
            });
            const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
            if (!blob) throw new Error();
            const link = document.createElement('a');
            link.download = sheet.dataset.file + '.png';
            link.href = URL.createObjectURL(blob);
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        } catch {
            alert('Không thể tải ảnh. Vui lòng chọn In / Lưu PDF hoặc thu hẹp khoảng ngày.');
        } finally {
            download.disabled = false;
        }
    });
})();
</script>
