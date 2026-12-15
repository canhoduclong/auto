@extends($notesLayout)
@section('title', 'Ghi chú')

@section('content')
<div class="px-3 px-lg-4 py-3">
    <header class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h4 mb-0"><i class="bi bi-journal-text text-primary me-2" aria-hidden="true"></i>Ghi chú</h1>
        <a class="btn btn-sm btn-outline-primary" href="#warehouse-note-create">
            <i class="bi bi-plus-lg" aria-hidden="true"></i> Thêm ghi chú
        </a>
    </header>
    @include('customer-debt.periodic-alerts')
    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif

    @if($reminders->isNotEmpty())
        <section class="card border-warning shadow-sm mb-3" aria-labelledby="warehouse-note-reminders">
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
                        <form method="POST" action="{{ route($notesRoute.'.complete', $reminder) }}">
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
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h2 id="warehouse-note-list" class="h6 mb-0">Danh sách ghi chú</h2>
                </div>
                <div class="card-body">
                    @forelse($notes->groupBy(fn ($note) => $note->note_date->toDateString()) as $dayNotes)
                        <h3 class="h6 text-muted mt-2"><i class="bi bi-calendar3 me-2" aria-hidden="true"></i>{{ $dayNotes->first()->note_date->format('d/m/Y') }}</h3>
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
                                    <a class="btn btn-sm btn-outline-secondary text-nowrap" href="{{ route($notesRoute.'.edit', $note) }}">
                                        <i class="bi bi-pencil" aria-hidden="true"></i> Sửa
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @empty
                        <div class="text-center text-muted py-4">
                            <i class="bi bi-journal fs-4 d-block mb-2" aria-hidden="true"></i>
                            Chưa có ghi chú.
                        </div>
                    @endforelse
                    {{ $notes->links('pagination::bootstrap-5') }}
                </div>
            </div>
        </section>
        <section class="col-lg-5" aria-labelledby="warehouse-note-create">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h2 id="warehouse-note-create" class="h6 mb-0">Thêm ghi chú</h2>
                </div>
                <form class="card-body" method="POST" action="{{ route($notesRoute.'.store') }}">
                    @csrf
                    @include('warehouse.notes.fields', ['note' => null])
                    <button class="btn btn-primary mt-3" type="submit">Lưu ghi chú</button>
                </form>
            </div>
        </section>
    </div>
</div>
@endsection
