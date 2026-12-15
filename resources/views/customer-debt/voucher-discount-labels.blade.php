@foreach($discountsByDate[$date] ?? [] as $discount)
    @php
        $discountValue = $discount['percent'] !== null
            ? rtrim(rtrim(number_format($discount['percent'], 2, ',', '.'), '0'), ',').'%'
            : number_format($discount['amount'], 0, ',', '.').' đ';
        $orderLabel = $discount['order'] ?? '';
        $discountLabel = ($orderLabel && !preg_match('/^Dòng \d+$/u', $orderLabel) ? $orderLabel.' · ' : '').'đã chiết khấu '.$discountValue;
    @endphp
    <span class="voucher-discount-label">({{ $discountLabel }})</span>
@endforeach
