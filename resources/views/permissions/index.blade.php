@extends('layouts.app')

@section('title', 'Phân quyền')

@push('styles')
<style>
    .permissions-page { max-width: 1120px; color: #182735; }
    .permissions-panel { border: 1px solid #dce5eb; border-radius: 12px; background: #fff; }
    .permissions-panel .btn-primary { background: #0f766e; border-color: #0f766e; }
    .permissions-panel .btn-primary:hover { background: #115e59; border-color: #115e59; }
    .permissions-accounts th { background: #f5f8fa; color: #475569; font-size: .8rem; }
    .permissions-account-email, .permission-entry { overflow-wrap: anywhere; }
    .permission-group { border-top: 1px solid #e7edf1; }
    .permission-group summary { cursor: pointer; padding: .8rem 0; }
    .permission-group[open] summary { color: #0f766e; }
    .permission-entry { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .75rem; align-items: center; padding: .65rem .75rem; border-top: 1px solid #edf1f4; }
    .permission-entry code { color: #46596a; }
    .permission-entry[hidden] { display: none; }
    @media (max-width: 575.98px) {
        .permission-entry { padding-inline: 0; gap: .5rem; }
        .permissions-accounts td, .permissions-accounts th { padding-inline: .35rem; }
    }
</style>
@endpush

@section('content')
<main class="container permissions-page py-3">
    <header class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h1 class="h3 fw-bold mb-0">Phân quyền</h1>
        @if(auth()->user()?->isAdmin() || auth()->user()?->hasPermission('roles.index'))
            <a href="{{ route('roles.index') }}" class="btn btn-sm btn-outline-secondary">Quản lý vai trò</a>
        @endif
    </header>

    @if(session('success'))
        <div class="alert alert-success py-2" role="status">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger py-2" role="alert">{{ $errors->first() }}</div>
    @endif

    @if($accounts !== null)
        <section class="permissions-panel p-3 p-lg-4 mb-3" id="individual-permissions" aria-labelledby="individual-permissions-title">
            <h2 class="h5 fw-bold mb-1" id="individual-permissions-title">Quyền theo tài khoản</h2>
            <p class="text-muted small mb-3">Cấp hoặc thu hồi quyền sửa bảng giá sản phẩm cho từng người. Admin luôn có quyền sửa.</p>
            <form action="{{ route('permissions.index') }}#individual-permissions" method="GET" class="d-flex flex-wrap gap-2 mb-3">
                <label class="flex-grow-1">
                    <span class="visually-hidden">Tìm tài khoản</span>
                    <input type="search" name="account" value="{{ $accountSearch }}" class="form-control form-control-sm" placeholder="Tìm theo tên hoặc email">
                </label>
                <button class="btn btn-sm btn-outline-secondary" type="submit">Tìm tài khoản</button>
                @if($accountSearch !== '')
                    <a class="btn btn-sm btn-link" href="{{ route('permissions.index') }}#individual-permissions">Xóa tìm kiếm</a>
                @endif
            </form>

            <div class="table-responsive">
                <table class="table table-sm align-middle permissions-accounts mb-0">
                    <thead><tr><th scope="col">Tài khoản</th><th scope="col">Sửa bảng giá</th><th scope="col" class="text-end">Thao tác</th></tr></thead>
                    <tbody>
                        @forelse($accounts as $account)
                            @php
                                $isAdminAccount = $account->isAdmin();
                                $hasPriceGrant = filter_var(trim((string) $priceGrants->get(\App\Models\User::DASHBOARD_PRODUCT_PRICE_GRANT.$account->id)), FILTER_VALIDATE_BOOLEAN);
                            @endphp
                            <tr>
                                <td>
                                    <div class="fw-semibold">{{ $account->name }}</div>
                                    <div class="small text-muted permissions-account-email">{{ $account->email }}</div>
                                </td>
                                <td>
                                    @if($isAdminAccount)
                                        <span class="badge bg-light text-dark border">Admin</span>
                                    @elseif($hasPriceGrant)
                                        <span class="badge text-bg-success">Đã cấp</span>
                                    @else
                                        <span class="small text-muted">Chưa cấp</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @unless($isAdminAccount)
                                        <form method="POST" action="{{ route('permissions.product-price-editors.update', $account) }}">
                                            @csrf
                                            @method('PUT')
                                            <button type="submit" name="allowed" value="{{ $hasPriceGrant ? '0' : '1' }}"
                                                class="btn btn-sm text-nowrap {{ $hasPriceGrant ? 'btn-outline-danger' : 'btn-outline-success' }}"
                                                aria-label="{{ $hasPriceGrant ? 'Thu hồi quyền của' : 'Cấp quyền cho' }} {{ $account->name }}">
                                                {{ $hasPriceGrant ? 'Thu hồi' : 'Cấp quyền' }}
                                            </button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-center text-muted py-3">Không tìm thấy tài khoản.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($accounts->hasPages())
                <div class="mt-3">{{ $accounts->links('pagination::simple-bootstrap-5') }}</div>
            @endif
        </section>
    @endif

    <section class="permissions-panel p-3 p-lg-4" aria-labelledby="permission-catalog-title">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1" id="permission-catalog-title">Danh mục quyền hệ thống</h2>
                <p class="text-muted small mb-0">{{ $permissions->count() }} quyền trong {{ $groupedPermissions->count() }} nhóm</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <form action="{{ route('permissions.sync-routes') }}" method="POST" onsubmit="return confirm('Đồng bộ danh mục quyền từ các route của hệ thống?')">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Đồng bộ route</button>
                </form>
                <a href="{{ route('permissions.create') }}" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Thêm quyền</a>
            </div>
        </div>

        <div class="row g-2 mb-3">
            <div class="col-sm-8">
                <label for="permission-search" class="visually-hidden">Tìm quyền</label>
                <input type="search" id="permission-search" class="form-control form-control-sm" placeholder="Tìm tên quyền, mô tả hoặc đường dẫn">
            </div>
            <div class="col-sm-4">
                <label for="permission-group-filter" class="visually-hidden">Nhóm quyền</label>
                <select id="permission-group-filter" class="form-select form-select-sm">
                    <option value="">Tất cả nhóm</option>
                    @foreach($groupedPermissions as $group => $groupPermissions)
                        <option value="{{ $group }}">{{ $groupCatalog[$group]['label'] }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        @foreach($groupedPermissions as $group => $groupPermissions)
            <details class="permission-group" data-permission-group="{{ $group }}">
                <summary>
                    <span class="fw-semibold">{{ $groupCatalog[$group]['label'] }}</span>
                    <span class="text-muted small ms-2" data-group-count>{{ $groupPermissions->count() }} quyền</span>
                </summary>
                @foreach($groupPermissions as $permission)
                    <div class="permission-entry" data-permission-entry>
                        <div>
                            <div class="fw-semibold">{{ $permission->name }} <span class="small text-muted fw-normal">· {{ $permissionCatalog[$permission->id]['label'] }}</span></div>
                            @if($permission->description)
                                <div class="small text-muted">{{ $permission->description }}</div>
                            @endif
                            @if($permission->uri || $permission->method)
                                <code class="small">{{ $permission->method }} {{ $permission->uri }}</code>
                            @endif
                        </div>
                        <div class="d-flex flex-wrap justify-content-end gap-1">
                            <a href="{{ route('permissions.edit', $permission) }}" class="btn btn-sm btn-outline-secondary">Sửa</a>
                            <form action="{{ route('permissions.destroy', $permission) }}" method="POST" onsubmit="return confirm('Xóa quyền này?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Xóa</button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </details>
        @endforeach
        <p id="permission-empty" class="text-muted small mb-0" role="status" @if($permissions->isNotEmpty()) hidden @endif>Không có quyền phù hợp.</p>
    </section>
</main>
@endsection

@push('scripts')
<script>
(() => {
    const search = document.getElementById('permission-search');
    const filter = document.getElementById('permission-group-filter');
    const groups = Array.from(document.querySelectorAll('[data-permission-group]'), group => ({
        element: group,
        count: group.querySelector('[data-group-count]'),
        entries: Array.from(group.querySelectorAll('[data-permission-entry]'), entry => ({
            element: entry,
            text: entry.textContent.toLocaleLowerCase('vi'),
        })),
    }));
    let previouslyOpen = null;

    const applyFilters = () => {
        const keyword = search.value.trim().toLocaleLowerCase('vi');
        const filtering = Boolean(keyword || filter.value);
        if (filtering && previouslyOpen === null) {
            previouslyOpen = new Set(groups.filter(group => group.element.open));
        }
        let total = 0;
        for (const group of groups) {
            const matchesGroup = !filter.value || group.element.dataset.permissionGroup === filter.value;
            let count = 0;
            for (const entry of group.entries) {
                const matches = matchesGroup && entry.text.includes(keyword);
                entry.element.hidden = !matches;
                count += Number(matches);
            }
            group.count.textContent = `${count} quyền`;
            group.element.hidden = count === 0;
            if (filtering) group.element.open = count > 0;
            else if (previouslyOpen !== null) group.element.open = previouslyOpen.has(group);
            total += count;
        }
        if (!filtering) previouslyOpen = null;
        document.getElementById('permission-empty').hidden = total > 0;
    };

    search.addEventListener('input', applyFilters);
    filter.addEventListener('change', applyFilters);
})();
</script>
@endpush
