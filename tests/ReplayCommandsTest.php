<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\PushOperations;
use HomeSide\SyncServer\Tests\Fixtures\FakeKernel;
use HomeSide\SyncServer\Tests\Fixtures\FakeReplayAuthenticator;
use HomeSide\SyncServer\Tests\Fixtures\SyncTestController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class ReplayCommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SyncTestController::reset();
        FakeKernel::reset();
        FakeReplayAuthenticator::reset();

        config([
            'sync.replay.enabled' => true,
            'sync.replay.ttl_days' => 7,
        ]);

        // El comando resuelve el replay desde el contenedor; el kernel falso
        // despacha por el router real, igual que un push.
        $this->app->instance(PushOperations::class, new PushOperations(
            new FakeKernel($this->app),
            ['sync.tests.inspect', 'sync.tests.applied', 'sync.tests.protected'],
        ));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_replay_command_prints_the_captured_operation(): void
    {
        $this->captured();

        $exit = Artisan::call('sync:replay', ['op_id' => 'op-1']);

        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('op-1', $output);
        $this->assertStringContainsString('batch-1', $output);
        $this->assertStringContainsString('PATCH', $output);
        $this->assertStringContainsString('/v1/inspect', $output);
        $this->assertStringContainsString('2026-03-01T10:00:00+00:00', $output);
        $this->assertStringContainsString('applied', $output);
        $this->assertStringContainsString('200', $output);

        // Un preview no despacha ni audita.
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, DB::table('sync_push_replays')->count());
    }

    public function test_the_apply_option_prints_the_new_operation_id_and_the_outcome(): void
    {
        $this->captured();

        $exit = Artisan::call('sync:replay', [
            'op_id' => 'op-1',
            '--apply' => true,
            '--actor' => 'scheduler',
        ]);

        $output = Artisan::output();
        $audit = DB::table('sync_push_replays')->first();

        $this->assertSame(0, $exit);
        $this->assertNotNull($audit);
        $this->assertSame('scheduler', $audit->actor);
        $this->assertStringContainsString((string) $audit->new_op_id, $output);
        $this->assertStringContainsString('Outcome: applied (200).', $output);
        // Sin authenticator el comando avisa que corrió sin identidad.
        $this->assertStringContainsString('without an identity', $output);
        $this->assertSame(1, FakeKernel::$handled);
    }

    public function test_the_apply_option_with_as_authenticates_the_replay(): void
    {
        config([
            'sync.replay.authenticator' => FakeReplayAuthenticator::class,
            'sync.replay.guard' => 'web',
        ]);

        $this->captured(['method' => 'POST', 'path' => '/v1/protected', 'body' => '{"name":"replayed"}']);

        $exit = Artisan::call('sync:replay', [
            'op_id' => 'op-1',
            '--apply' => true,
            '--as' => 'operator',
        ]);

        $output = Artisan::output();
        $audit = DB::table('sync_push_replays')->first();

        $this->assertSame(0, $exit);
        $this->assertSame([42], SyncTestController::$protectedCalls);
        $this->assertNotNull($audit);
        $this->assertSame('operator', $audit->actor);
        $this->assertStringContainsString('Identity: operator.', $output);
        $this->assertStringContainsString('Outcome: applied (201).', $output);
    }

    public function test_the_apply_option_without_as_refuses_to_dispatch_in_authenticated_mode(): void
    {
        config(['sync.replay.authenticator' => FakeReplayAuthenticator::class]);

        $this->captured();

        $exit = Artisan::call('sync:replay', [
            'op_id' => 'op-1',
            '--apply' => true,
        ]);

        $output = Artisan::output();

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('--as', $output);
        $this->assertStringContainsString('sync.replay.authenticator', $output);
        $this->assertSame(0, FakeKernel::$handled);
        $this->assertSame(0, FakeReplayAuthenticator::$calls);
        $this->assertSame(0, DB::table('sync_push_replays')->count());
    }

    public function test_the_prune_command_reports_the_count_of_both_tables(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');

        $this->captured(['op_id' => 'old', 'occurred_at' => '2026-02-01T12:00:00+00:00']);
        $this->captured(['op_id' => 'recent', 'occurred_at' => '2026-03-09T12:00:00+00:00']);
        $this->auditRow('old', '2026-02-01T12:00:00+00:00');
        $this->auditRow('recent', '2026-03-09T12:00:00+00:00');

        $exit = Artisan::call('sync:replay:prune', ['--days' => 7]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Removed 1 captured operation and 1 replay audit row.', Artisan::output());
        $this->assertSame(1, DB::table('sync_push_operations')->count());
        $this->assertSame(1, DB::table('sync_push_replays')->count());
    }

    public function test_the_prune_command_falls_back_to_the_configured_ttl(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');
        config(['sync.replay.ttl_days' => 1]);

        $this->captured(['op_id' => 'old', 'occurred_at' => '2026-03-08T12:00:00+00:00']);
        $this->captured(['op_id' => 'recent', 'occurred_at' => '2026-03-09T13:00:00+00:00']);

        $exit = Artisan::call('sync:replay:prune');

        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Removed 1 captured operation and 0 replay audit rows.', $output);
        $this->assertSame(['recent'], DB::table('sync_push_operations')->pluck('op_id')->all());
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
