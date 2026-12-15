@extends($notesLayout)
@section('title', 'Sửa ghi chú')

@section('content')
<section class="card col-lg-8 col-xl-6">
    <div class="card-header"><h1 class="h5 mb-0">Sửa ghi chú</h1></div>
    <form class="card-body" method="POST" action="{{ route($notesRoute.'.update', $note) }}">
        @csrf
        @method('PUT')
        @include('warehouse.notes.fields')
        <div class="mt-3 d-flex gap-2">
            <button class="btn btn-primary" type="submit">Lưu thay đổi</button>
            <a href="{{ route($notesRoute.'.index') }}" class="btn btn-outline-secondary">Quay lại</a>
        </div>
    </form>
</section>
@endsection
