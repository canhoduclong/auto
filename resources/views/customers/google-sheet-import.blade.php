@extends('layouts.app')
@section('title', 'Import & đồng bộ khách hàng từ Google Sheet')
@section('content')
<div class="sheet-customer-page">
    <header class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3"><div><h3 class="mb-1">{{ $pendingOnly ? 'Khách Google Sheet chờ ghép' : 'Import & đồng bộ khách hàng từ Google Sheet' }}</h3><div class="text-muted small">Nguồn gốc dùng chung với Import Đơn · nhatkybanhang</div></div><a class="btn btn-light" href="{{ route('customers.index') }}">Danh sách khách hàng</a></header>
    @foreach(['success'=>'success','error'=>'danger'] as $key=>$color)
        @if(session($key))<div class="alert alert-{{ $color }}">{{ session($key) }}</div>@endif
    @endforeach
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <div class="card mb-3"><div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div><a href="{{ \App\Services\GoogleSheetOrderImportService::URL }}" target="_blank" rel="noopener">Mở Google Sheet gốc</a>
            @if($snapshot)<div class="text-muted small mt-1">Danh mục khách nguồn đã được lưu để mở lại và tiếp tục ghép.</div>@endif
            <div class="small text-muted mt-1">Chế độ import chỉ ghép nguồn / tạo khách mới. Chế độ đồng bộ cho xem thay đổi và cập nhật thông tin khách hiện có.</div>
            <details class="small mt-2"><summary>Tài khoản kết nối & cách ghép</summary><div class="pt-2"><div>Tài khoản: <strong style="overflow-wrap:anywhere">{{ $connectionEmail ?: 'Chưa xác định được tài khoản dịch vụ' }}</strong> · cần quyền Người xem.</div><div>Ưu tiên ghép đã lưu, sau đó đối chiếu mã và tên. Trường hợp mã / tên trỏ đến nhiều khách cần chọn thủ công. Sale không xác định sẽ để khách ở trạng thái chưa phân công.</div></div></details>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-start">
        <form method="POST" action="{{ route('customers.sheet-import.load') }}" data-sheet-import-loading>
            @csrf<input type="hidden" name="mode" value="sync">
            <details class="small mb-2"><summary>Trường đồng bộ</summary><div class="d-flex flex-column gap-1 pt-2">@foreach(\App\Services\GoogleSheetCustomerImportService::SYNC_FIELDS as $field=>$label)<label><input type="checkbox" name="sync_fields[]" value="{{ $field }}" @checked(in_array($field, $snapshot['sync_fields'] ?? ['name','phone','address','delivery_time'])) @disabled($field === 'sale_id' && !$canReassign)> {{ $label }}</label>@endforeach</div></details>
            <button class="btn btn-primary">Xem thay đổi để đồng bộ hồ sơ</button>
        </form>
        <form method="POST" action="{{ route('customers.sheet-import.load') }}" data-sheet-import-loading>@csrf<input type="hidden" name="mode" value="import">@if($pendingOnly)<input type="hidden" name="status" value="pending_link">@endif<button class="btn btn-outline-primary">Cập nhật danh mục từ Google Sheet</button></form>
        </div>
    </div></div>
    @if($importHistory)
        <details class="card mb-3">
            <summary class="card-body py-2">
                <strong>Lịch sử nạp khách Google Sheet</strong>
                <span class="text-muted small ms-2">Lần gần nhất {{ \Carbon\Carbon::parse($importHistory[0]['at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
            </summary>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Mã lần nạp</th><th>Thời gian</th><th>Người nạp</th><th>Khách mới</th><th>Đã đổi thông tin</th><th>Không đổi</th></tr></thead>
                    <tbody>
                        @foreach($importHistory as $batch)
                            <tr>
                                <td title="{{ $batch['id'] }}">{{ substr($batch['id'], 0, 8) }}</td>
                                <td>{{ \Carbon\Carbon::parse($batch['at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</td>
                                <td>{{ $batch['actor'] ?: '—' }}</td>
                                <td>{{ $batch['added'] }}</td><td>{{ $batch['updated'] }}</td><td>{{ $batch['unchanged'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
    @if($snapshot)
    @if($syncMode)<div class="alert alert-info py-2 small">Chế độ đồng bộ · Chỉ cập nhật trường đã chọn và có giá trị trên Sheet; ô trống giữ nguyên dữ liệu hiện tại. Xem thay đổi cũ → mới bên dưới trước khi áp dụng.</div>@endif
    <div data-sheet-link-notice class="alert py-2" role="status" hidden></div>
    <div data-sheet-import-results>
    <div class="sheet-customer-stats mb-3">
        @foreach(['all'=>['Tổng khách nguồn',$total],'pending_link'=>['Chờ ghép',$pendingCount],'link'=>['Ghép khách hiện có',$counts['link'] ?? 0],'create'=>['Khách mới',$counts['create'] ?? 0],'update'=>['Có thay đổi',$counts['update'] ?? 0],'unchanged'=>['Không thay đổi',$counts['unchanged'] ?? 0],'conflict'=>['Cần xử lý',$counts['conflict'] ?? 0],'imported'=>['Đã import',$counts['imported'] ?? 0],'skip'=>['Bỏ qua',$counts['skip'] ?? 0]] as $state=>$stat)
        <a href="{{ request()->fullUrlWithQuery(['status'=>$state,'page'=>1]) }}" class="sheet-customer-stat {{ request('status','all') === $state ? 'active' : '' }}"><strong>{{ number_format($stat[1],0,',','.') }}</strong><span>{{ $stat[0] }}</span></a>
        @endforeach
    </div>
    @php($selectCreates = $canCreate && ($pendingOnly || request('status') === 'create'))
    <div class="card"><div class="card-body d-flex flex-wrap justify-content-between gap-3 align-items-end">
        <form method="GET" class="d-flex flex-wrap gap-2 align-items-end"><input type="hidden" name="preview" value="{{ request('preview') }}"><div><label class="form-label" for="sheet-import-search">Tên / mã khách</label><input id="sheet-import-search" name="search" value="{{ request('search') }}" maxlength="150" class="form-control"></div><div><label class="form-label" for="sheet-import-status">Phân loại</label><select id="sheet-import-status" name="status" class="form-select">@foreach(['all'=>'Tất cả','pending_link'=>'Chờ ghép','link'=>'Ghép khách hiện có','create'=>'Khách mới','update'=>'Có thay đổi','unchanged'=>'Không thay đổi','conflict'=>'Cần xử lý','imported'=>'Đã import','skip'=>'Bỏ qua','error'=>'Import lỗi'] as $value=>$label)<option value="{{ $value }}" @selected(request('status','all') === $value)>{{ $label }}</option>@endforeach</select></div><button class="btn btn-primary">Lọc</button></form>
        @unless($pendingOnly)<form method="POST" action="{{ route('customers.sheet-import.commit') }}" data-sheet-import-commit>@csrf<input type="hidden" name="preview" value="{{ request('preview') }}"><button class="btn btn-primary" @disabled($readyCount === 0)>{{ $syncMode ? 'Áp dụng đồng bộ' : 'Import' }} {{ $readyCount }} khách đã sẵn sàng</button></form>@endunless
        @if($selectCreates)
            <form id="sheet-selected-creates" method="POST" action="{{ route('customers.sheet-import.commit') }}" data-sheet-link-ajax>
                @csrf
                <input type="hidden" name="bulk_create" value="1">
                <input type="hidden" name="preview" value="{{ request('preview') }}">
                <input type="hidden" name="status" value="{{ request('status') }}">
                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                <input type="hidden" name="search" value="{{ request('search') }}">
                <button type="submit" class="btn btn-success" data-create-selected disabled>Tạo khách mới đã chọn</button>
            </form>
        @endif
        @if($pendingOnly)
            <form id="sheet-selected-links" method="POST" action="{{ route('customers.sheet-import.commit') }}" data-sheet-link-ajax>
                @csrf
                <input type="hidden" name="preview" value="{{ request('preview') }}">
                <input type="hidden" name="status" value="pending_link">
                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                <input type="hidden" name="search" value="{{ request('search') }}">
                <button type="submit" class="btn btn-primary" data-apply-selected disabled>Ghép các dòng đã chọn</button>
            </form>
        @endif
    </div>
        @if($selectCreates)
            <div class="small text-muted px-3 pb-3">Chọn khách trên trang này. Nút tạo mới chỉ xử lý các dòng “Tạo khách mới”. @if($pendingOnly)Nút ghép chỉ xử lý các dòng có khách hệ thống.@endif</div>
        @elseif($pendingOnly)
            <div class="small text-muted px-3 pb-3">Chọn các dòng đã xác định được khách hệ thống trên trang này.</div>
        @endif
        @unless($pendingOnly)<div class="small text-muted px-3 pb-3">Nút import xử lý toàn bộ khách đã sẵn sàng trong bản xem trước, gồm cả các trang khác. Các dòng “Cần xử lý” và “Bỏ qua” được giữ lại. @if(!$canCreate)Tài khoản chưa có quyền tạo khách mới; chỉ thực hiện ghép khách hiện có. @endif</div>@endunless
        <div class="table-responsive sheet-customer-scroll"><table class="table table-hover mb-0"><thead><tr>
            @if($pendingOnly || $selectCreates)<th class="sheet-customer-select"><input type="checkbox" class="form-check-input" data-select-sheet-links aria-label="Chọn tất cả dòng có thể xử lý trên trang này"></th>@endif
            <th>Khách trong Sheet</th><th>NVKD nguồn</th><th>Khách hệ thống / Khách mới</th><th>Trạng thái</th><th></th></tr></thead><tbody>
        @forelse($rows as $row)
        <tr>
        @if($pendingOnly || $selectCreates)
            <td class="sheet-customer-select">
                @if($row['status'] === 'link')
                    <input type="checkbox" class="form-check-input" name="link_source_keys[]" value="{{ $row['key'] }}"
                           form="sheet-selected-links" data-sheet-link aria-label="Chọn ghép {{ $row['name'] }}">
                @elseif($selectCreates && $row['status'] === 'create')
                    <input type="checkbox" class="form-check-input" name="create_source_keys[]" value="{{ $row['key'] }}"
                           form="sheet-selected-creates" data-sheet-link aria-label="Chọn tạo mới {{ $row['name'] }}">
                @endif
            </td>
        @endif
        <td><strong>{{ $row['name'] }}</strong><div class="small text-muted">{{ $row['code'] ?: 'Chưa có mã KH' }}</div><div class="small mt-2">Điện thoại: {{ $row['phone'] ?: 'Chưa có' }}<br>Địa chỉ: {{ $row['address'] ?: 'Chưa có' }}<br>Giờ giao: {{ $row['delivery_time'] ?: 'Chưa có' }}</div>
            @if(isset($row['last_import_id']))
                <div class="small text-muted mt-1" title="{{ $row['last_import_id'] }}">
                    {{ $row['source_change'] === 'added' ? 'Thêm ở lần nạp' : 'Cập nhật ở lần nạp' }}
                    {{ substr($row['last_import_id'], 0, 8) }} · {{ \Carbon\Carbon::parse($row['last_import_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}
                </div>
            @endif
        </td><td>{{ $row['sale_name'] ?: 'Chưa xác định' }}</td><td>
            @if($row['target'])<strong>{{ $row['target']->name }}</strong><div class="small text-muted">#{{ $row['target']->id }} · {{ $row['target']->customer_code ?: 'Chưa có mã' }}</div><div class="small mt-2">Điện thoại: {{ $row['target']->phone ?: 'Chưa có' }}<br>Địa chỉ: {{ $row['target']->address ?: 'Chưa có' }}<br>Giờ giao: {{ $row['target']->delivery_time ?: 'Chưa có' }}</div>
            @elseif($row['status'] === 'create')<strong>{{ $row['new_name'] }}</strong><div class="small text-muted">{{ $row['new_code'] ?: 'Chưa có mã' }} · {{ $sales->firstWhere('id',$row['sale_id'])?->short_name ?: ($sales->firstWhere('id',$row['sale_id'])?->name ?? 'Chưa phân công sale') }}</div>
            @else<span class="text-muted">Chưa chọn khách</span>@endif
        </td><td><span class="badge {{ ['link'=>'bg-info text-dark','create'=>'bg-success','update'=>'bg-warning text-dark','unchanged'=>'bg-secondary','conflict'=>'bg-warning text-dark','imported'=>'bg-primary','skip'=>'bg-secondary'][$row['status']] }}">{{ ['link'=>'Ghép khách hiện có','create'=>'Tạo khách mới','update'=>'Cập nhật thông tin','unchanged'=>'Không thay đổi','conflict'=>'Cần xử lý','imported'=>'Đã import','skip'=>'Bỏ qua'][$row['status']] }}</span><div class="small text-muted mt-1">{{ $row['reason'] }}</div>
            @if($row['changes'])<details class="small mt-2"><summary>{{ count($row['changes']) }} trường thay đổi</summary><dl class="mb-0 mt-1">@foreach($row['changes'] as $field=>$change)<dt>{{ \App\Services\GoogleSheetCustomerImportService::SYNC_FIELDS[$field] }}</dt><dd class="mb-1"><span class="text-muted">{{ $field === 'sale_id' ? ($sales->firstWhere('id',$change['before'])?->name ?? 'Chưa phân công') : ($change['before'] ?: 'Trống') }}</span> → <strong>{{ $field === 'sale_id' ? ($sales->firstWhere('id',$change['after'])?->name ?? $change['after']) : $change['after'] }}</strong></dd>@endforeach</dl></details>@endif
            @if($row['status'] === 'update' && !$row['can_update'])<div class="small text-danger">Chưa có quyền sửa khách này.</div>@endif
            @if(!empty($row['result']) && !$row['result']['ok'])<div class="small text-danger mt-1">{{ $row['result']['message'] }}</div>@endif</td>
        <td>
        @if($row['status'] === 'link' || ($row['status'] === 'create' && $canCreate) || ($row['status'] === 'update' && $row['can_update']))
        <form method="POST" action="{{ route('customers.sheet-import.commit') }}" @if($pendingOnly) data-sheet-link-ajax @else data-sheet-import-loading @endif class="mb-2">
            @csrf<input type="hidden" name="preview" value="{{ request('preview') }}"><input type="hidden" name="source_key" value="{{ $row['key'] }}">
            @foreach(['page','search','status'] as $filter)<input type="hidden" name="{{ $filter }}" value="{{ request($filter) }}">@endforeach
            <button class="btn btn-sm btn-primary">{{ $syncMode ? 'Áp dụng đồng bộ' : 'Áp dụng' }}</button>
        </form>
        @endif
        @if($row['status'] !== 'imported')<button type="button" class="btn btn-sm btn-outline-primary sheet-customer-choice" data-key="{{ $row['key'] }}" data-source-name="{{ $row['name'] }}" data-name="{{ $row['new_name'] }}" data-code="{{ $row['new_code'] }}" data-sale="{{ $row['sale_id'] }}" data-customer="{{ $row['target']?->id }}" data-target="{{ $row['target']?->name }}" data-status="{{ $row['status'] }}" data-phone="{{ $row['phone'] }}" data-address="{{ $row['address'] }}" data-delivery-time="{{ $row['delivery_time'] }}" data-revision="{{ $row['target_revision'] }}" data-sync-fields="{{ json_encode($row['sync_preferences']) }}" data-can-update="{{ $row['can_update'] ? '1' : '0' }}">Chọn ghép / tạo</button>@endif</td></tr>
        @empty<tr><td colspan="{{ ($pendingOnly || $selectCreates) ? 6 : 5 }}" class="text-center text-muted py-4">{{ $pendingOnly ? 'Không có khách đang chờ ghép trong bản xem trước.' : 'Không có khách phù hợp.' }}</td></tr>@endforelse
        </tbody></table></div><div class="card-body">{{ $rows->links() }}</div>
    </div>
    </div>
    <dialog id="sheet-customer-dialog" aria-labelledby="sheet-customer-dialog-title"><form action="{{ route('customers.sheet-import.decide') }}" method="POST">@csrf<input type="hidden" name="preview" value="{{ request('preview') }}"><input type="hidden" name="source_key"><input type="hidden" name="customer_id"><input type="hidden" name="customer_revision">
        <div class="d-flex justify-content-between align-items-center mb-3"><h4 id="sheet-customer-dialog-title" class="mb-0">Ghép / tạo khách hàng</h4><button class="btn btn-sm btn-light" type="button" data-choice-close aria-label="Đóng">×</button></div>
        <strong data-choice-source></strong>
        <label class="form-label d-block mt-3" for="sheet-customer-action">Cách xử lý</label><select id="sheet-customer-action" name="action" class="form-select mb-3"><option value="link">Chỉ ghép / giữ nguyên thông tin khách</option>@if($syncMode)<option value="update">Cập nhật khách từ Sheet</option>@endif
            @if($canCreate)<option value="create">Tạo khách mới</option>@endif<option value="skip">Bỏ qua khách này</option><option value="auto">Đối chiếu tự động</option></select>
        <section data-choice-link><div class="small mb-2">Đã chọn: <strong data-choice-selected>Chưa chọn</strong></div><label for="sheet-customer-find" class="form-label">Tìm khách hệ thống</label><input id="sheet-customer-find" class="form-control" maxlength="150" placeholder="Tên, mã hoặc điện thoại"><div data-choice-customers class="my-2"></div><div class="d-flex justify-content-between align-items-center mb-3"><button class="btn btn-sm btn-light" data-choice-prev type="button">Trước</button><span class="small" data-choice-page></span><button class="btn btn-sm btn-light" data-choice-next type="button">Sau</button></div></section>
        @if($syncMode)<section data-choice-sync hidden><div class="small text-muted mb-2">Chọn trường cập nhật từ nguồn. Sau khi lưu lựa chọn, xem giá trị cũ → mới trên danh sách trước khi áp dụng.</div><div class="d-flex flex-wrap gap-3 mb-3">@foreach(\App\Services\GoogleSheetCustomerImportService::SYNC_FIELDS as $field=>$label)<label class="small"><input type="checkbox" name="sync_fields[]" value="{{ $field }}" @disabled($field === 'sale_id' && !$canReassign)> {{ $label }}</label>@endforeach</div></section>@endif
        <section data-choice-create hidden><label class="form-label" for="sheet-customer-new-name">Tên khách mới *</label><input id="sheet-customer-new-name" name="name" class="form-control mb-2" maxlength="255"><label class="form-label" for="sheet-customer-new-code">Mã khách</label><input id="sheet-customer-new-code" name="customer_code" class="form-control mb-2" maxlength="255"><label class="form-label" for="sheet-customer-new-phone">Điện thoại</label><input id="sheet-customer-new-phone" name="phone" class="form-control mb-2" maxlength="30"><label class="form-label" for="sheet-customer-new-address">Địa chỉ</label><input id="sheet-customer-new-address" name="address" class="form-control mb-2" maxlength="255"><label class="form-label" for="sheet-customer-delivery-time">Giờ giao</label><input id="sheet-customer-delivery-time" type="time" name="delivery_time" class="form-control mb-2"><label class="form-label" for="sheet-customer-sale">Sale phụ trách</label><select id="sheet-customer-sale" name="sale_id" class="form-select mb-3"><option value="">Chưa phân công</option>@foreach($sales as $sale)<option value="{{ $sale->id }}">{{ $sale->short_name ?: $sale->name }}</option>@endforeach</select></section>
        <div class="alert alert-danger py-2" role="alert" data-choice-error hidden></div><div class="text-end mt-3"><button class="btn btn-primary" type="submit">Lưu lựa chọn</button></div>
    </form></dialog>
    @else
        <div class="card"><div class="card-body py-4 text-muted">{{ $pendingOnly ? 'Chưa có danh mục khách nguồn. Bấm “Cập nhật danh mục từ Google Sheet” để nạp lần đầu.' : 'Bấm “Cập nhật danh mục từ Google Sheet” để nạp khách nguồn lần đầu. Hệ thống chưa tạo hoặc sửa khách hàng ở bước đọc dữ liệu.' }}</div></div>
    @endif
</div>
@endsection
@push('styles')
<style>
.sheet-customer-page {padding:24px;max-width:1600px;margin:auto;color:#19324d;min-width:0;}
.sheet-customer-page h3 {font-size:23px;font-weight:700;}
.sheet-customer-stats {display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;}
.sheet-customer-stat {background:#fff;border:1px solid #dbe3ee;border-radius:8px;padding:12px;color:#19324d;display:flex;flex-direction:column;gap:4px;font-size:12px;}
.sheet-customer-stat strong {font-size:23px;}.sheet-customer-stat.active {border-color:#1688ff;background:#f0f7ff;}
.sheet-customer-scroll th {background:#f4f7fb;font-size:12px;}.sheet-customer-scroll td {vertical-align:top;min-width:125px;font-size:13px;}
.sheet-customer-scroll .sheet-customer-select { min-width:0; width:2.5rem; text-align:center; }
#sheet-customer-dialog {margin:auto;width:min(640px,95vw);max-height:90vh;overflow:auto;border:1px solid #dbe3ee;border-radius:12px;padding:24px;color:#19324d;}
#sheet-customer-dialog::backdrop {background:rgba(15,23,42,.45);}
.sheet-customer-result {display:flex;justify-content:space-between;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #e2e8f0;}
.sheet-customer-page select {display:block!important;}.sheet-customer-page select + .nice-select {display:none!important;}
@media(max-width:767px){.sheet-customer-page {padding:12px;}.sheet-customer-stats {grid-template-columns:repeat(2,minmax(0,1fr));}}
</style>
@endpush
@push('scripts')
<script>
(() => {
    const resultsPanel = document.querySelector('[data-sheet-import-results]');
    const linkNotice = document.querySelector('[data-sheet-link-notice]');
    let applyingLinks = false;
    const showLinkNotice = (message, failed = false) => {
        linkNotice.className = 'alert py-2 alert-' + (failed ? 'warning' : 'success');
        linkNotice.textContent = message;
        linkNotice.hidden = false;
    };
    const syncLinkSelection = () => {
        const checks = [...resultsPanel.querySelectorAll('[data-sheet-link]')];
        const all = resultsPanel.querySelector('[data-select-sheet-links]');
        const button = resultsPanel.querySelector('[data-apply-selected]');
        const create = resultsPanel.querySelector('[data-create-selected]');
        if (!all) return;
        const selected = checks.filter(check => check.checked).length;
        all.disabled = applyingLinks || checks.length === 0;
        all.checked = checks.length > 0 && selected === checks.length;
        all.indeterminate = selected > 0 && selected < checks.length;
        const creates = checks.filter(check => check.checked && check.name === 'create_source_keys[]').length;
        const links = selected - creates;
        if (button) {
            button.disabled = applyingLinks || !links;
            button.textContent = links ? 'Ghép ' + links + ' dòng đã chọn' : 'Ghép các dòng đã chọn';
        }
        const importAll = resultsPanel.querySelector('[data-sheet-import-commit] button');
        if (create && importAll) importAll.disabled = applyingLinks || selected > 0 || checks.length === 0;
        if (create) {
            create.disabled = applyingLinks || !creates;
            create.textContent = creates ? 'Tạo ' + creates + ' khách mới đã chọn' : 'Tạo khách mới đã chọn';
        }
    };
    const refreshResults = async url => {
        const response = await fetch(url, {headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'}});
        if (!response.ok) throw new Error('Không tải lại được danh sách. Vui lòng làm mới trang.');
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const updated = doc.querySelector('[data-sheet-import-results]');
        if (!updated) throw new Error('Không tải lại được bản xem trước. Vui lòng làm mới trang.');
        const selectedKeys = new Set([...resultsPanel.querySelectorAll('[data-sheet-link]:checked')].map(check => check.name + check.value));
        resultsPanel.replaceChildren(...updated.childNodes);
        resultsPanel.querySelectorAll('[data-sheet-link]').forEach(check => { check.checked = selectedKeys.has(check.name + check.value); });
        if (response.url) history.replaceState(history.state, '', response.url);
        syncLinkSelection();
    };
    resultsPanel?.addEventListener('change', event => {
        if (event.target.matches('[data-select-sheet-links]')) {
            resultsPanel.querySelectorAll('[data-sheet-link]').forEach(check => { check.checked = event.target.checked; });
        }
        if (event.target.matches('[data-select-sheet-links], [data-sheet-link]')) syncLinkSelection();
    });
    resultsPanel?.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-sheet-link-ajax]')) return;
        event.preventDefault();
        if (applyingLinks) return;

        const body = new FormData(form);
        if (form.id === 'sheet-selected-links' && !body.has('link_source_keys[]')) return;
        if (form.id === 'sheet-selected-creates') {
            const count = body.getAll('create_source_keys[]').length;
            if (!count || !confirm('Tạo ' + count + ' khách mới từ các dòng đã chọn trên trang này?')) return;
        }
        applyingLinks = true;
        const controls = [...resultsPanel.querySelectorAll('[data-sheet-link], [data-sheet-link-ajax] button, .sheet-customer-choice')]
            .filter(control => !control.disabled);
        controls.forEach(control => { control.disabled = true; });
        syncLinkSelection();
        linkNotice.hidden = true;
        let result;
        try {
            const response = await fetch(form.action, {method:'POST', body, headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
            const payload = await response.json();
            if (!response.ok) throw new Error(Object.values(payload.errors || {}).flat()[0] || payload.message || 'Không áp dụng được lựa chọn.');
            result = payload;
            await refreshResults(result.url);
            showLinkNotice(result.message, result.counts.errors > 0 || result.counts.skipped > 0);
        } catch (failure) {
            showLinkNotice(result ? result.message + ' ' + failure.message : failure.message, true);
        } finally {
            applyingLinks = false;
            controls.forEach(control => { control.disabled = false; });
            syncLinkSelection();
        }
    });
    if (resultsPanel) syncLinkSelection();

    document.querySelectorAll('[data-sheet-import-loading]').forEach(form => form.addEventListener('submit', () => { const button=form.querySelector('button'); button.disabled=true;button.textContent='Đang xử lý…'; }));
    resultsPanel?.addEventListener('submit',async event=>{
        const commitForm = event.target;
        if (!commitForm.matches('[data-sheet-import-commit]')) return;
        event.preventDefault();const button=commitForm.querySelector('button');if(button.disabled)return;
        button.disabled=true;let completed=0;
        try{
            while(true){
                button.textContent='Đang import · đã xử lý '+completed+' khách…';
                const response=await fetch(commitForm.action,{method:'POST',body:new FormData(commitForm),headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
                const result=await response.json();
                if(!response.ok)throw new Error(result.message||'Không import được. Tải lại trang để xem kết quả các khách đã xử lý.');
                completed+=result.counts.created+result.counts.linked+(result.counts.updated||0);
                if(result.remaining===0||result.counts.errors>0){window.location.assign(result.url);break;}
                if(result.counts.created+result.counts.linked+(result.counts.updated||0)===0)throw new Error('Không có khách nào được xử lý. Vui lòng tải lại danh sách.');
            }
        }catch(failure){button.disabled=false;button.textContent='Thử tiếp các khách chưa import';let message=document.querySelector('[data-import-batch-error]');if(!message){message=document.createElement('div');message.className='alert alert-danger';message.dataset.importBatchError='';commitForm.closest('.card').before(message);}message.textContent=failure.message;}
    });
    const dialog=document.getElementById('sheet-customer-dialog'); if(!dialog)return;
    const form=dialog.querySelector('form'), action=form.elements.action, save=form.querySelector('[type=submit]'), close=dialog.querySelector('[data-choice-close]'), error=dialog.querySelector('[data-choice-error]'), search=dialog.querySelector('#sheet-customer-find');
    let page=1,lastPage=1,abort,sequence=0,timer;
    const refreshFields=()=>{
        const creating=action.value==='create',updating=action.value==='update',linking=action.value==='link'||updating;
        dialog.querySelector('[data-choice-create]').hidden=!creating;dialog.querySelector('[data-choice-link]').hidden=!linking;
        dialog.querySelectorAll('[data-choice-create] input,[data-choice-create] select').forEach(input=>input.disabled=!creating);
        form.elements.name.required=creating;form.elements.customer_id.disabled=!linking;form.elements.customer_revision.disabled=!updating;
        const sync=dialog.querySelector('[data-choice-sync]');if(sync){sync.hidden=!updating;sync.querySelectorAll('input').forEach(input=>input.disabled=!updating||(input.value==='sale_id'&&!@json($canReassign)));}
    };
    const lookup=async()=>{
        if(abort)abort.abort(); abort=new AbortController(); const current=++sequence;
        const results=dialog.querySelector('[data-choice-customers]');results.textContent='Đang tìm…';
        try {
            const url=new URL(@json(route('customers.sheet-import.customers')),window.location.origin);url.search=new URLSearchParams({search:search.value.trim(),page});
            const response=await fetch(url,{signal:abort.signal,headers:{Accept:'application/json'}});const data=await response.json();
            if(!response.ok)throw new Error(data.message || 'Không tải được danh sách khách.');
            if(current!==sequence || !dialog.open)return;
            results.replaceChildren();lastPage=data.last_page;
            data.customers.forEach(customer=>{
                const row=document.createElement('div');row.className='sheet-customer-result';
                const name=document.createElement('span');name.textContent=customer.name+' · '+(customer.customer_code || '#'+customer.id)+(customer.phone ? ' · '+customer.phone : '');
                const button=document.createElement('button');button.type='button';button.className='btn btn-sm btn-outline-primary';button.textContent='Chọn';button.addEventListener('click',()=>{form.elements.customer_id.value=customer.id;form.elements.customer_revision.value=customer.revision||'';dialog.querySelector('[data-choice-selected]').textContent=customer.name;});
                row.append(name,button);results.append(row);
            });
            if(!data.customers.length)results.textContent='Không tìm thấy khách.';
            dialog.querySelector('[data-choice-page]').textContent='Trang '+data.page+'/'+data.last_page+' · '+data.total+' khách';
            dialog.querySelector('[data-choice-prev]').disabled=page<=1;dialog.querySelector('[data-choice-next]').disabled=page>=lastPage;
        }catch(failure){if(failure.name!=='AbortError'&&current===sequence)results.textContent=failure.message;}
    };
    resultsPanel.addEventListener('click', event => {
        const button = event.target.closest('.sheet-customer-choice');
        if (!button || applyingLinks) return;
        form.reset();error.hidden=true;form.elements.source_key.value=button.dataset.key;form.elements.customer_id.value=button.dataset.customer;form.elements.customer_revision.value=button.dataset.revision;
        dialog.querySelectorAll('[data-choice-sync] input').forEach(input=>input.checked=JSON.parse(button.dataset.syncFields||'[]').includes(input.value));
        dialog.querySelector('[data-choice-source]').textContent=button.dataset.sourceName;
        dialog.querySelector('[data-choice-selected]').textContent=button.dataset.target || 'Chưa chọn';
        form.elements.name.value=button.dataset.name;form.elements.customer_code.value=button.dataset.code;form.elements.phone.value=button.dataset.phone;form.elements.address.value=button.dataset.address;form.elements.delivery_time.value=button.dataset.deliveryTime;form.elements.sale_id.value=button.dataset.sale;
        action.value=button.dataset.status==='update'&&button.dataset.canUpdate==='1' ? 'update' : button.dataset.status==='create'&&@json($canCreate) ? 'create' : (button.dataset.status==='skip' ? 'skip' : 'link');
        refreshFields();page=1;search.value='';dialog.showModal();lookup();
    });
    action.addEventListener('change',refreshFields);close.addEventListener('click',()=>dialog.close());
    dialog.addEventListener('close',()=>{if(abort)abort.abort();sequence++;});
    dialog.addEventListener('cancel',event=>{if(save.disabled)event.preventDefault();});
    search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>{page=1;lookup();},300);});
    dialog.querySelector('[data-choice-prev]').addEventListener('click',()=>{if(page>1){page--;lookup();}});
    dialog.querySelector('[data-choice-next]').addEventListener('click',()=>{if(page<lastPage){page++;lookup();}});
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(save.disabled||!form.reportValidity())return;
        if(['link','update'].includes(action.value)&&!form.elements.customer_id.value){error.textContent='Hãy chọn một khách trong danh sách.';error.hidden=false;return;}
        save.disabled=true;close.disabled=true;error.hidden=true;
        try {
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
            const result=await response.json();
            if(!response.ok)throw new Error(Object.values(result.errors||{}).flat()[0]||result.message||'Không lưu được lựa chọn.');
            if (!resultsPanel.querySelector('#sheet-selected-links')) {
                window.location.reload();
                return;
            }
            try {
                await refreshResults(window.location.href);
                showLinkNotice(result.message);
            } catch (failure) {
                showLinkNotice(result.message + ' ' + failure.message, true);
            }
            dialog.close();
            save.disabled=false;close.disabled=false;
        }
        catch(failure){error.textContent=failure.message;error.hidden=false;save.disabled=false;close.disabled=false;}
    });
})();
</script>
@endpush
