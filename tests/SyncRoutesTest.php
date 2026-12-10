<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\PushOperations;
use HomeSide\SyncServer\SyncChanges;
use Illuminate\Routing\Router;

final class SyncRoutesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sync.routes.enabled', true);
    }

    public function test_it_registers_the_two_endpoints_when_enabled(): void
    {
        $routes = $this->app->make(Router::class)->getRoutes();

        $changes = $routes->getByName('sync.changes');
        $push = $routes->getByName('sync.push');

        $this->assertNotNull($changes);
        $this->assertNotNull($push);
        $this->assertSame('api/v1/sync/changes', $changes->uri());
        $this->assertSame(['GET', 'HEAD'], $changes->methods());
        $this->assertSame('api/v1/sync/push', $push->uri());
        $this->assertSame(['POST'], $push->methods());
        $this->assertSame(['api'], $push->middleware());
    }

    public function test_it_binds_the_engines_and_the_resolver_registry(): void
    {
        $this->assertInstanceOf(SyncChanges::class, $this->app->make(SyncChanges::class));
        $this->assertInstanceOf(PushOperations::class, $this->app->make(PushOperations::class));
        $this->assertSame(
            $this->app->make(SyncChanges::class),
            $this->app->make(SyncChanges::class),
        );
    }
}
