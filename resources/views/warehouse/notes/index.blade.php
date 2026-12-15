@extends('layouts.warehouse')
@section('title', 'Ghi chú')

@section('content')
<h1 class="h5 mb-3">Ghi chú</h1>
@if(session('success'))
    <div class="alert alert-success" role="status">{{ session('success') }}</div>
@endif

@if($reminders->isNotEmpty())
    <section class="card border-warning mb-3" aria-labelledby="warehouse-note-reminders">
        <div class="card-header bg-warning-subtle d-flex align-items-center gap-2">
            <i class="bi bi-bell-fill" aria-hidden="true"></i>
            <h2 id="warehouse-note-reminders" class="h6 mb-0">Nhắc lịch hẹn</h2>
            <span class="badge bg-danger">{{ $reminders->count() }}</span>
        </div>
        <ul class="list-group list-group-flush">
            @foreach($reminders as $reminder)
                @php($appointmentDate = $reminder->appointment_date->toDateString())
                <li class="list-group-item d-flex align-items-start justify-content-between flex-wrap gap-2">
                    <div class="text-break">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-semibold">{{ $reminder->title }}</span>
                            @if($appointmentDate < $today->toDateString())
                                <span class="badge bg-danger">Quá hạn</span>
                            @elseif($appointmentDate === $today->toDateString())
                                <span class="badge bg-warning text-dark">Hôm nay</span>
                            @else
                                <span class="badge bg-warning text-dark">Ngày mai</span>
                            @endif
                        </div>
                        <div class="small text-muted">Hẹn ngày {{ $reminder->appointment_date->format('d/m/Y') }}</div>
                        @if($reminder->content)
                            <div class="mt-1" style="white-space: pre-wrap">{{ $reminder->content }}</div>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('warehouse.notes.complete', $reminder) }}">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-sm btn-outline-success" type="submit"><i class="bi bi-check-lg" aria-hidden="true"></i> Hoàn thành</button>
                    </form>
                </li>
            @endforeach
        </ul>
    </section>
@endif

<div class="row g-3">
    <section class="col-lg-7" aria-labelledby="warehouse-note-list">
        <div class="card">
            <div class="card-header">
                <h2 id="warehouse-note-list" class="h6 mb-0">Danh sách ghi chú</h2>
            </div>
            <div class="card-body">
                @forelse($notes->groupBy(fn ($note) => $note->note_date->toDateString()) as $dayNotes)
                    <h3 class="h6 text-muted mt-2">{{ $dayNotes->first()->note_date->format('d/m/Y') }}</h3>
                    <ul class="list-group mb-3">
                        @foreach($dayNotes as $note)
                            <li class="list-group-item d-flex align-items-start justify-content-between gap-2">
                                <div class="text-break">
                                    <div class="fw-semibold">{{ $note->title }}</div>
                                    @if($note->content)
                                        <div class="mt-1" style="white-space: pre-wrap">{{ $note->content }}</div>
                                    @endif
                                    @if($note->appointment_date)
                                        <div class="small text-muted mt-2">
                                            <i class="bi bi-calendar-event" aria-hidden="true"></i> Hẹn ngày {{ $note->appointment_date->format('d/m/Y') }}
                                            @if($note->appointment_completed)
                                                <span class="badge bg-success ms-1">Đã hoàn thành</span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                                <a class="btn btn-sm btn-outline-secondary text-nowrap" href="{{ route('warehouse.notes.edit', $note) }}">
                                    <i class="bi bi-pencil" aria-hidden="true"></i> Sửa
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @empty
                    <p class="text-muted mb-0">Chưa có ghi chú.</p>
                @endforelse
                {{ $notes->links('pagination::bootstrap-5') }}
            </div>
        </div>
    </section>
    <section class="col-lg-5" aria-labelledby="warehouse-note-create">
        <div class="card">
            <div class="card-header">
                <h2 id="warehouse-note-create" class="h6 mb-0">Thêm ghi chú</h2>
            </div>
            <form class="card-body" method="POST" action="{{ route('warehouse.notes.store') }}">
                @csrf
                @include('warehouse.notes.fields', ['note' => null])
                <button class="btn btn-primary mt-3" type="submit">Lưu ghi chú</button>
            </form>
        </div>
    </section>
</div>
@endsection
