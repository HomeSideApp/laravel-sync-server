<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Http\Middleware\EnsureIdempotentRequest;
use HomeSide\SyncServer\Http\Middleware\EnsureWriteIsNotStale;
use HomeSide\SyncServer\Replay\PushOperationRecorder;
use HomeSide\SyncServer\Replay\ReplayOperation;
use HomeSide\SyncServer\Tests\Fixtures\FakeReplayAuthenticator;
use Illuminate\Routing\Router;
use InvalidArgumentException;

final class ServiceProviderTest extends TestCase
{
    public function test_it_merges_the_configuration(): void
    {
        $this->assertSame([], config('sync.changes.streams'));
        $this->assertSame(500, config('sync.changes.limit'));
        $this->assertSame(500, config('sync.changes.max_limit'));
        $this->assertSame([], config('sync.push.allowed_routes'));
        $this->assertSame(50, config('sync.push.max_operations'));
        $this->assertSame([], config('sync.not_stale.targets'));
        $this->assertSame([], config('sync.conflict_resolvers'));
        $this->assertFalse(config('sync.routes.enabled'));
        $this->assertSame('api/v1/sync', config('sync.routes.prefix'));
        $this->assertSame(['api'], config('sync.routes.middleware'));
        $this->assertSame(86400, config('sync.idempotency.ttl'));
        $this->assertFalse(config('sync.telemetry.enabled'));
        $this->assertSame(7, config('sync.telemetry.ttl_days'));
        $this->assertSame(5, config('sync.telemetry.bucket_minutes'));
        $this->assertFalse(config('sync.replay.capture'));
        $this->assertFalse(config('sync.replay.enabled'));
        $this->assertSame(7, config('sync.replay.ttl_days'));
        $this->assertSame(16384, config('sync.replay.max_bytes'));
        $this->assertNull(config('sync.replay.authenticator'));
        $this->assertSame('sanctum', config('sync.replay.guard'));
    }

    public function test_it_binds_the_replay_services(): void
    {
        $recorder = $this->app->make(PushOperationRecorder::class);
        $replay = $this->app->make(ReplayOperation::class);

        $this->assertFalse($recorder->enabled());
        $this->assertSame(PushOperationRecorder::DEFAULT_MAX_BYTES, $recorder->maxBytes());
        $this->assertFalse($replay->enabled());
        $this->assertSame(ReplayOperation::DEFAULT_TTL_DAYS, $replay->ttlDays());
        $this->assertSame($replay, $this->app->make(ReplayOperation::class));
    }

    public function test_it_binds_the_replay_authenticator_from_configuration(): void
    {
        config([
            'sync.replay.authenticator' => FakeReplayAuthenticator::class,
            'sync.replay.guard' => 'web',
        ]);

        $this->assertTrue($this->app->make(ReplayOperation::class)->requiresIdentity());
    }

    public function test_a_configured_but_missing_authenticator_class_is_rejected(): void
    {
        config(['sync.replay.authenticator' => 'HomeSide\\SyncServer\\Tests\\Fixtures\\MissingAuthenticator']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sync.replay.authenticator');

        $this->app->make(ReplayOperation::class);
    }

    public function test_it_registers_the_middleware_aliases(): void
    {
        $aliases = $this->app->make(Router::class)->getMiddleware();

        $this->assertArrayHasKey('sync-idempotency', $aliases);
        $this->assertSame(EnsureIdempotentRequest::class, $aliases['sync-idempotency']);
        $this->assertArrayHasKey('sync-not-stale', $aliases);
        $this->assertSame(EnsureWriteIsNotStale::class, $aliases['sync-not-stale']);
    }

    public function test_routes_stay_off_until_the_host_enables_them(): void
    {
        $routes = $this->app->make(Router::class)->getRoutes();

        $this->assertNull($routes->getByName('sync.changes'));
        $this->assertNull($routes->getByName('sync.push'));
    }
}
