<?php

namespace Tests\Feature;

use App\Http\Controllers\ApprovalWorkflowController;
use App\Http\Controllers\AssignedOrderController;
use App\Models\ApprovalWorkflow;
use App\Models\Order;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\OrderAutoApprovalService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\TestCase;

class AssignedOrderTest extends TestCase
{
    private $app;

    private string $schema;

    protected function setUp(): void
    {
        $this->app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        Notification::fake();
        $this->schema = 'test_order_flow_'.bin2hex(random_bytes(6));
        DB::statement("CREATE DATABASE `$this->schema`");
        config(['database.connections.workflow_test' => array_replace(config('database.connections.mysql'), ['database' => $this->schema, 'url' => null])]);
        DB::setDefaultConnection('workflow_test');
        foreach ([
            'approval_flows' => 'code varchar(100), name varchar(100), applies_to json, is_active boolean',
            'approval_steps' => 'approval_flow_id int, step_order int, role_slug varchar(100), assigned_user_id int, approval_level int, any_approver boolean default 0, parallel boolean default 0, can_skip boolean default 0, retired_at datetime, unique(approval_flow_id, step_order)',
            'approval_orders' => 'order_id int, order_adjustment_id int null, approval_step_id int, status varchar(40), approved_by int, approved_at datetime, note text',
            'users' => 'name varchar(100)', 'roles' => 'name varchar(100)', 'role_user' => 'user_id int, role_id int',
            'orders' => 'user_id int, delivery_status varchar(40), delivered_at datetime, status varchar(80), is_return_order boolean default 0',
            'order_histories' => 'order_id int, action varchar(80)',
            'order_items' => 'order_id int, product_variant_id int, price int, quantity int',
            'order_auto_approval_rules' => 'user_id int, order_type varchar(50), enabled boolean, require_min_price boolean',
            'accounting_reconciliations' => 'order_id int, status varchar(50)',
        ] as $table => $columns) {
            DB::statement("CREATE TABLE $table (id int auto_increment primary key, created_at datetime, updated_at datetime, $columns)");
        }
        DB::table('roles')->insert(['name' => 'manager']);
        foreach (range(1, 8) as $i) {
            DB::table('users')->insert(['name' => "User $i"]);
            DB::table('role_user')->insert(['user_id' => $i, 'role_id' => 1]);
        }
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('mysql');
        DB::statement("DROP DATABASE IF EXISTS `$this->schema`");
        $this->app->flush();
        restore_error_handler();
        restore_exception_handler();
    }

    private function configure(string $mode, array $users): void
    {
        $controller = new ApprovalWorkflowController;
        $request = Request::create('/', 'POST', ['name' => 'Test', 'code' => 'test', 'is_active' => 1,
            'applies_to' => ['order_create'], 'mode' => $mode, 'assignees' => $users]);
        $existing = ApprovalWorkflow::first();
        $existing ? $controller->update($request, $existing) : $controller->store($request);
    }

    private function levels(string $rule): void
    {
        (new ApprovalWorkflowController)->store(Request::create('/', 'POST', [
            'name' => 'Mixed', 'code' => 'mixed', 'is_active' => 1, 'applies_to' => ['order_create'], 'mode' => 'levels',
            'levels' => [
                ['rule' => 'all', 'users' => [1]],
                ['rule' => $rule, 'users' => [2, 3]],
                ['rule' => 'all', 'users' => [4, 5]],
            ],
        ]));
    }

    public function test_mixed_levels_require_all_peers_before_next_group(): void
    {
        Model::withoutEvents(function () {
            $this->levels('all');
            $order = $this->submit();
            $service = app(ApprovalService::class);
            self::assertSame(1, $this->inbox(1));
            self::assertSame(0, $this->inbox(3));
            self::assertFalse($service->canApproveCurrentStep($order, User::find(2)));
            $service->approve($order, User::find(1));
            self::assertSame(1, $this->inbox(2));
            self::assertSame(1, $this->inbox(3));
            $service->approve($order, User::find(3));
            self::assertSame(0, $this->inbox(4));
            self::assertFalse($service->canApproveCurrentStep($order, User::find(5)));
            $service->approve($order, User::find(2));
            self::assertSame(1, $this->inbox(4));
            self::assertSame(1, $this->inbox(5));
            $service->approve($order, User::find(5));
            self::assertSame('pending', $order->status);
            $service->approve($order, User::find(4));
            self::assertSame('approved', $order->status);
        });
    }

    public function test_automatic_any_skips_only_peers_of_current_level(): void
    {
        Model::withoutEvents(function () {
            $this->levels('any');
            DB::table('order_auto_approval_rules')->insert(['user_id' => 3, 'order_type' => 'new_order', 'enabled' => 1, 'require_min_price' => 0]);
            $order = $this->submit();
            $service = app(ApprovalService::class);
            self::assertSame(5, $order->approvals()->where('status', 'pending')->count());
            $service->approve($order, User::find(1));
            self::assertSame(1, app(OrderAutoApprovalService::class)->processOrder($order));
            self::assertSame(0, $this->inbox(2));
            self::assertSame(1, $order->approvals()->where('status', 'skipped')->whereNull('approved_by')->count());
            self::assertSame(2, $order->approvals()->where('status', 'pending')->count());
            self::assertFalse($service->canApproveCurrentStep($order, User::find(2)));
            self::assertSame(1, $this->inbox(4));
            $service->reject($order, User::find(5));
            self::assertSame('rejected', $order->status);
            self::assertSame(0, $this->inbox(4));
        });
    }

