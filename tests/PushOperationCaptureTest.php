<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\PushOperations;
use HomeSide\SyncServer\Replay\PushOperationRecorder;
use HomeSide\SyncServer\Tests\Fixtures\FakeKernel;
use HomeSide\SyncServer\Tests\Fixtures\SyncTestController;
use HomeSide\SyncServer\Tests\Fixtures\TestUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

final class PushOperationCaptureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SyncTestController::reset();
        FakeKernel::reset();
    }

    public function test_a_pushed_batch_captures_one_row_per_operation(): void
    {
        $this->push([
            $this->operation('one', 'POST', '/v1/applied', ['name' => 'widget']),
            $this->operation('two', 'POST', '/v1/conflict'),
        ], $this->recorder());

        $rows = DB::table('sync_push_operations')->orderBy('id')->get();

        $this->assertCount(2, $rows);

        $first = $rows[0];

        $this->assertSame('one', $first->op_id);
        $this->assertSame('POST', $first->method);
        $this->assertSame('/v1/applied', $first->path);
        $this->assertSame('key-one', $first->idempotency_key);
        $this->assertSame('applied', $first->status);
        $this->assertSame(201, (int) $first->status_code);
        $this->assertSame('{"name":"widget"}', $first->body);
        $this->assertSame('{"applied":true,"name":"widget"}', $first->response);
        $this->assertNull($first->client_hash);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', (string) $first->occurred_at);

        // El batch_id es el uuid del lote: el mismo en todas sus operaciones.
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $first->batch_id);
        $this->assertSame($first->batch_id, $rows[1]->batch_id);

        $this->assertSame('two', $rows[1]->op_id);
        $this->assertSame('conflict', $rows[1]->status);
        $this->assertSame(409, (int) $rows[1]->status_code);
        $this->assertSame('[]', $rows[1]->body);
        $this->assertSame('{"message":"Conflict.","code":"conflict"}', $rows[1]->response);
    }

    public function test_the_captured_row_keeps_the_hashed_caller(): void
    {
        $this->push(
            [$this->operation('one', 'POST', '/v1/applied')],
            $this->recorder(),
            $this->request(clientId: 9),
        );

        $this->assertSame(hash('sha256', '9'), DB::table('sync_push_operations')->value('client_hash'));
    }

    public function test_disabled_capture_writes_nothing(): void
    {
        $results = $this->push([$this->operation('one', 'POST', '/v1/applied')]);

        $this->assertSame('applied', $results[0]['status']);
        $this->assertSame(0, DB::table('sync_push_operations')->count());
    }

    public function test_body_and_response_are_truncated_to_the_byte_cap(): void
    {
        $name = str_repeat('a', 64);

        $this->push(
            [$this->operation('one', 'POST', '/v1/applied', ['name' => $name])],
            $this->recorder(maxBytes: 16),
        );

        $row = DB::table('sync_push_operations')->first();

        $this->assertNotNull($row);
        $this->assertSame(16, strlen((string) $row->body));
        $this->assertSame(16, strlen((string) $row->response));
        $this->assertSame('{"name":"aaaaaaa', $row->body);
        $this->assertSame('{"applied":true,', $row->response);
    }

    public function test_a_missing_capture_table_never_breaks_the_push(): void
    {
        Schema::drop('sync_push_operations');
        Exceptions::fake();

        $results = $this->push([$this->operation('one', 'POST', '/v1/applied')], $this->recorder());

        $this->assertSame('applied', $results[0]['status']);
        $this->assertSame(201, $results[0]['status_code']);
        Exceptions::assertReported(QueryException::class);
        Exceptions::assertReportedCount(1);
    }

    public function test_an_engine_without_the_recorder_captures_nothing(): void
    {
        $push = new PushOperations(new FakeKernel($this->app), ['sync.tests.applied']);

        $results = $push->execute(
            Request::create('/api/v1/sync/push', 'POST'),
            [$this->operation('one', 'POST', '/v1/applied')],
        );

        $this->assertSame('applied', $results[0]['status']);
        $this->assertSame(0, DB::table('sync_push_operations')->count());
    }

    private function recorder(int $maxBytes = PushOperationRecorder::DEFAULT_MAX_BYTES): PushOperationRecorder
    {
        return new PushOperationRecorder(true, $maxBytes);
    }

    /**
     * @param  array<int, array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}>  $operations
     * @return array<int, array{op_id: string, status: string, status_code: int, body: mixed}>
     */
    private function push(array $operations, ?PushOperationRecorder $recorder = null, ?Request $request = null): array
    {
        $push = new PushOperations(
            new FakeKernel($this->app),
            ['sync.tests.applied', 'sync.tests.conflict', 'sync.tests.rejected', 'sync.tests.failed'],
            50,
            422,
            null,
            $recorder,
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
    private function operation(string $opId, string $method, string $path, array $body = []): array
    {
        return [
            'op_id' => $opId,
            'method' => $method,
            'path' => $path,
            'idempotency_key' => 'key-'.$opId,
            'body' => $body,
        ];
    }

    private function request(?int $clientId = null): Request
    {
        $request = Request::create('/api/v1/sync/push', 'POST');

        if ($clientId !== null) {
            $user = new TestUser(['id' => $clientId]);
            $request->setUserResolver(fn () => $user);
        }

        return $request;
    }
}
