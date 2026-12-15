@if($errors->any())
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
<div class="row g-3">
    <div class="col-sm-6">
        <label for="note-date" class="form-label">Ngày ghi chú</label>
        <input id="note-date" name="note_date" class="form-control" type="date"
            value="{{ old('note_date', isset($note) ? $note->note_date->toDateString() : $today->toDateString()) }}" required>
    </div>
    <div class="col-sm-6">
        <label for="appointment-date" class="form-label">Ngày hẹn</label>
        <input id="appointment-date" name="appointment_date" class="form-control" type="date"
            value="{{ old('appointment_date', isset($note) ? $note->appointment_date?->toDateString() : null) }}"
            aria-describedby="appointment-help">
        <div id="appointment-help" class="form-text">Có thể để trống. Lịch hẹn hiện ở mục nhắc hẹn từ một ngày trước hạn.</div>
    </div>
    <div class="col-12">
        <label for="note-title" class="form-label">Tiêu đề</label>
        <input id="note-title" name="title" class="form-control" value="{{ old('title', $note->title ?? '') }}"
            maxlength="200" placeholder="Ví dụ: Làm việc với nhà máy" required>
    </div>
    <div class="col-12">
        <label for="note-content" class="form-label">Nội dung</label>
        <textarea id="note-content" name="content" class="form-control" rows="4" maxlength="5000">{{ old('content', $note->content ?? '') }}</textarea>
    </div>
</div>
