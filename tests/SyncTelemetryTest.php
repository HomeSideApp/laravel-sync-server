<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use Carbon\CarbonImmutable;
use HomeSide\SyncServer\PushOperations;
use HomeSide\SyncServer\SyncChanges;
use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use HomeSide\SyncServer\Tests\Fixtures\FakeKernel;
use HomeSide\SyncServer\Tests\Fixtures\SyncTestController;
use HomeSide\SyncServer\Tests\Fixtures\TestUser;
use HomeSide\SyncServer\Tests\Fixtures\Widget;
use HomeSide\SyncServer\Tests\Fixtures\WidgetStream;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class SyncTelemetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SyncTestController::reset();
        FakeKernel::reset();
        config(['sync.telemetry.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_push_batch_records_one_row_with_its_counters_and_the_client_hash(): void
    {
        $this->push([
            $this->operation('one', 'POST', '/v1/applied'),
            $this->operation('two', 'POST', '/v1/conflict'),
            $this->operation('three', 'POST', '/v1/rejected'),
            $this->operation('four', 'DELETE', '/v1/failed'),
        ], clientId: 42);

        $rows = DB::table('sync_telemetry')->get();

        $this->assertCount(1, $rows);

        $row = $rows[0];

        $this->assertSame('push', $row->direction);
        $this->assertSame(hash('sha256', '42'), $row->client_hash);
        $this->assertSame(4, (int) $row->operations);
        $this->assertSame(1, (int) $row->applied);
        $this->assertSame(1, (int) $row->rejected);
        $this->assertSame(1, (int) $row->failed);
        $this->assertSame(1, (int) $row->conflicts);
        $this->assertSame(0, (int) $row->rows);
        $this->assertSame('partial', $row->status);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', (string) $row->occurred_at);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/', (string) $row->bucket_start);
        $this->assertGreaterThanOrEqual(0, (int) $row->duration_ms);
    }

    public function test_a_push_without_a_caller_records_a_null_client_hash(): void
    {
        $this->push([$this->operation('one', 'POST', '/v1/applied')]);

        $row = DB::table('sync_telemetry')->first();

        $this->assertNotNull($row);
        $this->assertNull($row->client_hash);
        $this->assertSame('ok', $row->status);
    }

    public function test_a_pull_records_the_emitted_rows_and_the_caller(): void
    {
        $this->widget('w-one', '2026-01-01 10:00:00');
        $this->widget('w-two', '2026-01-01 11:00:00');

        $page = $this->pull(limit: 1, clientId: 7);

        $this->assertTrue($page['has_more']);

        $row = DB::table('sync_telemetry')->first();

        $this->assertNotNull($row);
        $this->assertSame('pull', $row->direction);
        $this->assertSame(1, (int) $row->rows);
        $this->assertSame(0, (int) $row->operations);
        $this->assertSame('ok', $row->status);
        $this->assertSame(hash('sha256', '7'), $row->client_hash);
    }

    public function test_a_pull_validation_error_is_recorded_before_the_exception_propagates(): void
    {
        try {
            $this->pull('not-a-cursor');
            $this->fail('The invalid cursor was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('since', $exception->errors());
        }

        $row = DB::table('sync_telemetry')->first();

        $this->assertNotNull($row);
        $this->assertSame('pull', $row->direction);
        $this->assertSame('validation_error', $row->status);
        $this->assertSame(0, (int) $row->rows);
    }

    public function test_disabled_telemetry_writes_nothing(): void
    {
        config(['sync.telemetry.enabled' => false]);

        $this->push([$this->operation('one', 'POST', '/v1/applied')], clientId: 5);
        $this->pull();

        $this->assertSame(0, DB::table('sync_telemetry')->count());
    }

    public function test_a_broken_table_never_breaks_sync(): void
    {
        Schema::drop('sync_telemetry');
        Exceptions::fake();

        $results = $this->push([$this->operation('one', 'POST', '/v1/applied')], clientId: 5);

        $this->assertSame('applied', $results[0]['status']);
        Exceptions::assertReported(QueryException::class);
        Exceptions::assertReportedCount(1);

        $this->widget('w-one', '2026-01-01 10:00:00');
        $page = $this->pull();

        $this->assertSame('w-one', $page['changes']['widgets'][0]['name']);
        Exceptions::assertReportedCount(2);
    }

    public function test_the_push_status_is_derived_from_the_outcomes(): void
    {
        $telemetry = $this->telemetry();

        $telemetry->recordPush(null, 3, 3, 0, 0, 0, 5);
        $telemetry->recordPush(null, 3, 1, 1, 1, 0, 5);
        $telemetry->recordPush(null, 3, 0, 0, 3, 0, 5);
        $telemetry->recordPush(null, 2, 0, 0, 0, 2, 5);

        $this->assertSame(
            ['ok', 'partial', 'unavailable', 'partial'],
            DB::table('sync_telemetry')->orderBy('id')->pluck('status')->all(),
        );
    }

    public function test_the_summary_aggregates_rows_per_bucket_and_direction(): void
    {
        $telemetry = $this->telemetry();

        Carbon::setTestNow('2026-03-01 10:00:10');
        $telemetry->recordPush(hash('sha256', '1'), 4, 2, 1, 1, 0, 30);
        Carbon::setTestNow('2026-03-01 10:01:50');
        $telemetry->recordPush(hash('sha256', '1'), 2, 2, 0, 0, 0, 10);
        Carbon::setTestNow('2026-03-01 10:02:00');
        $telemetry->recordPush(hash('sha256', '2'), 1, 0, 0, 0, 1, 5);
        Carbon::setTestNow('2026-03-01 10:03:00');
        $telemetry->recordPull(hash('sha256', '2'), 7, false, 8);
        Carbon::setTestNow('2026-03-01 10:06:00');
        $telemetry->recordPull(hash('sha256', '1'), 3, true, 9);

        $summary = $telemetry->summary(CarbonImmutable::parse('2026-03-01 09:00:00'));

        $this->assertSame(
            ['2026-03-01T10:00:00+00:00', '2026-03-01T10:00:00+00:00', '2026-03-01T10:05:00+00:00'],
            array_column($summary['buckets'], 'bucket'),
        );
        $this->assertSame(['pull', 'push', 'pull'], array_column($summary['buckets'], 'direction'));

        [$pull, $push, $later] = $summary['buckets'];

        $this->assertSame(1, $pull['requests']);
        $this->assertSame(0, $pull['operations']);
        $this->assertSame(7, $pull['rows']);
        $this->assertSame(1, $pull['clients']);
        $this->assertSame(0.0, $pull['conflict_rate']);
        $this->assertSame(0.0, $pull['failure_rate']);

        $this->assertSame(3, $push['requests']);
        $this->assertSame(7, $push['operations']);
        $this->assertSame(4, $push['applied']);
        $this->assertSame(1, $push['rejected']);
        $this->assertSame(1, $push['failed']);
        $this->assertSame(1, $push['conflicts']);
        $this->assertSame(0, $push['rows']);
        $this->assertSame(2, $push['clients']);
        $this->assertEqualsWithDelta(1 / 7, $push['conflict_rate'], 1e-9);
        $this->assertEqualsWithDelta(2 / 7, $push['failure_rate'], 1e-9);

        $this->assertSame(1, $later['requests']);
        $this->assertSame(3, $later['rows']);

        $totals = $summary['totals'];

        $this->assertSame(5, $totals['requests']);
        $this->assertSame(7, $totals['operations']);
        $this->assertSame(4, $totals['applied']);
        $this->assertSame(1, $totals['rejected']);
        $this->assertSame(1, $totals['failed']);
        $this->assertSame(1, $totals['conflicts']);
        $this->assertSame(10, $totals['rows']);
        $this->assertSame(2, $totals['clients']);
        $this->assertEqualsWithDelta(1 / 7, $totals['conflict_rate'], 1e-9);
        $this->assertEqualsWithDelta(2 / 7, $totals['failure_rate'], 1e-9);
    }

    public function test_an_empty_range_gives_zeroed_totals(): void
    {
        $summary = $this->telemetry()->summary(CarbonImmutable::parse('2026-03-01 09:00:00'));

        $this->assertSame([], $summary['buckets']);
        $this->assertSame([
            'requests' => 0,
            'operations' => 0,
            'applied' => 0,
            'rejected' => 0,
            'failed' => 0,
            'conflicts' => 0,
            'rows' => 0,
            'conflict_rate' => 0.0,
            'failure_rate' => 0.0,
            'clients' => 0,
        ], $summary['totals']);
    }

    public function test_the_bucket_minutes_override_is_respected(): void
    {
        $telemetry = $this->telemetry();

        Carbon::setTestNow('2026-03-01 10:00:10');
        $telemetry->recordPush(null, 1, 1, 0, 0, 0, 5);
        Carbon::setTestNow('2026-03-01 10:06:10');
        $telemetry->recordPush(null, 1, 1, 0, 0, 0, 5);

        $fiveMinutes = $telemetry->summary(CarbonImmutable::parse('2026-03-01 09:00:00'));
        $quarterHour = $telemetry->summary(CarbonImmutable::parse('2026-03-01 09:00:00'), 15);

        $this->assertCount(2, $fiveMinutes['buckets']);
        $this->assertCount(1, $quarterHour['buckets']);
        $this->assertSame('2026-03-01T10:00:00+00:00', $quarterHour['buckets'][0]['bucket']);
        $this->assertSame(2, $quarterHour['buckets'][0]['requests']);
        $this->assertSame(2, $quarterHour['buckets'][0]['operations']);
    }

    public function test_a_pull_validation_error_counts_as_a_failure(): void
    {
        $telemetry = $this->telemetry();

        $telemetry->recordPull(null, 0, false, 5);
        $telemetry->recordPull(null, 0, false, 5, true);

        $bucket = $telemetry->summary(CarbonImmutable::parse('2026-01-01 00:00:00'))['buckets'][0];

        $this->assertSame(2, $bucket['requests']);
        $this->assertEqualsWithDelta(0.5, $bucket['failure_rate'], 1e-9);
    }

    public function test_prune_removes_only_the_rows_older_than_the_cutoff(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');

        $telemetry = $this->telemetry();
        $telemetry->recordPush(null, 1, 1, 0, 0, 0, 5);
        $this->insertRow('2026-02-01T12:00:00+00:00', '2026-02-01 12:00:00');
        $this->insertRow('2026-03-02T12:00:00+00:00', '2026-03-02 12:00:00');

        $this->assertSame(2, $telemetry->prune(7));
        $this->assertSame(1, DB::table('sync_telemetry')->count());
        $this->assertSame('2026-03-10', substr((string) DB::table('sync_telemetry')->value('occurred_at'), 0, 10));
    }

    public function test_prune_without_the_table_gives_zero(): void
    {
        Schema::drop('sync_telemetry');

        $this->assertSame(0, $this->telemetry()->prune(7));
    }

    public function test_the_package_migrations_are_idempotent(): void
    {
        foreach (glob(__DIR__.'/../database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }

        $this->assertTrue(Schema::hasTable('sync_telemetry'));
    }

    public function test_an_engine_without_the_telemetry_service_records_nothing(): void
    {
        $push = new PushOperations(new FakeKernel($this->app), ['sync.tests.applied']);

        $results = $push->execute(
            $this->request(9),
            [$this->operation('one', 'POST', '/v1/applied')],
        );

        $this->assertSame('applied', $results[0]['status']);

        $changes = new SyncChanges([new WidgetStream('widgets')]);
        $changes->execute($this->request(9), null, 10);

        $this->assertSame(0, DB::table('sync_telemetry')->count());
    }

    public function test_a_failing_identity_resolution_never_breaks_the_sync(): void
    {
        Exceptions::fake();

        $request = Request::create('/api/v1/sync/push', 'POST');
        $request->setUserResolver(static fn () => throw new RuntimeException('No identity.'));

        $push = new PushOperations(new FakeKernel($this->app), ['sync.tests.applied'], 50, 422, $this->telemetry());
        $results = $push->execute($request, [$this->operation('one', 'POST', '/v1/applied')]);

        $this->assertSame('applied', $results[0]['status']);
        $this->assertNull(DB::table('sync_telemetry')->value('client_hash'));

        $changes = new SyncChanges([new WidgetStream('widgets')], $this->telemetry());
        $page = $changes->execute($request, null, 10);

        $this->assertFalse($page['has_more']);
        $this->assertSame(2, DB::table('sync_telemetry')->count());
        $this->assertSame([null, null], DB::table('sync_telemetry')->pluck('client_hash')->all());
    }

    private function telemetry(): SyncTelemetry
    {
        return $this->app->make(SyncTelemetry::class);
    }

    /**
     * @param  array<int, array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}>  $operations
     * @return array<int, array{op_id: string, status: string, status_code: int, body: mixed}>
     */
    private function push(array $operations, ?int $clientId = null): array
    {
        $push = new PushOperations(
            new FakeKernel($this->app),
            ['sync.tests.applied', 'sync.tests.conflict', 'sync.tests.rejected', 'sync.tests.failed'],
            50,
            422,
            $this->telemetry(),
        );

        return $push->execute($this->request($clientId), $operations);
    }

    /**
     * @return array{cursor: string, has_more: bool, changes: array<string, array<int, mixed>>, deleted: array<string, array<int, string>>}
     */
    private function pull(?string $since = null, int $limit = 10, ?int $clientId = null): array
    {
        $changes = new SyncChanges([new WidgetStream('widgets')], $this->telemetry());

        return $changes->execute($this->request($clientId), $since, $limit);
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

    private function widget(string $name, string $updatedAt): Widget
    {
        $widget = new Widget(['name' => $name]);
        $widget->updated_at = Carbon::parse($updatedAt);
        $widget->save();

        return $widget;
    }

    private function insertRow(string $occurredAt, string $bucketStart): void
    {
        DB::table('sync_telemetry')->insert([
            'occurred_at' => $occurredAt,
            'bucket_start' => $bucketStart,
            'direction' => 'push',
            'client_hash' => null,
            'operations' => 1,
            'applied' => 1,
            'rejected' => 0,
            'failed' => 0,
            'conflicts' => 0,
            'rows' => 0,
            'duration_ms' => 3,
            'status' => 'ok',
        ]);
    }
}
