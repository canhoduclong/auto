<?php

namespace Tests\Feature;

use App\Services\Backup\LocalReplica;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class LocalReplicaTest extends TestCase
{
    private $app;

    private string $root;

    protected function setUp(): void
    {
        $this->app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $this->root = sys_get_temp_dir().'/local-replica-'.bin2hex(random_bytes(8));
        config(['backup_replica.root' => $this->root, 'backup_replica.pull' => true,
            'backup_replica.local_view' => true, 'backup_replica.publish' => false,
            'backup_replica.source_url' => 'https://source.example']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        $this->app->flush();
        restore_error_handler();
        restore_exception_handler();
    }

    public function test_disabled_outside_local_or_on_publisher(): void
    {
        $local = new LocalReplica;
        $this->assertFalse($local->available());
        $this->app['env'] = 'local';
        $this->assertTrue($local->available());
        config(['backup_replica.publish' => true]);
        $this->expectException(HttpException::class);
        $local->settings();
    }

    public function test_encrypted_settings_and_source_check(): void
    {
        $this->app['env'] = 'local';
        $local = new LocalReplica;
        $settings = ['token' => bin2hex(random_bytes(32)), 'key' => base64_encode(random_bytes(32))];
        $local->save($settings);
        $this->assertSame($settings, $local->settings());
        foreach ($settings as $secret) {
            $this->assertStringNotContainsString($secret, File::get($this->root.'/connection.enc'));
        }
        Http::fake(['source.example/*' => Http::sequence()->pushStatus(404)->push(['kind' => 'database', 'id' => str_repeat('a', 26)])]);
        $this->assertFalse($local->probe($settings['token']));
        $this->assertTrue($local->probe($settings['token']));
        config(['backup_replica.source_url' => 'http://source.example']);
        $this->assertFalse($local->probe($settings['token']));
        Http::assertSentCount(2);
    }
}
