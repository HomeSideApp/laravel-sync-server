<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Contracts\ReplayAuthenticator;
use HomeSide\SyncServer\PushOperations;
use HomeSide\SyncServer\Replay\ReplayOperation;
use HomeSide\SyncServer\Tests\Fixtures\FakeKernel;
use HomeSide\SyncServer\Tests\Fixtures\FakeReplayAuthenticator;
use HomeSide\SyncServer\Tests\Fixtures\SyncTestController;
use HomeSide\SyncServer\Tests\Fixtures\TestUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class ReplayOperationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SyncTestController::reset();
        FakeKernel::reset();
        FakeReplayAuthenticator::reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_preview_returns_the_captured_operation(): void
    {
        $this->captured();

        $operation = $this->replay()->preview('op-1');

        $this->assertSame('op-1', $operation['op_id']);
        $this->assertSame('batch-1', $operation['batch_id']);
        $this->assertSame('PATCH', $operation['method']);
        $this->assertSame('/v1/inspect', $operation['path']);
        $this->assertSame(['checked' => true], $operation['body']);
        $this->assertSame('applied', $operation['status']);
        $this->assertSame(200, $operation['status_code']);
        $this->assertSame('{"applied":true}', $operation['response']);
        $this->assertSame('2026-03-01T10:00:00+00:00', $operation['occurred_at']);

        // De sólo lectura: ni despacha ni escribe.
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, DB::table('sync_push_replays')->count());
    }

    public function test_preview_refuses_an_operation_that_was_never_captured(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[op-unknown]');

        $this->replay()->preview('op-unknown');
    }

    public function test_apply_refuses_unless_the_replay_gate_is_enabled(): void
    {
        $this->captured();

        try {
            $this->replay(enabled: false)->apply('op-1');
            $this->fail('The replay ran with the gate closed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('sync.replay.enabled', $exception->getMessage());
        }

        // La puerta se cierra antes de despachar y antes de auditar.
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, SyncTestController::$calls);
        $this->assertSame(0, DB::table('sync_push_replays')->count());
    }

    public function test_apply_dispatches_a_fresh_identity_with_the_original_request(): void
    {
        $this->captured();

        $result = $this->replay()->apply('op-1');

        $this->assertSame('op-1', $result['source_op_id']);
        $this->assertSame(1, FakeKernel::$handled);
        $this->assertSame('applied', $result['status']);
        $this->assertSame(200, $result['status_code']);

        $this->assertNotSame('op-1', $result['new_op_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $result['new_op_id']);

        // El controlador ve el verbo, el path y el cuerpo originales...
        $this->assertSame('PATCH', $result['body']['method']);
        $this->assertSame('api/v1/inspect', $result['body']['path']);
        $this->assertSame(['checked' => true], $result['body']['body']);

        // ...y una Idempotency-Key nueva, no la del dispositivo original.
        $this->assertNotSame('original-key', $result['body']['idempotency_key']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $result['body']['idempotency_key']);

        // Sin authenticator configurado el replay corre sin identidad, y el
        // resultado lo dice en vez de aparentar que hubo un actor.
        $this->assertFalse($result['authenticated']);
        $this->assertNull($result['actor']);

        // La fila capturada queda intacta: un replay no reescribe la fuente.
        $source = DB::table('sync_push_operations')->where('op_id', 'op-1')->first();
        $this->assertNotNull($source);
        $this->assertSame('original-key', $source->idempotency_key);
        $this->assertSame(1, DB::table('sync_push_operations')->count());
    }

    public function test_apply_runs_as_the_resolved_user_on_a_protected_route(): void
    {
        $this->captured(['method' => 'POST', 'path' => '/v1/protected', 'body' => '{"name":"replayed"}']);

        $result = $this->replay(authenticator: new FakeReplayAuthenticator)->apply('op-1', 'scheduler', 'user-42');

        // La ruta exige `auth:web`: sólo responde porque el replay puso al
        // usuario resuelto en el guard configurado.
        $this->assertSame('applied', $result['status']);
        $this->assertSame(201, $result['status_code']);
        $this->assertSame(7, $result['body']['user']);
        $this->assertSame([7], SyncTestController::$protectedCalls);

        // El resultado y la auditoría nombran al actor resuelto.
        $this->assertTrue($result['authenticated']);
        $this->assertSame('user-42', $result['actor']);
        $this->assertSame('user-42', DB::table('sync_push_replays')->value('actor'));
        $this->assertSame(1, FakeReplayAuthenticator::$calls);

        // Sin usuario previo, después del replay el guard no conserva la
        // identidad que el replay usó.
        $this->assertNull(Auth::guard('web')->user());
    }

    public function test_apply_requires_an_identifier_when_an_authenticator_is_configured(): void
    {
        $this->captured();

        try {
            $this->replay(authenticator: new FakeReplayAuthenticator)->apply('op-1', 'scheduler');
            $this->fail('The replay ran without an identifier in authenticated mode.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('--as', $exception->getMessage());
        }

        // Nunca cae en silencio a una llamada anónima: ni despacha ni audita.
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, FakeReplayAuthenticator::$calls);
        $this->assertSame(0, DB::table('sync_push_replays')->count());
    }

    public function test_apply_refuses_an_identifier_the_authenticator_cannot_resolve(): void
    {
        $this->captured();

        try {
            $this->replay(authenticator: new FakeReplayAuthenticator)->apply('op-1', 'scheduler', 'ghost@example.com');
            $this->fail('The replay ran with an identifier nobody resolved.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ghost@example.com', $exception->getMessage());
        }

        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, DB::table('sync_push_replays')->count());
    }

    public function test_apply_restores_the_previous_user_after_dispatching(): void
    {
        $previous = new TestUser;
        $previous->id = 99;
        Auth::guard('web')->setUser($previous);

        $this->captured(['method' => 'POST', 'path' => '/v1/protected', 'body' => '{"name":"replayed"}']);

        $this->replay(authenticator: new FakeReplayAuthenticator)->apply('op-1', null, 'user-42');

        // La identidad del replay no se queda en el proceso.
        $this->assertSame([7], SyncTestController::$protectedCalls);
        $this->assertSame($previous, Auth::guard('web')->user());
        $this->assertSame(99, Auth::guard('web')->id());
    }

    public function test_an_identifier_without_an_authenticator_stays_unauthenticated(): void
    {
        $this->captured();

        $result = $this->replay()->apply('op-1', 'scheduler', 'user-42');

        $this->assertFalse($result['authenticated']);
        $this->assertSame('scheduler', $result['actor']);
        $this->assertSame('scheduler', DB::table('sync_push_replays')->value('actor'));
        $this->assertSame(0, FakeReplayAuthenticator::$calls);
        $this->assertSame('applied', $result['status']);
    }

    public function test_a_replay_cannot_bypass_the_route_allowlist(): void
    {
        $this->captured([
            'op_id' => 'op-unlisted',
            'path' => '/v1/unlisted',
            'status' => 'applied',
            'status_code' => 201,
        ]);

        $result = $this->replay()->apply('op-unlisted');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame(422, $result['status_code']);
        $this->assertSame('sync_operation_not_allowed', $result['body']['code']);
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, SyncTestController::$unlistedCalls);

        $this->assertSame('rejected', DB::table('sync_push_replays')->value('status'));
    }

    public function test_the_audit_row_records_the_source_the_new_id_and_the_outcome(): void
    {
        $this->captured();

        $result = $this->replay()->apply('op-1', 'scheduler');

        $audit = DB::table('sync_push_replays')->first();

        $this->assertNotNull($audit);
        $this->assertSame('op-1', $audit->source_op_id);
        $this->assertSame($result['new_op_id'], $audit->new_op_id);
        $this->assertSame('scheduler', $audit->actor);
        $this->assertSame('applied', $audit->status);
        $this->assertSame(200, (int) $audit->status_code);
        $this->assertSame('{"method":"PATCH","path":"api/v1/inspect","idempotency_key":"'.$result['body']['idempotency_key'].'","body":{"checked":true}}', $audit->response);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', (string) $audit->replayed_at);
    }

    public function test_a_failing_audit_write_is_reported_and_the_outcome_is_still_returned(): void
    {
        $this->captured();
        Schema::drop('sync_push_replays');
        Exceptions::fake();

        $result = $this->replay()->apply('op-1');

        $this->assertSame('applied', $result['status']);
        $this->assertSame(200, $result['status_code']);
        $this->assertArrayHasKey('method', $result['body']);
        Exceptions::assertReported(QueryException::class);
    }

    public function test_prune_removes_only_the_old_rows_from_both_tables(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');

        $this->captured(['op_id' => 'old', 'occurred_at' => '2026-02-01T12:00:00+00:00']);
        $this->captured(['op_id' => 'recent', 'occurred_at' => '2026-03-09T12:00:00+00:00']);
        $this->auditRow('old', '2026-02-01T12:00:00+00:00');
        $this->auditRow('recent', '2026-03-09T12:00:00+00:00');

        $replay = $this->replay();

        $this->assertSame(1, $replay->pruneOperations(7));
        $this->assertSame(1, $replay->pruneReplays(7));
        $this->assertSame(['recent'], DB::table('sync_push_operations')->pluck('op_id')->all());
        $this->assertSame(['recent'], DB::table('sync_push_replays')->pluck('source_op_id')->all());
    }

    public function test_prune_without_the_tables_gives_zero(): void
    {
        Schema::drop('sync_push_operations');
        Schema::drop('sync_push_replays');

        $replay = $this->replay();

        $this->assertSame(0, $replay->pruneOperations(7));
        $this->assertSame(0, $replay->pruneReplays(7));
    }

    private function replay(
        bool $enabled = true,
        ?ReplayAuthenticator $authenticator = null,
        string $guard = 'web',
    ): ReplayOperation {
        $push = new PushOperations(
            new FakeKernel($this->app),
            ['sync.tests.inspect', 'sync.tests.applied', 'sync.tests.protected'],
        );

        return new ReplayOperation(
            $push,
            $enabled,
            authenticator: $authenticator,
            guard: $guard,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function captured(array $overrides = []): void
    {
        DB::table('sync_push_operations')->insert($overrides + [
            'batch_id' => 'batch-1',
            'op_id' => 'op-1',
            'method' => 'PATCH',
            'path' => '/v1/inspect',
            'idempotency_key' => 'original-key',
            'body' => '{"checked":true}',
            'status' => 'applied',
            'status_code' => 200,
            'response' => '{"applied":true}',
            'client_hash' => null,
            'occurred_at' => '2026-03-01T10:00:00+00:00',
        ]);
    }

    private function auditRow(string $sourceOpId, string $replayedAt): void
    {
        DB::table('sync_push_replays')->insert([
            'source_op_id' => $sourceOpId,
            'new_op_id' => 'new-'.$sourceOpId,
            'actor' => null,
            'status' => 'applied',
            'status_code' => 200,
            'response' => '{"applied":true}',
            'replayed_at' => $replayedAt,
        ]);
    }
}
