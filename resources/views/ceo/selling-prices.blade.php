@extends('layouts.ceo')

@section('title', 'Thiết lập giá bán')

@section('content')
<div class="container-fluid py-3">
    <h1 class="h4 mb-3">Thiết lập giá bán</h1>

    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <form class="d-flex flex-wrap align-items-end gap-2 mb-3" method="GET" action="{{ route('ceo.selling-prices.index') }}">
        <div>
            <label for="pricing-product" class="form-label">Sản phẩm nguyên con</label>
            <select id="pricing-product" class="form-select" name="product" required>
                <option value="">Chọn sản phẩm</option>
                @foreach($products as $option)
                    <option value="{{ $option->id }}" @selected($product?->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
        <button class="btn btn-outline-primary">Xem bảng giá</button>
    </form>

    @if($product)
        <form method="POST" action="{{ route('ceo.selling-prices.update', $product) }}" id="selling-prices"
            data-min-discount="{{ \App\Services\CeoSellingPriceService::MIN_DISCOUNT }}">
            @csrf
            <div class="card mb-3">
                <div class="card-body">
                    <label for="base-price" class="form-label fw-semibold">Giá bán nguyên con (đ/kg)</label>
                    <input type="number" name="base_price" id="base-price" class="form-control" style="max-width: 240px"
                        min="1" max="99999999" step="1" required value="{{ old('base_price', $basePrice ?: '') }}">
                    <p class="form-text mb-0">
                        Giá đề xuất = giá nguyên con × tỷ lệ khối lượng. Mặt hàng bán theo đơn vị được quy đổi theo khối lượng mỗi đơn vị.
                        Giá Min mặc định thấp hơn giá bán 2.000 đ. Bạn có thể sửa cả hai giá.
                    </p>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Chọn áp dụng</th>
                                <th scope="col">Sản phẩm / biến thể</th>
                                <th scope="col" class="text-end">Tỷ lệ khối lượng</th>
                                <th scope="col" class="text-end">Giá hiện tại</th>
                                <th scope="col" class="text-end">Giá TB 1 tháng</th>
                                <th scope="col">Giá bán mới</th>
                                <th scope="col">Giá Min</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($rows as $id => $row)
                                @php
                                    $variant = $row['variant'];
                                    $name = $variant->product->name.($variant->name ? ' · '.$variant->name : '');
                                    $saved = $draft['rows'][$id] ?? [];
                                    $automatic = $row['factor'] !== null && $basePrice > 0 ? max(1, (int) round($basePrice * $row['factor'])) : null;
                                    $price = ($saved['override_price'] ?? false) ? $saved['price'] : $automatic;
                                    $min = ($saved['override_min'] ?? false) ? $saved['min_price'] : ($price === null ? null : max(0, $price - \App\Services\CeoSellingPriceService::MIN_DISCOUNT));
                                @endphp
                                <tr data-pricing-row data-factor="{{ $row['factor'] }}">
                                    <td class="text-center">
                                        <input type="checkbox" class="form-check-input" name="selected[]" value="{{ $id }}"
                                            aria-label="Áp dụng giá cho {{ $name }}" @checked(in_array($id, (array) old('selected', [])))>
                                    </td>
                                    <th scope="row" class="fw-semibold">
                                        {{ $name }}
                                        @if($variant->sku)<div class="small text-muted fw-normal">{{ $variant->sku }}</div>@endif
                                    </th>
                                    <td class="text-end text-nowrap">
                                        {{ $row['percentage'] === null ? 'Cần nhập giá' : rtrim(rtrim(number_format($row['percentage'], 3, ',', '.'), '0'), ',').'%' }}
                                    </td>
                                    <td class="text-end text-nowrap">{{ $row['current'] > 0 ? number_format($row['current'], 0, ',', '.').' đ/'.$row['unit'] : '—' }}</td>
                                    <td class="text-end text-nowrap">{{ $averages->has($id) ? number_format($averages[$id], 0, ',', '.').' đ/'.$row['unit'] : '—' }}</td>
                                    <td>
                                        <div class="input-group input-group-sm flex-nowrap" style="min-width: 155px">
                                            <input type="number" class="form-control" name="rows[{{ $id }}][price]"
                                                min="1" max="99999999" step="1" value="{{ old("rows.$id.price", $price) }}"
                                                aria-label="Giá bán mới của {{ $name }}" data-price
                                                data-override="{{ ($saved['override_price'] ?? false) || session()->hasOldInput("rows.$id.price") ? '1' : '0' }}">
                                            <span class="input-group-text">đ/{{ $row['unit'] }}</span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="input-group input-group-sm flex-nowrap" style="min-width: 155px">
                                            <input type="number" class="form-control" name="rows[{{ $id }}][min_price]"
                                                min="0" max="99999999" step="1" value="{{ old("rows.$id.min_price", $min) }}"
                                                aria-label="Giá Min của {{ $name }}" data-min
                                                data-override="{{ ($saved['override_min'] ?? false) || session()->hasOldInput("rows.$id.min_price") ? '1' : '0' }}">
                                            <span class="input-group-text">đ/{{ $row['unit'] }}</span>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="card-footer d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span class="small text-muted">Giá TB tính theo lượng hàng đã bán trong một tháng gần nhất.</span>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" name="action" value="save" class="btn btn-outline-primary">Lưu thiết lập</button>
                        <button type="submit" name="action" value="apply" class="btn btn-primary">Áp dụng giá bán</button>
                    </div>
                </div>
            </div>
        </form>
        <script src="{{ asset('js/ceo-selling-prices.js') }}" defer></script>
    @endif
</div>
@endsection
