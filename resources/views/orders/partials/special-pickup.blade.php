@push('scripts')
<script src="{{ asset('js/special-warehouse-pickup.js') }}?v={{ filemtime(public_path('js/special-warehouse-pickup.js')) }}"></script>
<script>window.specialPickupEndpoints = { options: @json(route('special-pickup.options')), store: @json(route('special-pickup.store')) };</script>
@endpush
