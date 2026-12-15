<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CustomerDebtMonitorController;
use App\Models\WarehouseNote;
use App\Services\CustomerDebtSheetService;
use App\Services\CustomerDebtVouchers;
use Illuminate\Http\Request;

class NoteController extends Controller
{
    public function index(Request $request, CustomerDebtSheetService $sheets, CustomerDebtVouchers $vouchers)
    {
        $today = today(config('app.display_timezone') ?: config('app.timezone'));
        $ownedNotes = WarehouseNote::query()->where('user_id', $request->user()->id);
        $reminders = (clone $ownedNotes)->where('appointment_completed', false)
            ->where('appointment_date', '<=', $today->copy()->addDay()->toDateString())
            ->orderBy('appointment_date')->orderBy('id')->get();
        $notes = $ownedNotes->orderByDesc('note_date')->orderByDesc('id')->paginate(20);

        $context = app(CustomerDebtMonitorController::class)->debtContext($request, $sheets, voucherRead: true);
        $customers = collect($context['customerDebts'])->concat(
            collect($context['groups'])->whereNull('customer_id')
        );
        $periodicAlerts = $vouchers->duePeriodicRequests($customers);

        return view('warehouse.notes.index', compact('today', 'reminders', 'notes', 'periodicAlerts') + $this->navigation($request));
    }

    public function store(Request $request)
    {
        $note = new WarehouseNote($this->validatedNote($request));
        $note->user_id = $request->user()->id;
        $note->save();

        return redirect()->route($this->navigation($request)['notesRoute'].'.index')->with('success', 'Đã lưu ghi chú.');
    }

    public function edit(Request $request, WarehouseNote $note)
    {
        $this->ensureOwner($request, $note);

        return view('warehouse.notes.edit', compact('note') + $this->navigation($request));
    }

    public function update(Request $request, WarehouseNote $note)
    {
        $this->ensureOwner($request, $note);
        $note->fill($this->validatedNote($request));
        if ($note->isDirty('appointment_date')) {
            $note->appointment_completed = false;
        }
        $note->save();

        return redirect()->route($this->navigation($request)['notesRoute'].'.index')->with('success', 'Đã cập nhật ghi chú.');
    }

    public function complete(Request $request, WarehouseNote $note)
    {
        $this->ensureOwner($request, $note);
        abort_unless($note->appointment_date, 404);

        $note->appointment_completed = true;
        $note->save();

        return back()->with('success', 'Đã đánh dấu lịch hẹn hoàn thành.');
    }

    private function navigation(Request $request): array
    {
        if ($request->routeIs('customer-debt.notes.*')) {
            return [
                'notesRoute' => 'customer-debt.notes',
                'notesLayout' => $request->user()->isAdmin() && !in_array($request->session()->get('active_role'), ['account', 'accountant', 'accounting'], true)
                    ? 'layouts.admin' : 'layouts.accounting',
            ];
        }

        return ['notesRoute' => 'warehouse.notes', 'notesLayout' => 'layouts.warehouse'];
    }

    private function ensureOwner(Request $request, WarehouseNote $note): void
    {
        abort_unless((int) $note->user_id === (int) $request->user()->id, 404);
    }

    private function validatedNote(Request $request): array
    {
        return $request->validate([
            'note_date' => 'required|date_format:Y-m-d',
            'title' => 'required|string|max:200',
            'content' => 'nullable|string|max:5000',
            'appointment_date' => 'nullable|date_format:Y-m-d|after_or_equal:note_date',
        ]);
    }
}
