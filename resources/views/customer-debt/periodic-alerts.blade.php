<section id="periodic-debt-alerts" class="card border-0 shadow-sm mb-3" aria-labelledby="periodic-debt-alerts-title">
    <div class="card-header bg-white d-flex align-items-center gap-2 py-3">
        <i class="bi bi-calendar-check text-primary" aria-hidden="true"></i>
        <h2 id="periodic-debt-alerts-title" class="h6 mb-0">Khách hàng đến hạn chốt công nợ</h2>
        @if($periodicAlerts->isNotEmpty())
            <span class="badge bg-danger rounded-pill">{{ $periodicAlerts->count() }}</span>
        @endif
    </div>
    @if($periodicAlerts->isEmpty())
        <p class="small text-muted px-3 py-3 mb-0">Hiện không có khách hàng đến hạn chốt cần lập đề nghị thanh toán.</p>
    @else
        <div class="table-responsive" style="max-height: 22rem">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light sticky-top">
                    <tr>
                        <th scope="col" class="ps-3">Khách hàng</th>
                        <th scope="col" class="text-nowrap">Ngày chốt</th>
                        <th scope="col" class="text-nowrap">Hạn thanh toán</th>
                        @if(auth()->user()->canManageCustomerDebt())
                            <th scope="col" class="text-end pe-3">Đề nghị thanh toán</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($periodicAlerts as $alert)
                        <tr>
                            <th scope="row" class="ps-3 fw-semibold">{{ $alert['name'] }}</th>
                            <td class="text-nowrap">
                                {{ $alert['closes_on']->format('d/m/Y') }}
                                <span class="badge ms-1 {{ $alert['overdue'] ? 'bg-danger' : 'bg-warning text-dark' }}">{{ $alert['overdue'] ? 'Quá hạn chốt' : 'Chốt hôm nay' }}</span>
                            </td>
                            <td class="text-nowrap">{{ $alert['due_on']->format('d/m/Y') }}</td>
                            @if(auth()->user()->canManageCustomerDebt())
                                <td class="text-end pe-3">
                                    <form method="POST" action="{{ route('customer-debt.payment-requests.close-periodic') }}">
                                        @csrf
                                        <input type="hidden" name="cycle_close" value="{{ $alert['closes_on']->toDateString() }}">
                                        <input type="hidden" name="targets[]" value="{{ $alert['identity'] }}">
                                        <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap">Lập phiếu</button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
