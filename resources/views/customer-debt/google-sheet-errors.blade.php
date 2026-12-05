<section id="google-sheet-errors" class="card mb-3" aria-labelledby="google-sheet-errors-title">
    <div class="card-body">
        <h2 id="google-sheet-errors-title" class="h5">Google Sheet · {{ count($pendingGoogleUpdate['rows']) }} dòng chờ xem xét</h2>
        <p class="text-muted mb-3">Các dòng hợp lệ đã được cập nhật. Nếu muốn đưa một dòng đang làm dở vào báo cáo, hãy bổ sung thông tin rồi bấm <strong>Áp dụng</strong> ở cuối dòng. Bạn có thể để lại các dòng còn lại để xem sau.</p>
        @foreach($pendingGoogleUpdate['rows'] as $key => $issue)
            <form method="POST" action="{{ route('customer-debt.report.google-sheet.apply') }}" class="border-top py-3">
                @csrf
                <input type="hidden" name="batch" value="{{ $pendingGoogleUpdate['id'] }}">
                <input type="hidden" name="row" value="{{ $key }}">
                <div class="fw-semibold">{{ $issue['tab'] }} · Dòng {{ $issue['row'] }}</div>
                @if($issue['context'] !== '')<div class="small">{{ $issue['context'] }}</div>@endif
                <div class="small text-muted mb-2">{{ $issue['message'] }}</div>
                <div class="row g-2 align-items-end">
                    @foreach($issue['fields'] as $column => $label)
                        @php($fieldId = 'sheet-error-'.$loop->parent->iteration.'-'.$column)
                        <div class="col-6 col-md">
                            <label class="form-label small" for="{{ $fieldId }}">{{ $label }}</label>
                            <input class="form-control form-control-sm" id="{{ $fieldId }}" name="cells[{{ $column }}]" maxlength="1000"
                                   value="{{ old('batch') === $pendingGoogleUpdate['id'] && old('row') === $key ? old('cells.'.$column, $issue['cells'][$column] ?? '') : ($issue['cells'][$column] ?? '') }}">
                        </div>
                    @endforeach
                    <div class="col-auto"><button type="submit" class="btn btn-primary btn-sm">Áp dụng</button></div>
                </div>
            </form>
        @endforeach
    </div>
</section>
