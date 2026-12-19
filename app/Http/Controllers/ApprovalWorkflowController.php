<?php

namespace App\Http\Controllers;

use App\Models\ApprovalWorkflow;
use App\Models\ProcessDefinition;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ApprovalWorkflowController extends Controller
{
    public function index(): View
    {
        $workflows = ApprovalWorkflow::with('steps.assignee')->latest()->paginate(15);

        $processes = ProcessDefinition::latest()->get();
        $userIds = $processes->flatMap(fn ($process) => collect($process->configuration['steps'] ?? [])->pluck('user_id'))->unique();
        $processUsers = User::whereIn('id', $userIds)->get()->keyBy('id');

        return view('approval_workflows.index', compact('workflows', 'processes', 'processUsers'));
    }

    public function create(): View
    {
        $roles = Role::query()->orderBy('name')->pluck('name');
        $activities = ApprovalWorkflow::availableActivities();
        $users = User::query()->whereHas('roles')->orderBy('name')->get(['id', 'name']);
        $automatic = \App\Models\OrderAutoApprovalRule::where('order_type', 'new_order')->where('enabled', true)->pluck('user_id');

        return view('approval_workflows.create', compact('roles', 'activities', 'users', 'automatic'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:100|unique:approval_flows,code',
            'name' => 'required|string|max:255',
            'is_active' => 'nullable|boolean',
            'applies_to' => 'required|array|min:1',
            'applies_to.*' => ['required', 'string', Rule::in(array_keys(ApprovalWorkflow::availableActivities()))],
            'mode' => 'sometimes|required|in:roles,sequential,parallel,levels',
            'levels' => 'exclude_unless:mode,levels|required|array|list|min:1',
            'levels.*.rule' => 'required|in:all,any',
            'levels.*.users' => 'required|array|list|min:1',
            'levels.*.users.*' => 'required|integer|distinct|exists:users,id',
            'assignees' => 'exclude_unless:mode,sequential,parallel|required|array|min:1',
            'assignees.*' => 'required|integer|distinct|exists:users,id',
            'steps' => 'exclude_if:mode,sequential,parallel,levels|required|array|min:1',
            'steps.*.role_slug' => 'required|string|max:100|exists:roles,name',
            'steps.*.can_skip' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($data): void {
            $activities = array_values(array_unique($data['applies_to']));
            $steps = $this->validatedSteps($data, $activities);

            if (! empty($data['is_active'])) {
                $this->deactivateOverlappingWorkflows($activities);
            }

            $workflow = ApprovalWorkflow::create([
                'code' => $data['code'],
                'name' => $data['name'],
                'is_active' => (bool) ($data['is_active'] ?? false),
                'applies_to' => $activities,
            ]);

            $this->replaceSteps($workflow, $steps);
        });

        return redirect()->route('approval-workflows.index')->with('success', 'Đã tạo quy trình xét duyệt thành công.');
    }

    public function edit(ApprovalWorkflow $approvalWorkflow): View
    {
        $roles = Role::query()->orderBy('name')->pluck('name');
        $activities = ApprovalWorkflow::availableActivities();
        $users = User::query()->whereHas('roles')->orderBy('name')->get(['id', 'name']);
        $automatic = \App\Models\OrderAutoApprovalRule::where('order_type', 'new_order')->where('enabled', true)->pluck('user_id');
        $approvalWorkflow->load(['steps' => function ($query) {
            $query->orderBy('step_order');
        }]);

        return view('approval_workflows.edit', compact('approvalWorkflow', 'roles', 'activities', 'users', 'automatic'));
    }

    public function update(Request $request, ApprovalWorkflow $approvalWorkflow): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:100', Rule::unique('approval_flows', 'code')->ignore($approvalWorkflow->id)],
            'name' => 'required|string|max:255',
            'is_active' => 'nullable|boolean',
            'applies_to' => 'required|array|min:1',
            'applies_to.*' => ['required', 'string', Rule::in(array_keys(ApprovalWorkflow::availableActivities()))],
            'mode' => 'sometimes|required|in:roles,sequential,parallel,levels',
            'levels' => 'exclude_unless:mode,levels|required|array|list|min:1',
            'levels.*.rule' => 'required|in:all,any',
            'levels.*.users' => 'required|array|list|min:1',
            'levels.*.users.*' => 'required|integer|distinct|exists:users,id',
            'assignees' => 'exclude_unless:mode,sequential,parallel|required|array|min:1',
            'assignees.*' => 'required|integer|distinct|exists:users,id',
            'steps' => 'exclude_if:mode,sequential,parallel,levels|required|array|min:1',
            'steps.*.role_slug' => 'required|string|max:100|exists:roles,name',
            'steps.*.can_skip' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($data, $approvalWorkflow): void {
            $approvalWorkflow = ApprovalWorkflow::lockForUpdate()->findOrFail($approvalWorkflow->id);
            $activities = array_values(array_unique($data['applies_to']));
            $steps = $this->validatedSteps($data, $activities);

            if (! empty($data['is_active'])) {
                $this->deactivateOverlappingWorkflows($activities, $approvalWorkflow->id);
            }

            $approvalWorkflow->update([
                'code' => $data['code'],
                'name' => $data['name'],
                'is_active' => (bool) ($data['is_active'] ?? false),
                'applies_to' => $activities,
            ]);

            $this->replaceSteps($approvalWorkflow, $steps);
        });

        return redirect()->route('approval-workflows.index')->with('success', 'Đã cập nhật quy trình xét duyệt thành công.');
    }

    private function validatedSteps(array $data, array $activities): array
    {
        if (($data['mode'] ?? 'roles') === 'roles') {
            return collect($data['steps'])->map(fn ($step) => [
                'role_slug' => $step['role_slug'], 'can_skip' => (bool) ($step['can_skip'] ?? false),
            ])->values()->all();
        }
        $levels = match ($data['mode']) {
            'levels' => $data['levels'],
            'parallel' => [['rule' => 'all', 'users' => $data['assignees']]],
            'sequential' => array_map(fn ($id) => ['rule' => 'all', 'users' => [$id]], array_values($data['assignees'])),
        };
        $ids = collect($levels)->pluck('users')->flatten()->map(fn ($id) => (int) $id)->all();
        if ($activities !== [ApprovalWorkflow::ACTIVITY_ORDER_CREATE]
            || User::whereIn('id', $ids)->whereHas('roles')->count() !== count($ids)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assignees' => 'Chỉ chọn Tạo đơn hàng mới và mỗi người có vai trò một lần.',
            ]);
        }

        $steps = [];
        foreach ($levels as $index => $level) {
            foreach ($level['users'] as $id) {
                $steps[] = [
                    'role_slug' => 'assigned_user', 'assigned_user_id' => (int) $id,
                    'approval_level' => $index + 1, 'any_approver' => $level['rule'] === 'any',
                    'parallel' => count($level['users']) > 1,
                ];
            }
        }

        return $steps;
    }

    private function replaceSteps(ApprovalWorkflow $workflow, array $steps): void
    {
        // Approval orders reference step IDs. Keep prior versions for orders already submitted.
        $current = $workflow->steps()->get();
        if ($current->count() === count($steps) && $current->every(function ($row, $i) use ($steps) {
            return $row->role_slug === $steps[$i]['role_slug']
                && (int) $row->assigned_user_id === (int) ($steps[$i]['assigned_user_id'] ?? 0)
                && (int) $row->approval_level === (int) ($steps[$i]['approval_level'] ?? 0)
                && (bool) $row->any_approver === ($steps[$i]['any_approver'] ?? false)
                && (bool) $row->parallel === ($steps[$i]['parallel'] ?? false)
                && (bool) $row->can_skip === ($steps[$i]['can_skip'] ?? false);
        })) {
            return;
        }
        $offset = (int) $current->max('step_order');
        $workflow->steps()->update(['retired_at' => now()]);
        foreach ($steps as $index => $step) {
            $workflow->steps()->create($step + ['step_order' => $offset + $index + 1]);
        }
    }

    private function deactivateOverlappingWorkflows(array $activities, ?int $exceptWorkflowId = null): void
    {
        $query = ApprovalWorkflow::query();

        if ($exceptWorkflowId !== null) {
            $query->where('id', '!=', $exceptWorkflowId);
        }

        $query->where(function ($overlapQuery) use ($activities): void {
            foreach ($activities as $activity) {
                $overlapQuery->orWhereJsonContains('applies_to', $activity);
            }
        })->update(['is_active' => false]);
    }
}
