@php
    $assigned = isset($approvalWorkflow) ? $approvalWorkflow->steps->whereNotNull('assigned_user_id') : collect();
    $mode = old('mode', $assigned->isEmpty() ? 'roles' : 'levels');
    $levels = $assigned->groupBy(fn ($step) => $step->approval_level ?? ($step->parallel ? 1 : $step->step_order))
        ->map(fn ($group) => ['rule' => $group->first()->any_approver ? 'any' : 'all', 'users' => $group->pluck('assigned_user_id')->all()])
        ->values()->all();
    $people = $users->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'auto' => $automatic->contains($user->id)])->values();
    $initial = old('levels', $levels);
@endphp
@if($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
@endif
<label for="approval-mode" class="form-label">Cách phân công duyệt</label>
<select class="form-select mb-3" name="mode" id="approval-mode">
    <option value="roles" @selected($mode==='roles')>Theo vai trò hiện có</option>
    <option value="levels" @selected($mode==='levels')>Sale → Duyệt theo cấp và song song → Kho</option>
</select>
<fieldset id="user-steps" class="mb-3">
    <div class="alert alert-info py-2">Sale gửi đơn → Duyệt lần lượt từ trên xuống → Kho nhận đơn. Người cùng cấp nhận đơn đồng thời. Một người từ chối sẽ dừng toàn bộ đơn.</div>
    <div id="approval-levels"></div>
    <template id="level-row">
        <section class="border rounded p-3 mb-3">
            <div class="d-flex align-items-center flex-wrap gap-2 mb-3">
                <strong class="me-auto text-primary" data-title></strong>
                <label class="d-flex align-items-center gap-2 mb-0">Chuyển cấp khi
                    <select class="form-select w-auto" data-rule>
                        <option value="all">Tất cả duyệt</option>
                        <option value="any">Một người duyệt</option>
                    </select>
                </label>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-up>Lên</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-down>Xuống</button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-remove>Xóa cấp</button>
            </div>
            <div data-members></div>
            <button type="button" class="btn btn-sm btn-outline-primary" data-add>+ Thêm người cùng cấp</button>
            <div class="small text-muted mt-2" data-hint></div>
        </section>
    </template>
    <template id="user-row">
        <div class="d-flex flex-wrap gap-2 align-items-center border-bottom py-2 mb-2">
            <input type="hidden">
            <strong data-person></strong>
            <span data-auto class="small text-muted"></span>
            <button type="button" class="btn btn-sm btn-outline-danger ms-auto">Xóa</button>
        </div>
    </template>
    <dialog id="approver-picker" aria-labelledby="picker-title">
        <header class="p-3 border-bottom">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h5 id="picker-title" class="mb-0"></h5>
                <button type="button" data-cancel class="btn-close" aria-label="Đóng"></button>
            </div>
            <input type="search" autofocus class="form-control" placeholder="Tìm theo tên hoặc mã người dùng" aria-label="Tìm người duyệt" autocomplete="off">
        </header>
        <div data-results></div>
        <div class="d-flex align-items-center flex-wrap gap-2 border-top px-3 py-2">
            <span class="small text-muted me-auto" data-range aria-live="polite"></span>
            <label class="small mb-0">
                <select data-size class="form-select form-select-sm" aria-label="Số người mỗi trang">
                    @foreach([15,30,50,100] as $size)
                        <option value="{{ $size }}" @selected($size===30)>{{ $size }} / trang</option>
                    @endforeach
                </select>
            </label>
            <button type="button" class="btn btn-sm btn-light" data-prev>Trước</button>
            <span class="small" data-page></span>
            <button type="button" class="btn btn-sm btn-light" data-next>Sau</button>
        </div>
        <footer class="d-flex align-items-center flex-wrap gap-2 p-3 border-top">
            <span data-count class="me-auto fw-semibold text-primary" aria-live="polite"></span>
            <button type="button" data-cancel class="btn btn-light">Hủy</button>
            <button type="button" data-apply class="btn btn-primary">Xác nhận</button>
        </footer>
    </dialog>
    <template id="picker-option">
        <label class="d-flex align-items-center gap-3 px-3 py-2 border-bottom mb-0">
            <input type="checkbox" class="form-check-input m-0">
            <span class="flex-fill"><b></b><small class="text-muted d-block"></small></span>
            <span data-state class="small"></span>
        </label>
    </template>
    <style>
        #approver-picker {width:min(640px,96vw);max-height:88dvh;padding:0;border:0;border-radius:14px;color:#18334d;box-shadow:0 18px 65px #0c234440;margin:auto}
        #approver-picker[open] {display:flex;flex-direction:column}
        #approver-picker::backdrop {background:#0c203680}
        #approver-picker [data-results] {overflow:auto;overscroll-behavior:contain;height:50dvh;min-height:70px}
        #approver-picker [data-results] label {cursor:pointer}
        #approver-picker label:has(:checked),#approver-picker [data-results] label:hover {background:#edf5ff}
        #approver-picker label:has(:disabled) {background:#f6f7f9;color:#677786;cursor:not-allowed}
    </style>
    <button class="btn btn-primary btn-sm" id="add-level" type="button">+ Thêm cấp duyệt</button>
    <p class="mt-2 text-muted">Áp dụng cho đơn hàng mới. Mỗi người chỉ tham gia một lần và giữ điều kiện duyệt tự động riêng. Đơn đã gửi duyệt giữ nguyên quy trình cũ.</p>
</fieldset>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const mode = document.getElementById('approval-mode');
    const roles = document.getElementById('role-steps');
    const users = document.getElementById('user-steps');
    const list = document.getElementById('approval-levels');
    const clone = id => document.getElementById(id).content.firstElementChild.cloneNode(true);
    const people = @json($people);
    const directory = new Map(people.map(person => [String(person.id), person]));
    const dialog = document.getElementById('approver-picker');
    const find = selector => dialog.querySelector(selector);
    const search = find('input[type=search]');
    const results = find('[data-results]');
    const size = find('[data-size]');
    const apply = find('[data-apply]');
    const normalize = value => value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/đ/g,'d').trim();
    let current, selected, assignedElsewhere, page;
    function updateCount() {
        find('[data-count]').textContent = 'Đã chọn ' + selected.size + ' người';
        apply.disabled = !selected.size;
    }
    function render() {
        const term = normalize(search.value);
        const filtered = people.filter(person => normalize(person.name).includes(term) || ('#'+person.id).includes(term));
        const total = filtered.length;
        const limit = Number(size.value);
        const pages = Math.max(1,Math.ceil(total / limit));
        page = Math.min(pages,Math.max(1,page));
        const start = (page-1)*limit;
        results.replaceChildren();
        if (!total) {
            const empty = document.createElement('p');
            empty.className = 'text-center text-muted py-4';
            empty.textContent = 'Không tìm thấy người phù hợp.';
            results.append(empty);
        }
        for (const person of filtered.slice(start,start+limit)) {
            const id = String(person.id);
            const row = clone('picker-option');
            const check = row.querySelector('input');
            check.disabled = assignedElsewhere.has(id);
            check.checked = selected.has(id);
            check.onchange = () => {
                if (check.checked) selected.add(id);
                else selected.delete(id);
                updateCount();
            };
            row.querySelector('b').textContent = person.name;
            row.querySelector('small').textContent = '#' + id;
            const state = row.querySelector('[data-state]');
            state.textContent = assignedElsewhere.get(id) || (person.auto ? 'Tự động' : 'Thủ công');
            if (person.auto && !check.disabled) state.classList.add('text-success');
            results.append(row);
        }
        results.scrollTop = 0;
        find('[data-range]').textContent = total ? (start+1)+'–'+Math.min(total,start+limit)+' / '+total+' người' : '0 người';
        find('[data-page]').textContent = page+' / '+pages;
        find('[data-prev]').disabled = page <= 1;
        find('[data-next]').disabled = page >= pages;
        updateCount();
    }
    function openPicker(level) {
        current = level;
        selected = new Set();
        assignedElsewhere = new Map();
        for (const other of list.children) {
            for (const input of other.querySelectorAll('[data-members] input')) {
                if (other === level) selected.add(input.value);
                else assignedElsewhere.set(input.value, 'Đã gán ở '+other.querySelector('[data-title]').textContent);
            }
        }
        find('#picker-title').textContent = 'Chọn người duyệt · '+level.querySelector('[data-title]').textContent;
        search.value = '';
        page = 1;
        render();
        dialog.showModal();
        search.focus();
    }
    search.oninput = size.onchange = () => { page = 1; render(); };
    search.onkeydown = event => { if (event.key === 'Enter') event.preventDefault(); };
    find('[data-prev]').onclick = () => { page--; render(); };
    find('[data-next]').onclick = () => { page++; render(); };
    dialog.querySelectorAll('[data-cancel]').forEach(button => button.onclick = () => dialog.close());
    apply.onclick = () => {
        current.querySelector('[data-members]').replaceChildren();
        selected.forEach(id => addMember(current,id));
        refresh();
        dialog.close();
    };
    users.form.addEventListener('submit', event => {
        if (users.disabled) return;
        const empty = Array.from(list.children).find(level => !level.querySelector('[data-members] input'));
        if (empty) { event.preventDefault(); openPicker(empty); }
    });
    function refresh() {
        Array.from(list.children).forEach((level,i) => {
            level.querySelector('[data-title]').textContent = 'Cấp ' + (i+1);
            const rule = level.querySelector('[data-rule]');
            rule.name = 'levels[' + i + '][rule]';
            level.querySelector('[data-up]').disabled = i === 0;
            level.querySelector('[data-down]').disabled = i === list.children.length-1;
            level.querySelector('[data-remove]').disabled = list.children.length === 1;
            const members = level.querySelectorAll('[data-members] input');
            members.forEach(input => input.name = 'levels[' + i + '][users][]');
            level.querySelector('[data-add]').textContent = members.length ? 'Thêm hoặc đổi người duyệt' : '+ Chọn người duyệt';
            level.querySelector('[data-hint]').textContent = !members.length ? 'Chọn ít nhất một người cho cấp này.' : members.length === 1 ? 'Chờ người được gán duyệt.'
                : rule.value === 'all' ? 'Cần đủ ' + members.length + ' người duyệt.'
                : 'Chỉ cần một người duyệt, kể cả duyệt tự động. Những người còn lại sẽ được bỏ qua.';
        });
    }
    function addMember(level,id) {
        const row = clone('user-row');
        const person = directory.get(String(id));
        if (!person) return;
        row.querySelector('input').value = id;
        row.querySelector('[data-person]').textContent = person.name+' #'+id;
        row.querySelector('[data-auto]').textContent = person.auto ? 'Tự động' : 'Thủ công';
        row.querySelector('button').onclick = () => { row.remove(); refresh(); };
        level.querySelector('[data-members]').append(row);
    }
    function addLevel(data = {}) {
        const level = clone('level-row');
        const rule = level.querySelector('[data-rule]');
        rule.value = data.rule === 'any' ? 'any' : 'all';
        rule.onchange = refresh;
        level.querySelector('[data-add]').onclick = () => openPicker(level);
        level.querySelector('[data-up]').onclick = () => { level.previousElementSibling.before(level); refresh(); };
        level.querySelector('[data-down]').onclick = () => { level.nextElementSibling.after(level); refresh(); };
        level.querySelector('[data-remove]').onclick = () => { level.remove(); refresh(); };
        list.append(level);
        (Array.isArray(data.users) && data.users.length ? data.users : []).forEach(id => addMember(level,id));
    }
    function update() {
        const named = mode.value === 'levels';
        roles.hidden = roles.disabled = named;
        users.hidden = users.disabled = !named;
        if (!named && !roles.querySelector('.step-row')) document.getElementById('add-step').click();
    }
    const initial = @json($initial);
    (Array.isArray(initial) && initial.length ? initial : [{}]).forEach(addLevel);
    refresh();
    document.getElementById('add-level').onclick = () => { addLevel(); refresh(); };
    mode.onchange = update;
    update();
});
</script>
@endpush
