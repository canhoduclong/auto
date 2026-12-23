<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\ShipperApiController;
use App\Http\Middleware\AuthenticateMobileApiToken;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MobileDeliveryStateTest extends TestCase
{
    private $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT, shipper_id INTEGER, delivered_at TEXT)');
        DB::statement('CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER)');
        DB::statement('CREATE TABLE accounting_reconciliations (id INTEGER PRIMARY KEY, order_id INTEGER, status TEXT)');
        DB::table('orders')->insert(['id'=>5, 'shipper_id'=>7, 'status'=>'delivering']);
    }

    protected function tearDown(): void
    {
        $this->app->flush();
        restore_error_handler();
        restore_exception_handler();
        parent::tearDown();
    }

    private function request(int $id): Request
    {
        $user = new User;
        $user->id = $id;
        $user->setRelation('roles', collect([(object)['name'=>'shipper']]));
        $request = Request::create('/api/mobile/shipper/orders/5/delivery-state');
        $request->setUserResolver(fn () => $user);
        return $request;
    }

    public function test_status_is_read_from_committed_order_and_repeat_does_not_write_again(): void
    {
        $stale = Order::findOrFail(5);
        DB::table('orders')->update(['status'=>'completed', 'delivered_at'=>now()]);
        $api = new ShipperApiController;
        $response = $api->deliveryState($this->request(7), $stale);
        self::assertSame('completed', $response->getData(true)['data']['status']);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(409, $api->completeDelivery($this->request(7), $stale)->status());
        self::assertSame('completed', $stale->fresh()->status);
    }

    public function test_other_shipper_cannot_read_delivery_state(): void
    {
        try {
            (new ShipperApiController)->deliveryState($this->request(8), Order::findOrFail(5));
            self::fail('Expected access denied');
        } catch (HttpException $error) {
            self::assertSame(403, $error->getStatusCode());
        }
    }

    public function test_same_ip_does_not_share_account_or_recheck_quota(): void
    {
        $limiter = app(ThrottleRequests::class);
        $pass = fn () => response()->json(['ok'=>true]);
        $one = $this->request(7);
        $two = $this->request(8);
        self::assertSame($one->ip(), $two->ip());
        self::assertSame(200, $limiter->handle($one, $pass, 1, 1)->status());
        self::assertSame(200, $limiter->handle($two, $pass, 1, 1)->status());
        self::assertSame(200, $limiter->handle($one, $pass, 1, 1, 'delivery-state:')->status());
        $this->expectException(\Illuminate\Http\Exceptions\ThrottleRequestsException::class);
        $limiter->handle($one, $pass, 1, 1);
    }

    public function test_mobile_authentication_precedes_throttling_and_recheck_has_separate_limit(): void
    {
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $router = app('router');
        foreach (['complete-delivery'=>['POST','120,1'], 'delivery-state'=>['GET','20,1,delivery-state:']] as $action=>[$method,$limit]) {
            $route = $router->getRoutes()->match(Request::create('/api/mobile/shipper/orders/5/'.$action, $method));
            $stack = $router->gatherRouteMiddleware($route);
            self::assertSame(AuthenticateMobileApiToken::class, $stack[0]);
            self::assertSame(ThrottleRequests::class.':'.$limit, $stack[1]);
        }
    }
}
