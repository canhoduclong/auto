@foreach($discountsByDate[$date] ?? [] as $discount)
    @php
        $discountValue = $discount['percent'] !== null
            ? rtrim(rtrim(number_format($discount['percent'], 2, ',', '.'), '0'), ',').'%'
            : number_format($discount['amount'], 0, ',', '.').' đ';
        $discountLabel = ($discount['order'] ? $discount['order'].' · ' : '').'đã chiết khấu '.$discountValue;
    @endphp
    <span class="voucher-discount-label">({{ $discountLabel }})</span>
@endforeach
