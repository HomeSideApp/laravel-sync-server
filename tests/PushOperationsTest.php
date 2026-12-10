<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\PushOperations;
use HomeSide\SyncServer\Tests\Fixtures\FakeKernel;
use HomeSide\SyncServer\Tests\Fixtures\SyncTestController;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PushOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SyncTestController::reset();
        FakeKernel::reset();
    }

    public function test_it_classifies_each_operation_answer(): void
    {
        $results = $this->push([
            $this->operation('one', 'POST', '/v1/applied', ['name' => 'widget']),
            $this->operation('two', 'POST', '/v1/conflict'),
            $this->operation('three', 'POST', '/v1/rejected'),
            $this->operation('four', 'DELETE', '/v1/failed'),
        ]);

        $this->assertCount(4, $results);
        $this->assertSame(['one', 'two', 'three', 'four'], array_column($results, 'op_id'));
        $this->assertSame(['applied', 'conflict', 'rejected', 'failed'], array_column($results, 'status'));
        $this->assertSame([201, 409, 422, 500], array_column($results, 'status_code'));
        $this->assertTrue($results[0]['body']['applied']);
        $this->assertSame('conflict', $results[1]['body']['code']);
        $this->assertSame('validation_failed', $results[2]['body']['code']);
        $this->assertSame('server_error', $results[3]['body']['code']);
        $this->assertSame(4, FakeKernel::$handled);
    }

    public function test_a_route_outside_the_allowlist_is_never_dispatched(): void
    {
        $results = $this->push([
            $this->operation('unlisted', 'POST', '/v1/unlisted'),
        ]);

        $this->assertSame(1, count($results));
        $this->assertSame('rejected', $results[0]['status']);
        // 422 por defecto: el lote está bien y lo que no se permite es la operación.
        $this->assertSame(422, $results[0]['status_code']);
        $this->assertSame('sync_operation_not_allowed', $results[0]['body']['code']);
        $this->assertSame('path', array_key_first($results[0]['body']['errors']));
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, SyncTestController::$unlistedCalls);
    }

    public function test_it_enforces_the_maximum_operations(): void
    {
        try {
            $this->push(array_map(
                fn (int $index): array => $this->operation('op-'.$index, 'POST', '/v1/applied'),
                range(1, 51),
            ));
            $this->fail('The oversized batch was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('operations', $exception->errors());
        }
    }

    public function test_it_forwards_the_auth_context_and_version_headers(): void
    {
        $request = Request::create(
            '/api/v1/sync/push',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer token-abc',
                'HTTP_IF_UNMODIFIED_SINCE' => '2026-01-01 10:00:00',
            ],
            json_encode([], JSON_THROW_ON_ERROR),
        );

        $results = $this->push(
            [$this->operation('echo', 'POST', '/v1/echo', [], 'operation-key')],
            request: $request,
        );

        $body = $results[0]['body'];

        $this->assertSame('Bearer token-abc', $body['authorization']);
        $this->assertSame('operation-key', $body['idempotency_key']);
        $this->assertSame('2026-01-01 10:00:00', $body['if_unmodified_since']);
    }

    /**
     * @param  array<int, array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}>  $operations
     * @param  array<int, string>|null  $allowed
     * @return array<int, array{op_id: string, status: string, status_code: int, body: mixed}>
     */
    private function push(array $operations, ?array $allowed = null, ?Request $request = null): array
    {
        $push = new PushOperations(
            new FakeKernel($this->app),
            $allowed ?? [
                'sync.tests.applied',
                'sync.tests.conflict',
                'sync.tests.rejected',
                'sync.tests.failed',
                'sync.tests.echo',
            ],
        );

        return $push->execute(
            $request ?? Request::create('/api/v1/sync/push', 'POST'),
            $operations,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{op_id: string, method: string, path: string, idempotency_key: string, body: array<string, mixed>}
     */
    private function operation(string $opId, string $method, string $path, array $body = [], ?string $key = null): array
    {
        return [
            'op_id' => $opId,
            'method' => $method,
            'path' => $path,
            'idempotency_key' => $key ?? 'key-'.$opId,
            'body' => $body,
        ];
    }
}
