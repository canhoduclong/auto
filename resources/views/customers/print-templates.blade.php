@extends('layouts.admin')

@section('title', 'Mẫu in theo nhóm khách hàng')

@section('content')
@php
    use App\Services\CustomerPrintTemplates;
@endphp
<div class="container py-4">
    <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-3">
        <div>
            <h1 class="h4 mb-1">Mẫu in theo nhóm khách hàng</h1>
            <p class="text-muted mb-0">Chọn mẫu cho từng loại phiếu. Khách chưa phân loại áp dụng nhóm Khác.</p>
        </div>
        <a href="{{ route('customers.index') }}" class="btn btn-sm btn-outline-secondary">Danh sách khách hàng</a>
    </div>
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ route('admin.customer-print-templates.update') }}">
        @csrf
        @method('PUT')
        <div class="row g-3">
            @foreach(CustomerPrintTemplates::CUSTOMER_KINDS as $kind => $label)
                <div class="col-md-4">
                    <fieldset class="border rounded bg-white p-3 h-100">
                        <legend class="h6 fw-bold mb-3">{{ $label }}</legend>
                        @foreach(CustomerPrintTemplates::DOCUMENTS as $document => $title)
                            <div @class(['mb-3' => !$loop->last])>
                                <label for="print-{{ $kind }}-{{ $document }}" class="form-label">{{ $title }}</label>
                                <select class="form-select form-select-sm" name="templates[{{ $kind }}][{{ $document }}]"
                                        id="print-{{ $kind }}-{{ $document }}">
                                    @foreach(CustomerPrintTemplates::TEMPLATES as $value => $name)
                                        <option value="{{ $value }}" @selected(old("templates.$kind.$document", $selections[$kind][$document] ?? CustomerPrintTemplates::DEFAULT_TEMPLATE) === $value)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </fieldset>
                </div>
            @endforeach
        </div>
        <button class="btn btn-primary mt-3" type="submit">Lưu cấu hình</button>
    </form>
</div>
@endsection