    private function submit(): Order
    {
        $order = Order::findOrFail(DB::table('orders')->insertGetId(['status' => 'draft', 'user_id' => 8]));
        DB::table('order_items')->insert(['order_id' => $order->id, 'quantity' => 1, 'price' => 100]);
        app(ApprovalService::class)->initOrderApproval($order);

        return $order->refresh();
    }

    private function inbox(int $id): int
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => User::findOrFail($id));

        return (new AssignedOrderController)->index($request)->getData()['orders']->total();
    }

    public function test_parallel_rejection_closes_every_pending_step(): void
    {
        Model::withoutEvents(function () {
            $this->configure('parallel', [1, 2]);
            $order = $this->submit();
            $service = app(ApprovalService::class);
            $service->reject($order, User::findOrFail(2));
            self::assertSame('rejected', $order->status);
            self::assertSame(0, $this->inbox(1));
            self::assertSame(0, $order->approvals()->where('status', 'pending')->count());
            self::assertFalse($service->canApproveCurrentStep($order, User::findOrFail(1)));
        });
    }

    public function test_legacy_role_and_duplicate_user_validation(): void
    {
        Model::withoutEvents(function () {
            (new ApprovalWorkflowController)->store(Request::create('/', 'POST', [
                'name' => 'Test', 'code' => 'test', 'is_active' => 1, 'applies_to' => ['order_create'],
                'mode' => 'roles', 'steps' => [['role_slug' => 'manager']],
            ]));
            $order = $this->submit();
            self::assertSame('pending_manager_approval', $order->status);
            $service = app(ApprovalService::class);
            $service->approve($order, User::findOrFail(2));
            self::assertSame('approved', $order->status);
            $this->expectException(\Illuminate\Validation\ValidationException::class);
            $this->configure('sequential', [1, 1]);
        });
    }

    public function test_adjustment_and_delivery_cannot_put_an_order_back_in_the_approval_queue(): void
    {
        Model::withoutEvents(function () {
            $this->configure('sequential', [2]);
            $order = $this->submit();
            $service = app(ApprovalService::class);
            $actor = User::findOrFail(2);
            self::assertTrue($service->canApproveCurrentStep($order, $actor));
            foreach (['status' => 'delivering', 'delivery_status' => 'shipping', 'delivered_at' => now()] as $field => $value) {
                $order->forceFill([$field => $value])->save();
                self::assertFalse($service->canApproveCurrentStep($order, $actor));
                self::assertSame(0, $this->inbox(2));
                $order->forceFill([$field => $field === 'status' ? 'pending' : null])->save();
            }
            DB::table('order_histories')->insert(['order_id' => $order->id, 'action' => 'warehouse_transfer_received']);
            self::assertFalse($service->canApproveCurrentStep($order, $actor));
            self::assertSame(0, $this->inbox(2));
            DB::table('order_histories')->where('order_id', $order->id)->delete();
            DB::table('approval_orders')->where('order_id', $order->id)->update(['order_adjustment_id' => 5]);
            self::assertSame(0, $order->approvals()->count());
            self::assertFalse($service->canApproveCurrentStep($order, $actor));
            self::assertSame(0, $this->inbox(2));
        });
    }

    public function test_sequence_and_parallel_isolation(): void
    {
        Model::withoutEvents(function () {
            $service = app(ApprovalService::class);
            $this->configure('sequential', [2, 1]);
            $first = $this->submit();
            self::assertSame(0, $this->inbox(1));
            self::assertSame(1, $this->inbox(2));
            self::assertFalse($service->canApproveCurrentStep($first, User::find(1)));
            $this->configure('parallel', [1, 2]);
            $second = $this->submit();
            self::assertSame(1, $this->inbox(1));
            self::assertSame(2, $this->inbox(2));
            self::assertFalse($service->canApproveCurrentStep($second, User::find(3)));
            $service->approve($second, User::find(2));
            self::assertSame('pending', $second->status);
            self::assertFalse($service->canApproveCurrentStep($second, User::find(2)));
            $service->approve($second, User::find(1));
            self::assertSame('approved', $second->status);
            $service->approve($first, User::find(2));
            self::assertSame(1, $this->inbox(1));
            $service->reject($first, User::find(1));
            self::assertSame('rejected', $first->status);
            self::assertSame(0, $this->inbox(1));
        });
    }

    public function test_automatic_rules_match_only_assigned_users(): void
    {
        Model::withoutEvents(function () {
            foreach (range(2, 8) as $id) {
                DB::table('order_auto_approval_rules')->insert(['user_id' => $id, 'order_type' => 'new_order', 'enabled' => 1, 'require_min_price' => 0]);
            }
            $this->configure('parallel', [1, 2]);
            $order = $this->submit();
            self::assertSame([2], $order->approvals()->where('status', 'approved')->pluck('approved_by')->all());
            self::assertSame(1, $this->inbox(1));
            $this->configure('sequential', range(1, 7));
            $next = $this->submit();
            self::assertSame(7, $next->approvals()->where('status', 'pending')->count());
            app(ApprovalService::class)->approve($next, User::find(1));
            self::assertSame(6, app(OrderAutoApprovalService::class)->processOrder($next));
            self::assertSame('approved', $next->refresh()->status);
        });
    }
}
