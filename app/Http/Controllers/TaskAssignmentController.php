<?php

namespace App\Http\Controllers;

use App\Models\ApprovalWorkflow;
use App\Models\TaskAssignee;
use App\Models\TaskAssignment;
use App\Models\TaskCompletionImage;
use App\Models\TaskStatusLog;
use App\Models\TaskDelegateConfig;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\TaskMenuService;
use Carbon\Carbon;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class TaskAssignmentController extends Controller
{
    protected $settings;

    public function __construct(private ApprovalService $approvalService)
    {
        try {
            $this->settings = Cache::remember('settings', 60, function () {
                return Setting::all()->keyBy('key');
            });
        } catch (Throwable $e) {
            report($e);
            $this->settings = collect();
        }

        view()->share('settings', $this->settings);
    }

    // ── Index ─────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user = auth()->user();

        $q = TaskAssignment::with(['creator:id,name', 'assigner:id,name,job_title', 'workflow:id,name', 'approvalSteps.step', 'assignees.user:id,name'])
            ->publicationVisibleTo($user)->latest();

        // Role-based visibility
        if (!$user->hasRole('admin') && !$user->hasRole('CEO') && !$user->hasRole('manager')) {
            $userRoles = $user->roles->pluck('name')->toArray();
            $q->where(function ($inner) use ($user, $userRoles) {
                $inner->where('created_by', $user->id)
                      ->orWhere('publication_approver_id', $user->id)
                      // custom assignee
                      ->orWhereHas('assignees', fn ($s) => $s->where('user_id', $user->id))
                      // workflow step actor
                      ->orWhereHas('approvalSteps', fn ($s) => $s->where('approved_by', $user->id))
                      ->orWhereHas('approvalSteps.step', fn ($s) => $s->whereIn('role_slug', $userRoles));
            });
        }

        // Filters
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        if ($request->filled('priority')) {
            $q->where('priority', $request->priority);
        }
        if ($request->filled('search')) {
            $kw = $request->search;
            $q->where(function ($s) use ($kw) {
                $s->where('title', 'like', "%{$kw}%")
                  ->orWhere('code', 'like', "%{$kw}%");
            });
        }
        if ($request->filled('created_by')) {
            $q->where('created_by', $request->created_by);
        }

        $tasks = $q->paginate(20)->withQueryString();

        // Counts for tabs
        $counts = [
            'all'         => TaskAssignment::count(),
            'pending'     => TaskAssignment::where('status', 'pending')->count(),
            'in_progress' => TaskAssignment::whereIn('status', ['in_progress', TaskAssignment::STATUS_PROCESSING])->count(),
            'completed'   => TaskAssignment::where('status', 'completed')->count(),
        ];

        return view('task_assignments.index', compact('tasks', 'counts'));
    }

    // ── Create ────────────────────────────────────────────────────────

    public function create(Request $request)
    {
        $user = auth()->user();
        abort_unless(TaskMenuService::canAssignTasks($user) || TaskDelegateConfig::canAssignTasks($user), 403);
        $isFrontRoles = $user && $user->isSalesFlowRole();
        $isFrontendRoute = $request->routeIs('tasks.create');

        $workflows = ApprovalWorkflow::where('is_active', true)
            ->where(function ($q) {
                $q->whereJsonContains('applies_to', ApprovalWorkflow::ACTIVITY_TASK_ASSIGNMENT)
                  ->orWhereNull('applies_to');
            })
            ->with('steps')
            ->get();

        $allowedAssignees = $this->allowedAssigneesFor($user);

        // Pre-select parent from query string
        $parentId = $request->query('parent_id');

        $users = User::orderBy('name')->get(['id', 'name']);
        $debtCustomers = \App\Models\Customer::visibleTo($user)->orderBy('name')->get(['id', 'name']);

        $useFrontend = $isFrontRoles && $isFrontendRoute;
        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $indexRoute = $useFrontend ? 'tasks.index' : 'task-assignments.index';
        $storeRoute = $useFrontend ? 'tasks.store' : 'task-assignments.store';

        return view('task_assignments.create', compact('debtCustomers', 'workflows', 'users', 'allowedAssignees', 'parentId', 'layout', 'indexRoute', 'storeRoute'));
    }

    // ── Store ─────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $user = auth()->user();
        abort_unless(TaskMenuService::canAssignTasks($user) || TaskDelegateConfig::canAssignTasks($user), 403);

        $data = $request->validate([
            'publication_approver_id' => 'required|integer|exists:users,id|not_in:'.$user->id,
            'work_kind' => 'nullable|in:execution,coordination',
            'proposal_id' => 'nullable|integer|exists:operating_proposals,id',
            'accountable_user_id' => 'required|integer|exists:users,id',
            'acceptance_due_at' => 'required|date|after:now',
            'task_type' => 'nullable|in:default,checklist,debt_collection',
            'debt_items' => 'required_if:task_type,debt_collection|array|max:100',
            'debt_items.*.customer_id' => 'required|integer|exists:customers,id',
            'debt_items.*.sale_id' => 'required|integer|exists:users,id',
            'debt_items.*.target' => 'required|numeric|min:1|max:999999999999',
            'title'            => 'required|string|max:255',
            'description'      => 'nullable|string|max:20000',
            'priority'         => 'required|in:low,medium,high,urgent',
            'approval_flow_id' => 'nullable|exists:approval_flows,id',
            'parent_id'        => 'nullable|exists:task_assignments,id',
            'due_date'         => 'required|date_format:Y-m-d|after_or_equal:today',
            'attachments'      => 'nullable|array',
            'attachments.*'    => 'nullable|file|max:10240|mimes:jpg,jpeg,png,pdf,doc,docx,xlsx,zip',
            'assignee_ids'     => 'required|array|min:1',
            'assignee_ids.*'   => 'required|integer|distinct|exists:users,id',
        ]);

        if (!empty($data['due_date'])) {
            $data['due_date'] = Carbon::createFromFormat('!Y-m-d', $data['due_date'])->endOfDay()->format('Y-m-d H:i:s');
        }

        if (!in_array((int)$data['accountable_user_id'], array_map('intval',$data['assignee_ids']),true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['accountable_user_id'=>'Người chủ trì phải thuộc danh sách người nhận việc.']);
        }
        if (Carbon::parse($data['acceptance_due_at'])->gt(Carbon::parse($data['due_date']))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['acceptance_due_at'=>'Hạn tiếp nhận không được sau hạn hoàn thành.']);
        }
        if (!empty($data['proposal_id'])) {
            $proposal=\App\Models\OperatingProposal::findOrFail($data['proposal_id']);
            abort_unless($proposal->status==='approved' && ((int)$proposal->created_by===(int)$user->id || $user->hasRole('admin')),403);
        }

        if (!empty($data['parent_id'])) {
            $parent=TaskAssignment::findOrFail($data['parent_id']);
            abort_if($parent->awaitsPublication(), 422, 'Công việc cha chưa được duyệt công bố.');
            abort_unless($this->canViewTask($parent,$user) && ((int)$parent->created_by===(int)$user->id || $parent->assignees()->where('user_id',$user->id)->exists() || $user->hasRole('admin')),403);
            abort_if(in_array($parent->status,['done','cancelled'],true),422,'Việc cha đã kết thúc.');
        }

        // Validate that chosen assignees are actually allowed for this user
        if (!empty($data['assignee_ids'])) {
            $allowed = $this->allowedAssigneesFor($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($data['assignee_ids'] as $aid) {
                if (!in_array((int) $aid, $allowed, true)) {
                    return back()->withInput()->withErrors(['assignee_ids' => 'Bạn không có quyền giao việc cho người dùng đã chọn.']);
                }
            }
        }

        $debtItems = [];
        if (($data['task_type'] ?? 'default') === 'debt_collection') {
            $customers = \App\Models\Customer::visibleTo($user)->whereIn('id', array_column($data['debt_items'], 'customer_id'))->get()->keyBy('id');
            $sales = $this->allowedAssigneesFor($user)->keyBy('id');
            foreach ($data['debt_items'] as $item) {
                if (!$customers->has($item['customer_id']) || !$sales->has($item['sale_id']) || !in_array((int) $item['sale_id'], array_map('intval', $data['assignee_ids']), true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['debt_items' => 'Khách hàng phải thuộc quyền truy cập; sale phụ trách phải nằm trong danh sách người nhận việc đã chọn.']);
                }
                $debtItems[] = ['customer_id' => (int) $item['customer_id'], 'customer_name' => $customers[$item['customer_id']]->name, 'sale_id' => (int) $item['sale_id'], 'sale_name' => $sales[$item['sale_id']]->name, 'target' => round((float) $item['target'], 2), 'collected' => 0];
            }
        }

        if (!empty($data['approval_flow_id'])) {
            $validWorkflow=ApprovalWorkflow::whereKey($data['approval_flow_id'])->where('is_active',true)
                ->where(fn($q)=>$q->whereJsonContains('applies_to',ApprovalWorkflow::ACTIVITY_TASK_ASSIGNMENT)->orWhereNull('applies_to'))->exists();
            if (!$validWorkflow) throw \Illuminate\Validation\ValidationException::withMessages(['approval_flow_id'=>'Quy trình không còn hoạt động hoặc không áp dụng cho giao việc.']);
        }

        // Handle file uploads
        $paths = [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $paths[] = \App\Support\TaskDocumentStorage::store($file, 'task_assignments/' . now()->format('Y/m'));
            }
        }

        $task = DB::transaction(function () use ($data,$user,$paths,$debtItems) {
        $task = TaskAssignment::create([
            'work_kind' => $data['work_kind'] ?? 'execution',
            'proposal_id' => $data['proposal_id'] ?? null,
            'accountable_user_id' => $data['accountable_user_id'],
            'acceptance_due_at' => $data['acceptance_due_at'],
            'task_type' => $data['task_type'] ?? 'default',
            'debt_items' => $debtItems ?: null,
            'code'             => TaskAssignment::generateCode(),
            'title'            => $data['title'],
            'description'      => $data['description'] ?? null,
            'priority'         => $data['priority'],
            'approval_flow_id' => $data['approval_flow_id'] ?? null,
            'parent_id'        => $data['parent_id'] ?? null,
            'due_date'         => $data['due_date'] ?? null,
            'created_by'       => $user->id,
            'status'           => TaskAssignment::STATUS_DRAFT,
            'publication_approver_id' => $data['publication_approver_id'],
            'publication_status' => 'pending',
            'publication_assignee_ids' => array_map('intval', $data['assignee_ids']),
            'attachments'      => $paths ?: null,
        ]);

        // Recipients are activated only after the selected person approves publication.
            return $task;
        });

        $task->publicationApprover?->notify(new \App\Notifications\OperatingNotification('Công việc chờ duyệt công bố', $task->title, route('tasks.show', $task)));

        return redirect()->route('task-assignments.show', $task)
            ->with('success', 'Đã gửi '.$task->code.' cho người duyệt. Công việc chưa được công bố cho người nhận.');
    }

    public function publicationDecision(Request $request, TaskAssignment $taskAssignment)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'required_if:decision,reject|nullable|string|max:2000']);
        app(\App\Services\TaskPublicationService::class)->decide($taskAssignment, $request->user(), $data['decision'], $data['reason'] ?? null);
        return back()->with('success', $data['decision'] === 'approve' ? 'Đã duyệt và công bố công việc cho những người nhận được chọn.' : 'Đã gửi yêu cầu chỉnh sửa cho người tạo.');
    }

    public function resubmitPublication(Request $request, TaskAssignment $taskAssignment)
    {
        app(\App\Services\TaskPublicationService::class)->resubmit($taskAssignment, $request->user());
        return back()->with('success', 'Đã gửi duyệt công bố lại.');
    }

    // ── Show ──────────────────────────────────────────────────────────

    public function show(TaskAssignment $taskAssignment)
    {
        abort_unless($this->canViewTask($taskAssignment, auth()->user()), 403);

        $task = $taskAssignment->load([
            'creator:id,name', 'assigner:id,name,job_title',
            'publicationApprover:id,name',
            'workflow.steps',
            'parent:id,code,title',
            'subTasks.creator:id,name', 'subTasks.assigner:id,name,job_title',
            'subTasks.assignees.user:id,name',
            'subTasks.statusLogs.changedBy:id,name',
            'subTasks.statusLogs.documents',
            'statusLogs.changedBy:id,name',
            'statusLogs.documents',
            'completionImages.uploader:id,name',
            'subTasks.completionImages.uploader:id,name',
            'approvalSteps.step',
            'approvalSteps.approver:id,name',
            'assignees.user:id,name',
        ]);

        $user    = auth()->user();
        $canAct  = $this->approvalService->canApproveTaskStep($task, $user);
        $current = $this->approvalService->getCurrentPendingTaskStep($task);
        $isFrontRoles = $user && $user->isSalesFlowRole();
        $isWarehouse = $user && $user->hasRole('warehouse');

        // Current user's assignee record (if any)
        $myAssignee = $task->assignees->firstWhere('user_id', $user->id);
        if (request()->isMethod('GET') && ! $task->awaitsPublication() && ! in_array($task->status, ['draft', 'cancelled'], true)) {
            $myAssignee?->recordFirstView();
        }

        $publicationRecipients = $task->awaitsPublication() ? User::whereIn('id', $task->publication_assignee_ids ?? [])->orderBy('name')->get(['id', 'name']) : collect();

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $indexRoute = $isWarehouse ? 'tasks.my-tasks' : ($isFrontRoles ? 'my-tasks' : 'task-assignments.index');
        $showRoute = $isFrontRoles ? 'tasks.show' : 'task-assignments.show';
        $createRoute = $isFrontRoles ? 'tasks.create' : 'task-assignments.create';

        $subTaskAssignees = User::whereKey($this->allowedAssigneesFor($user)->pluck('id'))->with('department:id,name')->orderBy('name')->get(['id', 'name', 'department_id']);
        $canUploadDocuments = $this->canViewTask($task, $user);
        $checklistProgress = $task->task_type === 'checklist' ? app(\App\Services\TaskChecklistProgress::class)->summarize($task) : null;

        if (request()->boolean('presentation')) {
            return view('task_assignments.presentation', compact('task', 'checklistProgress', 'publicationRecipients'));
        }

        return view('task_assignments.show', compact('task', 'publicationRecipients', 'canAct', 'current', 'myAssignee', 'layout', 'indexRoute', 'showRoute', 'createRoute', 'subTaskAssignees', 'canUploadDocuments', 'checklistProgress'));
    }

    public function updateDescription(Request $request, TaskAssignment $taskAssignment)
    {
        abort_unless($taskAssignment->canEditDescriptionBy($request->user()), 403);
        abort_unless($this->canViewTask($taskAssignment, $request->user()), 403);
        $data = $request->validate([
            'task_description' => ['nullable', 'string', 'max:20000'],
            'description_hash' => ['required', 'string', 'size:64'],
        ]);
        DB::transaction(function () use ($request, $taskAssignment, $data) {
            $task = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->canEditDescriptionBy($request->user()), 403);
            if (!hash_equals(hash('sha256', (string) $task->description), $data['description_hash'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['task_description' => 'Nội dung đã được người khác cập nhật. Hãy tải lại trang trước khi lưu.']);
            }
            $task->description = $data['task_description'] ?? null;
            if ($task->isDirty('description')) {
                $task->save();
                TaskStatusLog::log($task, $task->status, $request->user(), 'Đã chỉnh sửa nội dung công việc.');
            }
        });
        return back()->with('success', 'Đã lưu nội dung công việc.');
    }

    public function extendDeadline(Request $request, TaskAssignment $taskAssignment)
    {
        abort_unless($taskAssignment->isAssignedBy($request->user()), 403, 'Chỉ người giao việc được gia hạn.');
        abort_if(in_array($taskAssignment->status, [TaskAssignment::STATUS_COMPLETED, TaskAssignment::STATUS_DONE, TaskAssignment::STATUS_CANCELLED], true), 422, 'Không thể gia hạn công việc đã báo hoàn thành, đã hoàn thành hoặc đã hủy.');

        $data = $request->validate([
            'extended_due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'extension_reason' => ['required', 'string', 'max:1000'],
        ]);

        $newDueDate = Carbon::createFromFormat('!Y-m-d', $data['extended_due_date'])->endOfDay();
        $oldDueDate = $taskAssignment->due_date?->copy();
        if ($oldDueDate && $newDueDate->toDateString() <= $oldDueDate->toDateString()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'extended_due_date' => 'Hạn mới phải sau ngày hoàn thành hiện tại.',
            ]);
        }

        $task = DB::transaction(function () use ($request, $taskAssignment, $data, $newDueDate) {
            $task = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->isAssignedBy($request->user()), 403);
            abort_if(in_array($task->status, [TaskAssignment::STATUS_COMPLETED, TaskAssignment::STATUS_DONE, TaskAssignment::STATUS_CANCELLED], true), 422, 'Không thể gia hạn công việc đã báo hoàn thành, đã hoàn thành hoặc đã hủy.');
            $previous = $task->due_date?->copy();
            if ($previous && $newDueDate->toDateString() <= $previous->toDateString()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['extended_due_date' => 'Hạn mới phải sau ngày hoàn thành hiện tại.']);
            }
            $task->update(['due_date' => $newDueDate]);
            TaskStatusLog::log(
                $task,
                $task->status,
                $request->user(),
                'Gia hạn hoàn thành: '.($previous?->format('d/m/Y H:i') ?? 'Chưa đặt').' → '.$newDueDate->format('d/m/Y H:i').'. Lý do: '.trim($data['extension_reason'])
            );
            return $task;
        });

        $recipients = User::query()->whereIn('id', $task->assignees()->where('status', '!=', 'cancelled')->pluck('user_id'))->get();
        if ($recipients->isNotEmpty()) {
            \Illuminate\Support\Facades\Notification::send($recipients, new \App\Notifications\OperatingNotification(
                'Công việc được gia hạn',
                $task->title.' · Hạn mới: '.$task->due_date->format('d/m/Y H:i'),
                route('tasks.show', $task)
            ));
        }

        return back()->with('success', 'Đã gia hạn công việc đến '.$task->due_date->format('d/m/Y H:i').'.');
    }

    public function updateDebtProgress(Request $request, TaskAssignment $taskAssignment, int $item)
    {
        $data = $request->validate(['collected' => 'required|numeric|min:0|max:999999999999', 'note' => 'required|string|max:1000']);
        DB::transaction(function () use ($request, $taskAssignment, $item, $data) {
            $task = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->task_type === 'debt_collection' && isset($task->debt_items[$item]), 404);
            abort_if(in_array($task->status, ['done', 'cancelled', 'completed'], true), 422, 'Công việc đã kết thúc hoặc chờ xác nhận.');
            $items = $task->debt_items;
            abort_unless($task->isAssignedBy($request->user()) || ((int) $items[$item]['sale_id'] === (int) $request->user()->id && $task->assignees()->where('user_id', $request->user()->id)->exists()), 403);
            if ((float) $data['collected'] > (float) $items[$item]['target']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['collected' => 'Số tiền báo thu không được vượt mục tiêu.']);
            }
            $previous = $items[$item]['collected'];
            $items[$item]['collected'] = round((float) $data['collected'], 2);
            $items[$item]['updated_at'] = now()->toIso8601String();
            $task->update(['debt_items' => $items]);
            TaskStatusLog::log($task, $task->status, $request->user(), 'Báo cáo thu nợ '.$items[$item]['customer_name'].': '.$previous.' → '.$items[$item]['collected'].'đ. '.$data['note']);
        });
        return back()->with('success', 'Đã cập nhật tiến độ thu nợ.');
    }

    public function evaluateAssignee(Request $request, TaskAssignment $taskAssignment, TaskAssignee $assignee)
    {
        abort_unless($taskAssignment->isAssignedBy($request->user()), 403, 'Chỉ người giao công việc được đánh giá.');
        abort_unless((int) $assignee->task_id === (int) $taskAssignment->id, 404);
        $data = $request->validate(['evaluation_score' => ['required', 'integer', 'between:0,100']]);
        DB::transaction(function () use ($taskAssignment, $assignee, $request, $data) {
            $task = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->isAssignedBy($request->user()), 403);
            $record = TaskAssignee::whereKey($assignee->id)->where('task_id', $task->id)->lockForUpdate()->firstOrFail();
            $previous = $record->evaluation_score;
            $record->update(['evaluation_score' => $data['evaluation_score'], 'evaluated_by' => $request->user()->id, 'evaluated_at' => now()]);
            TaskStatusLog::log($task, $task->status, $request->user(), 'Đánh giá '.($record->user?->name ?? '#'.$record->user_id).': '.($previous === null ? 'Chưa chấm' : $previous.'/100').' → '.$data['evaluation_score'].'/100.');
        });
        return back()->with('success', 'Đã lưu đánh giá thành viên.');
    }

    public function deleteRecalledSubTask(Request $request, TaskAssignment $taskAssignment, TaskAssignment $child, \App\Services\SubTaskRecallService $service)
    {
        try {
            $count = $service->deleteRecalled($taskAssignment->id, $child->id, $request->user());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            if ($error->getStatusCode() !== 422) throw $error;
            return redirect()->route('tasks.show', $taskAssignment)->with('error', $error->getMessage());
        }
        return redirect()->route('tasks.show', $taskAssignment)->with('success', 'Đã xóa '.$count.' công việc con đã thu hồi.');
    }

    public function recallSubTaskForm(Request $request, TaskAssignment $taskAssignment, TaskAssignment $child, \App\Services\SubTaskRecallService $service)
    {
        abort_unless((int) $child->parent_id === (int) $taskAssignment->id, 404);
        abort_unless($service->canRecall($taskAssignment, $child, $request->user()), 403);
        $user = $request->user();
        $layout = \App\Support\TaskWorkspace::layout($request->user());
        return view('task_assignments.recall', compact('taskAssignment', 'child', 'layout'));
    }

    public function recallSubTask(Request $request, TaskAssignment $taskAssignment, TaskAssignment $child, \App\Services\SubTaskRecallService $service)
    {
        abort_unless((int) $child->parent_id === (int) $taskAssignment->id, 404);
        abort_unless($service->canRecall($taskAssignment, $child, $request->user()), 403);
        $data = $request->validate(['recall_reason'=>['required','string','max:1000']]);
        $count = $service->recall($taskAssignment->id,$child->id,$request->user(),trim($data['recall_reason']));
        return redirect()->route('tasks.show',$taskAssignment)->with('success','Đã thu hồi '.$count.' công việc con. Lịch sử và tài liệu đã gửi được giữ lại.');
    }

    public function storeSubTask(Request $request, TaskAssignment $taskAssignment)
    {
        abort_if($taskAssignment->awaitsPublication(), 422, 'Cần duyệt công bố công việc trước khi giao việc con.');
        abort_if(TaskMenuService::isReceiptOnlyShipper($request->user()),403);
        $user = $request->user();
        abort_unless($this->canViewTask($taskAssignment, $user) && (
            $user->hasRole('admin') || $taskAssignment->isAssignedBy($user) || (int) $taskAssignment->created_by === (int) $user->id
            || $taskAssignment->assignees()->where('user_id', $user->id)->exists()
        ), 403);
        $data = $request->validate([
            'assignee_ids' => ['required', 'array', 'min:1'],
            'assignee_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'accountable_user_id' => ['required','integer','exists:users,id'],
            'acceptance_due_at' => ['required','date','after:now'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        if (!in_array((int)$data['accountable_user_id'],array_map('intval',$data['assignee_ids']),true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['accountable_user_id'=>'Chủ trì phải là người nhận việc đã chọn.']);
        }
        if (Carbon::parse($data['acceptance_due_at'])->gt(Carbon::parse($data['due_date'])->endOfDay())) {
            throw \Illuminate\Validation\ValidationException::withMessages(['acceptance_due_at'=>'Hạn tiếp nhận phải trước hạn hoàn thành.']);
        }
        $allowedIds = $this->allowedAssigneesFor($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($data['assignee_ids'] as $id) {
            if (! in_array((int) $id, $allowedIds, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['assignee_ids' => 'Có người nhận bị ẩn hoặc bạn không được phép giao việc. Vui lòng tải lại danh sách.']);
            }
        }
        $child=DB::transaction(function () use ($taskAssignment, $user, $data) {
            $parent = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_if(in_array($parent->status, [TaskAssignment::STATUS_DONE, TaskAssignment::STATUS_CANCELLED], true), 422, 'Công việc đã hoàn thành hoặc bị hủy.');
            $child = TaskAssignment::create([
                'task_type' => $parent->task_type === 'checklist' ? 'checklist' : 'default',
                'work_kind'=>'execution','accountable_user_id'=>$data['accountable_user_id'],'acceptance_due_at'=>$data['acceptance_due_at'],
                'code' => TaskAssignment::generateCode(), 'title' => $data['title'],
                'description' => $data['description'] ?? null, 'priority' => $parent->priority,
                'parent_id' => $parent->id, 'due_date' => Carbon::createFromFormat('!Y-m-d', $data['due_date'])->endOfDay(),
                'created_by' => $user->id, 'status' => TaskAssignment::STATUS_PENDING,
            ]);
            foreach ($data['assignee_ids'] as $id) {
                TaskAssignee::create(['task_id' => $child->id, 'user_id' => (int) $id, 'status' => 'pending']);
            }
            return $child;
        });
        \Illuminate\Support\Facades\Notification::send(User::whereIn('id',$data['assignee_ids'])->get(),new \App\Notifications\OperatingNotification('Việc con mới cần tiếp nhận',$child->title,route('tasks.show',$child)));
        return redirect()->route('tasks.show', $taskAssignment)->with('success', 'Đã thêm công việc con và hạn hoàn thành.');
    }

    // ── Edit ──────────────────────────────────────────────────────────

    public function edit(TaskAssignment $taskAssignment)
    {
        $user = auth()->user();
        $task = $taskAssignment;

        // Only users with configured task assignment rights can edit
        abort_unless($task->canBeEditedBy($user), 403, 'Chỉ người giao việc được chỉnh sửa nội dung và khi công việc còn cho phép chỉnh sửa.');

        $isFrontRoles = $user && $user->isSalesFlowRole();
        $isFrontendRoute = false; // Edit always in admin

        $workflows = ApprovalWorkflow::where('is_active', true)
            ->where(function ($q) {
                $q->whereJsonContains('applies_to', ApprovalWorkflow::ACTIVITY_TASK_ASSIGNMENT)
                  ->orWhereNull('applies_to');
            })
            ->with('steps')
            ->get();

        $users = User::where('id', '!=', $user->id)->orderBy('name')->get(['id', 'name']);
        $allowedAssignees = $this->allowedAssigneesFor($user);
        $parentId = $task->parent_id;
        $parentTasks = TaskAssignment::query()
            ->where('status', '!=', TaskAssignment::STATUS_COMPLETED)
            ->where('status', '!=', TaskAssignment::STATUS_CANCELLED)
            ->where('created_by', auth()->id())
            ->where('id', '!=', $task->id)
            ->latest()
            ->limit(50)
            ->get(['id', 'code', 'title']);

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $indexRoute = 'task-assignments.index';
        $storeRoute = 'task-assignments.update';
        $formMethod = 'PUT';

        // Load current assignees for edit form
        $currentAssigneeIds = $task->awaitsPublication() ? ($task->publication_assignee_ids ?? []) : $task->assignees()->pluck('user_id')->all();

        return view('task_assignments.edit', compact(
            'task',
            'users',
            'workflows',
            'allowedAssignees',
            'parentId',
            'parentTasks',
            'layout',
            'indexRoute',
            'storeRoute',
            'formMethod',
            'currentAssigneeIds'
        ));
    }

    // ── Update ────────────────────────────────────────────────────────

    public function update(Request $request, TaskAssignment $taskAssignment)
    {
        $user = auth()->user();
        $task = $taskAssignment;

        // Only users with configured task assignment rights can update
        abort_unless($task->canBeEditedBy($user), 403, 'Chỉ người giao việc được chỉnh sửa nội dung và khi công việc còn cho phép chỉnh sửa.');

        $data = $request->validate([
            'accountable_user_id' => 'sometimes|required|integer|exists:users,id',
            'publication_approver_id' => 'sometimes|nullable|integer|exists:users,id|not_in:'.$user->id,
            'task_type' => 'nullable|in:default,checklist,debt_collection',
            'title'            => 'required|string|max:255',
            'description'      => 'nullable|string|max:20000',
            'priority'         => 'required|in:low,medium,high,urgent',
            'approval_flow_id' => 'nullable|exists:approval_flows,id',
            'parent_id'        => 'nullable|exists:task_assignments,id',
            'due_date'         => 'nullable|date_format:Y-m-d',
            'attachments.*'    => 'nullable|file|max:10240|mimes:jpg,jpeg,png,pdf,doc,docx,xlsx,zip',
            'assignee_ids'     => 'required|array|min:1',
            'assignee_ids.*'   => 'required|integer|distinct|exists:users,id',
        ]);

        if (($data['task_type'] ?? $task->task_type) === 'debt_collection' && $task->task_type !== 'debt_collection') {
            throw \Illuminate\Validation\ValidationException::withMessages(['task_type' => 'Hãy tạo công việc Thu nợ mới để khai báo khách hàng và mục tiêu thu.']);
        }

        if (!empty($data['due_date'])) {
            $data['due_date'] = Carbon::createFromFormat('!Y-m-d', $data['due_date'])->endOfDay()->format('Y-m-d H:i:s');
        }

        $accountableId = (int) ($data['accountable_user_id'] ?? $task->accountable_user_id);
        if ($task->work_kind && !in_array($accountableId, array_map('intval', $data['assignee_ids']), true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['accountable_user_id' => 'Người chủ trì phải thuộc danh sách người nhận việc đã chọn.']);
        }

        // Validate that chosen assignees are actually allowed for this user
        if (!empty($data['assignee_ids'])) {
            $allowed = $this->allowedAssigneesFor($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($data['assignee_ids'] as $aid) {
                if (!in_array((int) $aid, $allowed, true)) {
                    return back()->withInput()->withErrors(['assignee_ids' => 'Bạn không có quyền giao việc cho người dùng đã chọn.']);
                }
            }
        }

        // Handle new file uploads
        $paths = $task->attachments ? (is_array($task->attachments) ? $task->attachments : []) : [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $paths[] = \App\Support\TaskDocumentStorage::store($file, 'task_assignments/' . now()->format('Y/m'));
            }
        }

        try {
            DB::transaction(function () use ($data, $paths, $task, $user, $accountableId) {
                $task = TaskAssignment::whereKey($task->id)->lockForUpdate()->firstOrFail();
                abort_unless($task->canBeEditedBy($user), 403, 'Chỉ người giao việc được chỉnh sửa nội dung công việc.');
                // Update task
                $task->update([
                    'accountable_user_id' => $accountableId ?: null,
                    'task_type' => $data['task_type'] ?? $task->task_type,
                    'title'            => $data['title'],
                    'description'      => $data['description'] ?? null,
                    'priority'         => $data['priority'],
                    'approval_flow_id' => $data['approval_flow_id'] ?? $task->approval_flow_id,
                    'parent_id'        => $data['parent_id'] ?? null,
                    'due_date'         => $data['due_date'] ?? null,
                    'attachments'      => $paths ?: null,
                ]);

                if (array_key_exists('publication_approver_id', $data)) {
                    app(\App\Services\TaskPublicationService::class)->configureForEdit($task, $user, isset($data['publication_approver_id']) ? (int) $data['publication_approver_id'] : null, $data['assignee_ids']);
                    return;
                }

                if ($task->awaitsPublication()) {
                    $task->update(['publication_assignee_ids' => array_map('intval', $data['assignee_ids'])]);
                    TaskStatusLog::log($task, 'draft', $user, 'Đã chỉnh sửa bản gửi duyệt công bố.');
                    return;
                }

                // Update assignees
                $newAssigneeIds = $data['assignee_ids'] ?? [];
                $currentAssigneeIds = $task->assignees->pluck('user_id')->toArray();

                // Remove assignees that are no longer selected
                $toRemove = array_diff($currentAssigneeIds, $newAssigneeIds);
                if (!empty($toRemove)) {
                    TaskAssignee::where('task_id', $task->id)
                        ->whereIn('user_id', $toRemove)
                        ->delete();
                }

                // Add new assignees
                $toAdd = array_diff($newAssigneeIds, $currentAssigneeIds);
                foreach ($toAdd as $assigneeId) {
                    TaskAssignee::create([
                        'task_id' => $task->id,
                        'user_id' => $assigneeId,
                        'status'  => 'pending',
                    ]);
                }

                // Log the update
                TaskStatusLog::log(
                    $task,
                    $task->status,
                    $user,
                    'Da chinh sua cong viec'
                );
            });

            return redirect()->route('task-assignments.show', $task)
                ->with('success', 'Cong viec ' . $task->code . ' da duoc cap nhat.');
        } catch (\Exception $e) {
            return back()->with('error', 'Loi: ' . $e->getMessage());
        }
    }

    // ── Approve ───────────────────────────────────────────────────────

    public function approve(Request $request, TaskAssignment $taskAssignment)
    {
        $request->validate(['note' => 'nullable|string|max:1000']);

        try {
            $done = $this->approvalService->approveTaskStep(
                $taskAssignment,
                auth()->user(),
                $request->note
            );
            $taskAssignment->refresh();
            $msg = $done
                ? ($taskAssignment->status === TaskAssignment::STATUS_COMPLETED
                    ? 'Đã duyệt đủ các bước và công việc đang chờ xác nhận hoàn thành.'
                    : 'Đã duyệt đủ các bước. Công việc tiếp tục chờ các thành viên hoàn thành.')
                : 'Bước phê duyệt đã được chấp nhận và chuyển sang bước tiếp theo.';
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('task-assignments.show', $taskAssignment)->with('success', $msg);
    }

    // ── Reject ────────────────────────────────────────────────────────

    public function reject(Request $request, TaskAssignment $taskAssignment)
    {
        $request->validate(['reason' => 'required|string|max:1000']);

        try {
            $this->approvalService->rejectTaskStep(
                $taskAssignment,
                auth()->user(),
                $request->reason
            );
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('task-assignments.show', $taskAssignment)
            ->with('success', 'Da tu choi cong viec ' . $taskAssignment->code . '.');
    }

    // ── Cancel ────────────────────────────────────────────────────────

    public function cancel(TaskAssignment $taskAssignment)
    {
        $user = auth()->user();

        if ($taskAssignment->work_kind) {
            abort_unless($taskAssignment->isAssignedBy($user) || ($taskAssignment->awaitsPublication() && (int)$taskAssignment->created_by===(int)$user->id) || $user->hasRole('admin'),403);
        }

        if (!$taskAssignment->isAssignedBy($user) && !($taskAssignment->awaitsPublication() && (int)$taskAssignment->created_by === (int)$user->id) && !$user->hasRole('admin') && !$user->hasRole('manager') && !$user->hasRole('CEO')) {
            return back()->with('error', 'Ban khong co quyen huy cong viec nay.');
        }

        $taskAssignment->update(['status' => TaskAssignment::STATUS_CANCELLED]);

        return redirect()->route('task-assignments.index')
            ->with('success', 'Cong viec ' . $taskAssignment->code . ' da bi huy.');
    }

    // ── Assignee: update own status ───────────────────────────────────

    public function declineCoordination(Request $request, TaskAssignment $taskAssignment)
    {
        $data=$request->validate(['reason'=>'required|string|max:2000']);
        DB::transaction(function()use($request,$taskAssignment,$data){
            $task=TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->work_kind==='coordination' && (int)$task->accountable_user_id===(int)$request->user()->id,403);
            abort_unless($task->status==='pending',422,'Yêu cầu không còn chờ phản hồi.');
            $record=$task->assignees()->where('user_id',$request->user()->id)->firstOrFail();
            abort_if($record->accepted_at!==null,422,'Yêu cầu đã được tiếp nhận.');
            TaskStatusLog::log($task,'cancelled',$request->user(),'Từ chối yêu cầu phối hợp: '.$data['reason']);
            $task->update(['status'=>'cancelled','reject_reason'=>$data['reason']]);
            $task->assignees()->update(['status'=>'cancelled']);
        });
        $taskAssignment->assigner?->notify(new \App\Notifications\OperatingNotification('Yêu cầu phối hợp bị từ chối',$data['reason'],route('tasks.show',$taskAssignment)));
        return back()->with('success','Đã gửi phản hồi từ chối phối hợp kèm lý do.');
    }

    public function acceptTask(Request $request, TaskAssignment $taskAssignment)
    {
        DB::transaction(function () use ($request,$taskAssignment) {
            $task=TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            abort_if(in_array($task->status,['done','completed','cancelled','draft'],true),422,'Công việc chưa được giao, đã kết thúc hoặc đang chờ xác nhận.');
            $record=$task->assignees()->where('user_id',$request->user()->id)->lockForUpdate()->firstOrFail();
            abort_if($record->accepted_at!==null,422,'Bạn đã tiếp nhận công việc.');
            abort_if($record->status!=='pending',422,'Phần việc của bạn không ở trạng thái chờ tiếp nhận.');
            $record->update(['accepted_at'=>now()]);
            TaskStatusLog::log($task,$task->status,$request->user(),'Đã tiếp nhận công việc.');
        });
        return back()->with('success','Đã tiếp nhận. Bạn có thể bắt đầu thực hiện.');
    }

    public function assigneeUpdate(Request $request, TaskAssignment $taskAssignment)
    {
        abort_if(in_array($taskAssignment->status, ['done','cancelled'], true),422,'Công việc đã hoàn thành hoặc đã thu hồi / hủy.');
        $request->validate([
            'status' => 'required|in:in_progress,processing,rejected',
            'note'   => 'nullable|string|max:1000',
            'documents'=>'nullable|array|max:10',
            'documents.*'=>'file|mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,txt|max:20480',
        ]);

        $assigneeStatus = $request->status === 'in_progress'
            ? TaskAssignment::STATUS_PROCESSING
            : $request->status;

        $record = TaskAssignee::where('task_id', $taskAssignment->id)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        abort_if($taskAssignment->work_kind && !$record->accepted_at,422,'Vui lòng tiếp nhận công việc trước khi thực hiện.');
        abort_if($taskAssignment->work_kind && $assigneeStatus===TaskAssignment::STATUS_PROCESSING && $taskAssignment->approvalSteps()->where('status','pending')->exists(),422,'Công việc đang chờ duyệt giao, chưa thể bắt đầu.');
        $paths = [];
        try {
        DB::transaction(function () use ($request,$taskAssignment,$record,$assigneeStatus,&$paths) {
        $record->update([
            'started_at' => $assigneeStatus === TaskAssignment::STATUS_PROCESSING ? ($record->started_at ?? now()) : $record->started_at,
            'status'       => $assigneeStatus,
            'note'         => $request->note,
            'completed_at' => $assigneeStatus === 'completed' ? now() : null,
        ]);

        if ($assigneeStatus === TaskAssignment::STATUS_PROCESSING
            && in_array($taskAssignment->status, [TaskAssignment::STATUS_PENDING, TaskAssignment::STATUS_REJECTED], true)) {
            $taskAssignment->update([
                'status' => TaskAssignment::STATUS_PROCESSING,
                'rejected_reason' => null,
            ]);
        }

        $activity = TaskStatusLog::log(
            $taskAssignment,
            $taskAssignment->status,
            auth()->user(),
            $assigneeStatus === TaskAssignment::STATUS_PROCESSING ? 'Đã nhận việc'.($request->note ? ': '.$request->note : '') : 'Không thể thực hiện: '.($request->note ?: 'Không có ghi chú')
        );

        // If ALL assignees are done, mark overall task completed
        if ($assigneeStatus === 'completed') {
            $allDone = TaskAssignee::where('task_id', $taskAssignment->id)
                ->whereNotIn('status', ['completed', 'rejected'])
                ->doesntExist();

            if ($allDone && $taskAssignment->approvalSteps->where('status', 'pending')->isEmpty()) {
                $taskAssignment->update([
                    'status'       => TaskAssignment::STATUS_COMPLETED,
                    'completed_at' => now(),
                ]);
            }
        }

        foreach ($request->file('documents',[]) as $file) {
            $path=\App\Support\TaskDocumentStorage::store($file, 'task-documents/'.$taskAssignment->id);
            $paths[]=$path;
            TaskCompletionImage::create(['task_id'=>$taskAssignment->id,'image_path'=>$path,'original_filename'=>$file->getClientOriginalName(),'sort_order'=>0,'uploaded_by'=>$request->user()->id,'explanation'=>$request->note,'status_log_id'=>$activity->id]);
        }
        });
        } catch (Throwable $e) {
            foreach ($paths as $path) Storage::disk('public')->delete($path);
            throw $e;
        }
        return redirect()->route('task-assignments.show', $taskAssignment)
            ->with('success', 'Đã cập nhật trạng thái, nội dung và tài liệu của bạn.');
    }

    // ── Complete Task with Content and Images ─────────────────────────

    public function uploadDocuments(Request $request, TaskAssignment $taskAssignment)
    {
        $user = $request->user();
        abort_unless($this->canViewTask($taskAssignment, $user), 403, 'Bạn không có quyền bổ sung tài liệu cho công việc này.');
        $data = $request->validate([
            'explanation'=>'required|string|max:2000',
            'documents'=>'required|array|min:1|max:10',
            'documents.*'=>'required|file|mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,txt|max:20480',
        ]);
        $paths = [];
        try {
            DB::transaction(function () use ($request,$taskAssignment,$user,$data,&$paths) {
                $task = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
                $activity = TaskStatusLog::log($task,$task->status,$user,'Upload tài liệu: '.$data['explanation']);
                foreach ($request->file('documents') as $file) {
                    $path = \App\Support\TaskDocumentStorage::store($file, 'task-documents/'.$task->id);
                    $paths[] = $path;
                    TaskCompletionImage::create(['task_id'=>$task->id,'image_path'=>$path,
                        'original_filename'=>$file->getClientOriginalName(),'sort_order'=>0,'uploaded_by'=>$user->id,'explanation'=>$data['explanation'],'status_log_id'=>$activity->id]);
                }
            });
        } catch (Throwable $e) {
            foreach ($paths as $path) Storage::disk('public')->delete($path);
            throw $e;
        }
        return redirect()->route('tasks.show',$taskAssignment)->with('success','Đã upload tài liệu và lưu diễn giải vào lịch sử công việc.');
    }

    public function withdrawDocument(Request $request, TaskAssignment $taskAssignment, TaskCompletionImage $document)
    {
        $user = $request->user();
        abort_unless($this->canViewTask($taskAssignment, $user), 403);
        abort_unless((int) $document->task_id === (int) $taskAssignment->id, 404);
        abort_unless((int) $document->uploaded_by === (int) $user->id, 403,
            'Bạn chỉ có thể thu hồi chứng từ do chính mình tải lên.');

        DB::transaction(function () use ($taskAssignment, $document, $user) {
            $task = TaskAssignment::whereKey($taskAssignment->id)->lockForUpdate()->firstOrFail();
            $file = TaskCompletionImage::whereKey($document->id)->lockForUpdate()->firstOrFail();
            TaskStatusLog::log($task, $task->status, $user,
                'Thu hồi chứng từ: '.($file->original_filename ?: basename($file->image_path)));
            $path = $file->image_path;
            $file->delete();
            DB::afterCommit(fn () => Storage::disk('public')->delete($path));
        });

        return back()->with('success', 'Đã thu hồi chứng từ. Lịch sử thu hồi được lưu trong công việc.');
    }

    public function completeForm(TaskAssignment $taskAssignment)
    {
        $user = auth()->user();
        abort_unless($this->canViewTask($taskAssignment, $user), 403);
        $isFrontRoles = $user && $user->isSalesFlowRole();
        $isWarehouse = $user && $user->hasRole('warehouse');

        $canComplete = $taskAssignment->assignees()
            ->where('user_id', $user->id)
            ->exists();

        if (!$canComplete && !$user->hasRole('admin')) {
            return back()->with('error', 'Ban khong co quyen hoan thanh cong viec nay.');
        }

        if (!$user->hasRole('admin') && $taskAssignment->assignees()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->exists()) {
            return back()->with('success', 'Phần việc của bạn đã hoàn thành và đang chờ các thành viên còn lại.');
        }

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $showRoute = $isFrontRoles ? 'tasks.show' : 'task-assignments.show';
        $submitRoute = $isFrontRoles ? 'tasks.complete' : 'task-assignments.complete-with-content';

        return view('task_assignments.complete', [
            'task' => $taskAssignment->load(['creator:id,name', 'assigner:id,name,job_title', 'assignees.user:id,name','statusLogs.changedBy:id,name','subTasks.creator:id,name', 'subTasks.assigner:id,name,job_title','subTasks.assignees.user:id,name','subTasks.statusLogs.changedBy:id,name']),
            'layout' => $layout,
            'showRoute' => $showRoute,
            'submitRoute' => $submitRoute,
        ]);
    }

    public function completeWithContent(Request $request, TaskAssignment $taskAssignment)
    {
        $user = auth()->user();

        // Check if user can complete this task
        $canComplete = $taskAssignment->assignees()
            ->where('user_id', $user->id)
            ->exists();

        if (!$canComplete && !$user->hasRole('admin')) {
            return back()->with('error', 'Ban khong co quyen hoan thanh cong viec nay.');
        }

        if (!$user->hasRole('admin') && $taskAssignment->assignees()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->exists()) {
            return back()->with('error', 'Phần việc của bạn đã được ghi nhận hoàn thành.');
        }

        if ($taskAssignment->status === TaskAssignment::STATUS_DONE || $taskAssignment->status === TaskAssignment::STATUS_CANCELLED) {
            return back()->with('error', 'Công việc đã kết thúc, không thể gửi hoàn thành lại.');
        }

        if ($taskAssignment->work_kind) {
            $receipt=$taskAssignment->assignees()->where('user_id',$user->id)->first();
            abort_unless($receipt?->accepted_at && $receipt?->started_at,422,'Vui lòng tiếp nhận và bắt đầu thực hiện trước khi gửi kết quả.');
        }

        $request->validate([
            'completion_content' => 'required|string|min:10|max:5000',
            'completion_notes'   => 'required|string|min:5|max:2000',
            'images'             => 'required|array|min:1',
            'images.*'           => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
        ]);

        try {
            DB::transaction(function () use ($request, $taskAssignment, $user) {
                $assignee = TaskAssignee::where('task_id', $taskAssignment->id)
                    ->where('user_id', $user->id)
                    ->first();

                if ($assignee) {
                    $assignee->update([
                        'status' => 'completed',
                        'note' => $request->completion_content."\n\n".$request->completion_notes,
                        'completed_at' => now(),
                    ]);
                }

                $allDone = $taskAssignment->assignees()
                    ->where('status', '!=', 'completed')
                    ->doesntExist();
                $allApproved = $taskAssignment->approvalSteps()
                    ->where('status', 'pending')
                    ->doesntExist();
                $readyForVerification = $allDone && $allApproved;

                $taskAssignment->update([
                    'status' => $readyForVerification ? TaskAssignment::STATUS_COMPLETED : TaskAssignment::STATUS_PROCESSING,
                    'completion_content' => $request->completion_content,
                    'completion_notes' => $request->completion_notes,
                    'completed_at' => $readyForVerification ? now() : null,
                    'rejected_reason' => null,
                ]);

                // Log status change
                $activity = TaskStatusLog::log(
                    $taskAssignment,
                    $taskAssignment->status,
                    $user,
                    'Gửi hoàn thành công việc'
                );

                // Handle image uploads
                if ($request->hasFile('images')) {
                    foreach ($request->file('images') as $index => $image) {
                        $path = \App\Support\TaskDocumentStorage::store($image,
                            'task-completions/' . $taskAssignment->id . '/' . now()->format('Y/m/d')
                        );

                        TaskCompletionImage::create([
                            'task_id'           => $taskAssignment->id,
                            'image_path'        => $path,
                            'original_filename' => $image->getClientOriginalName(),
                            'uploaded_by' => $user->id,
                            'status_log_id' => $activity->id,
                            'explanation' => $request->completion_content,
                            'sort_order'        => $index,
                        ]);
                    }
                }

            });

            // Send notification to task creator
            // You can integrate Laravel notifications here
            // TaskCompletedNotification::dispatch($taskAssignment, $user);

            $showRoute = $user->isSalesFlowRole() ? 'tasks.show' : 'task-assignments.show';

            $taskAssignment->refresh();
            $message = $taskAssignment->status === TaskAssignment::STATUS_COMPLETED
                ? 'Đã gửi hoàn thành. Công việc đang chờ người giao xác nhận.'
                : 'Đã ghi nhận phần việc của bạn. Công việc tiếp tục chờ các thành viên còn lại.';

            return redirect()->route($showRoute, $taskAssignment)->with('success', $message);
        } catch (\Exception $e) {
            return back()->with('error', 'Loi: ' . $e->getMessage());
        }
    }

    // ── Verify/Approve Task Completion ────────────────────────────────

    public function verifyCompletion(Request $request, TaskAssignment $taskAssignment)
    {
        $user = auth()->user();

        if (!$taskAssignment->canBeVerified()) {
            return back()->with('error', 'Cong viec khong o trang thai cho xac nhan.');
        }

        if (!$this->canVerifyTask($taskAssignment, $user)) {
            return back()->with('error', 'Ban khong co quyen xac nhan cong viec nay.');
        }

        $request->validate([
            'verification_notes' => 'nullable|string|max:2000',
        ]);

        try {
            DB::transaction(function () use ($request, $taskAssignment, $user) {
                $taskAssignment->update([
                    'status'                  => TaskAssignment::STATUS_DONE,
                    'completion_verified_at'  => now(),
                    'completion_verified_by'  => $user->id,
                ]);

                TaskStatusLog::log(
                    $taskAssignment,
                    TaskAssignment::STATUS_DONE,
                    $user,
                    $request->verification_notes ?? 'Xác nhận hoàn thành'
                );
            });

            return redirect()->route('task-assignments.show', $taskAssignment)
                ->with('success', 'Cong viec da duoc xac nhan hoan thanh.');
        } catch (\Exception $e) {
            return back()->with('error', 'Loi: ' . $e->getMessage());
        }
    }

    public function verifyForm(TaskAssignment $taskAssignment)
    {
        $user = auth()->user();
        abort_unless($this->canVerifyTask($taskAssignment, $user), 403);

        if (!$taskAssignment->canBeVerified()) {
            return redirect()->route('task-assignments.show', $taskAssignment)
                ->with('error', 'Công việc không ở trạng thái chờ xác nhận hoàn thành.');
        }

        $task = $taskAssignment->load([
            'creator:id,name', 'assigner:id,name,job_title',
            'assignees.user:id,name',
            'completionImages',
            'statusLogs.changedBy:id,name',
        ]);

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());

        return view('task_assignments.verify', compact('task', 'layout'));
    }

    // ── Reject Task Completion ────────────────────────────────────────

    public function rejectCompletion(Request $request, TaskAssignment $taskAssignment)
    {
        $user = auth()->user();

        if (!$taskAssignment->canBeRejected()) {
            return back()->with('error', 'Cong viec khong o trang thai cho tu choi.');
        }

        if (!$this->canVerifyTask($taskAssignment, $user)) {
            return back()->with('error', 'Ban khong co quyen tu choi cong viec nay.');
        }

        $request->validate([
            'rejected_reason' => 'required|string|min:10|max:2000',
        ]);

        try {
            DB::transaction(function () use ($request, $taskAssignment, $user) {
                $taskAssignment->update([
                    'status'           => TaskAssignment::STATUS_REJECTED,
                    'rejected_reason'  => $request->rejected_reason,
                    'completed_at' => null,
                    'completion_verified_at' => null,
                    'completion_verified_by' => null,
                ]);

                TaskStatusLog::log(
                    $taskAssignment,
                    TaskAssignment::STATUS_REJECTED,
                    $user,
                    $request->rejected_reason
                );

                // Reset assignee status to allow retry
                TaskAssignee::where('task_id', $taskAssignment->id)
                    ->update(['status' => 'pending', 'completed_at' => null]);
            });

            return redirect()->route('task-assignments.show', $taskAssignment)
                ->with('success', 'Cong viec da duoc yeu cau lam lai.');
        } catch (\Exception $e) {
            return back()->with('error', 'Loi: ' . $e->getMessage());
        }
    }

    // ── Assigned To Me ────────────────────────────────────────────────

    public function assignedToMe(Request $request)
    {
        $user = auth()->user();
        $isFrontRoles = $user && $user->isSalesFlowRole();
        $isWarehouse = $user && $user->hasRole('warehouse');
        $isFrontendRoute = $request->routeIs('my-tasks');

        $tasks = TaskAssignment::whereHas('assignees', fn($q) => $q->where('user_id', $user->id))
            ->when($request->filled('search'), function ($query) use ($request) {
                $keyword = trim((string) $request->search);
                $query->where(fn ($item) => $item->where('title', 'like', "%{$keyword}%")->orWhere('code', 'like', "%{$keyword}%"));
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->status))
            ->when($request->filled('priority'), fn ($query) => $query->where('priority', $request->priority))
            ->with(['creator:id,name', 'assigner:id,name,job_title', 'assignees.user:id,name', 'completionImages', 'statusLogs'])
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $filterRoute = $isFrontendRoute
            ? 'my-tasks'
            : ($isWarehouse ? 'tasks.my-tasks' : 'task-assignments.assigned-to-me');

        return view('task_assignments.assigned-to-me', compact('tasks', 'layout', 'filterRoute'));
    }

    // ── Assigned By Me ────────────────────────────────────────────────

    public function assignedByMe(Request $request)
    {
        $user = auth()->user();
        $isFrontRoles = $user && $user->isSalesFlowRole();

        $tasks = TaskAssignment::assignedBy($user->id)
            ->with(['assignees.user:id,name', 'completionImages', 'statusLogs'])
            ->latest()
            ->paginate(20);

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $filterRoute = 'tasks.assigned';
        $createRoute = $isFrontRoles ? 'tasks.create' : 'task-assignments.create';

        return view('task_assignments.assigned-by-me', compact('tasks', 'layout', 'filterRoute', 'createRoute'));
    }

    // ── In Progress ───────────────────────────────────────────────────

    public function inProgress(Request $request)
    {
        $user = auth()->user();
        $isFrontRoles = $user && $user->isSalesFlowRole();
        $isWarehouse = $user && $user->hasRole('warehouse');

        $tasks = TaskAssignment::whereHas('assignees', fn($q) => $q->where('user_id', $user->id))
            ->whereIn('status', ['in_progress', TaskAssignment::STATUS_PROCESSING])
            ->with(['creator:id,name', 'assigner:id,name,job_title', 'statusLogs'])
            ->latest()
            ->paginate(20);

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $detailRoute = $isFrontRoles ? 'tasks.show' : 'task-assignments.show';

        return view('task_assignments.in-progress', compact('tasks', 'layout', 'detailRoute'));
    }

    // ── Awaiting Verification ────────────────────────────────────────

    public function awaitingVerification(Request $request)
    {
        $user = auth()->user();
        $isFrontRoles = $user && $user->isSalesFlowRole();

        $tasks = TaskAssignment::where('status', TaskAssignment::STATUS_COMPLETED)
            ->where(fn($q) => $q->assignedBy($user->id)->orWhere('completion_verified_by', $user->id))
            ->with(['assignees.user:id,name', 'completionImages', 'statusLogs'])
            ->latest()
            ->paginate(20);

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $detailRoute = $isFrontRoles ? 'tasks.show' : 'task-assignments.show';

        return view('task_assignments.awaiting-verification', compact('tasks', 'layout', 'detailRoute'));
    }

    // ── Verify List ───────────────────────────────────────────────────

    public function verifyList(Request $request)
    {
        $user = auth()->user();

        $tasks = TaskAssignment::where('status', TaskAssignment::STATUS_COMPLETED)
            ->when(!($user->hasRole('admin') || $user->hasRole('CEO') || $user->hasRole('manager')), fn ($query) => $query->assignedBy($user->id))
            ->with(['creator:id,name', 'assigner:id,name,job_title', 'assignees.user:id,name', 'completionImages', 'statusLogs'])
            ->latest()
            ->paginate(20);

        return view('task_assignments.verify-list', compact('tasks'));
    }

    // ── History ───────────────────────────────────────────────────────

    public function history(Request $request)
    {
        $user = auth()->user();
        $isFrontRoles = $user && $user->isSalesFlowRole();

        $tasks = TaskAssignment::whereHas('assignees', fn($q) => $q->where('user_id', $user->id))
            ->whereIn('status', [TaskAssignment::STATUS_DONE, TaskAssignment::STATUS_REJECTED, TaskAssignment::STATUS_CANCELLED])
            ->with(['creator:id,name', 'assigner:id,name,job_title', 'statusLogs', 'completionImages'])
            ->latest()
            ->paginate(20);

        $layout = \App\Support\TaskWorkspace::layout(auth()->user());
        $detailRoute = $isFrontRoles ? 'tasks.show' : 'task-assignments.show';

        return view('task_assignments.history', compact('tasks', 'layout', 'detailRoute'));
    }

    private function allowedAssigneesFor(User $user)
    {
        $delegated = TaskDelegateConfig::allowedAssignees($user);
        if ($user->isAdmin()) {
            return $delegated;
        }
        $hiddenIds = User::hiddenTaskAssigneeIds();
        return $delegated->reject(fn ($assignee) => in_array((int) $assignee->id, $hiddenIds, true))->values();
    }

    private function canViewTask(TaskAssignment $task, User $user): bool
    {
        if ($task->awaitsPublication()) {
            return $user->isAdmin() || (int) $task->created_by === (int) $user->id || (int) $task->publication_approver_id === (int) $user->id;
        }
        if ((int) $task->publication_approver_id === (int) $user->id) return true;
        if ($task->work_kind && !$user->hasRole('admin')) {
            return (int)$task->created_by===(int)$user->id
                || $task->assignees()->where('user_id',$user->id)->exists()
                || ($task->parent_id && $task->parent()->where('created_by',$user->id)->exists())
                || $task->subTasks()->where('created_by',$user->id)->exists()
                || $task->approvalSteps()->whereHas('step',fn($q)=>$q->whereIn('role_slug',$user->roles->pluck('name')))->exists();
        }

        if ($user->hasRole('admin') || $user->hasRole('CEO') || $user->hasRole('manager')) {
            return true;
        }

        return (int) $task->created_by === (int) $user->id
            || ($task->parent_id && $task->parent()->where(function ($parent) use ($user) {
                $parent->where('created_by', $user->id)->orWhereHas('assignees', fn ($assignees) => $assignees->where('user_id', $user->id));
            })->exists())
            || $task->subTasks()->where('created_by', $user->id)->exists()
            || $task->assignees()->where('user_id', $user->id)->exists()
            || $task->approvalSteps()->where('approved_by', $user->id)->exists()
            || $task->approvalSteps()->whereHas('step', fn ($query) => $query->whereIn('role_slug', $user->roles->pluck('name')))->exists();
    }

    private function canVerifyTask(TaskAssignment $task, User $user): bool
    {
        if ($task->work_kind) return $task->isAssignedBy($user) || $user->hasRole('admin');

        return (int) $task->created_by === (int) $user->id
            || $user->hasRole('admin')
            || $user->hasRole('CEO')
            || $user->hasRole('manager');
    }
}
