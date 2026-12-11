<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SyncTelemetryCommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['sync.telemetry.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_summary_command_prints_the_table_and_the_totals(): void
    {
        $this->app->make(SyncTelemetry::class)->recordPush(hash('sha256', '1'), 3, 2, 1, 0, 0, 12);

        $this->artisan('sync-telemetry')
            ->expectsOutputToContain('bucket')
            ->expectsOutputToContain('direction')
            ->expectsOutputToContain('requests')
            ->expectsOutputToContain('conflict rate')
            ->expectsOutputToContain('failure rate')
            ->expectsOutputToContain('clients')
            ->expectsOutputToContain('push')
            ->expectsOutputToContain('Totals')
            ->assertExitCode(0);
    }

    public function test_the_summary_command_accepts_an_hours_window(): void
    {
        Carbon::setTestNow('2026-03-01 12:00:00');

        $telemetry = $this->app->make(SyncTelemetry::class);
        $telemetry->recordPush(hash('sha256', '1'), 1, 1, 0, 0, 0, 5);

        Carbon::setTestNow('2026-03-02 12:00:00');

        $this->artisan('sync-telemetry', ['--hours' => 1])
            ->expectsOutputToContain('Totals: 0 requests')
            ->assertExitCode(0);
    }

    public function test_the_prune_command_removes_the_rows_and_reports_the_count(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');

        $this->insertRow('2026-02-01T12:00:00+00:00');
        $this->insertRow('2026-02-02T12:00:00+00:00');
        $this->insertRow('2026-03-09T12:00:00+00:00');

        $this->artisan('sync:telemetry:prune', ['--days' => 7])
            ->expectsOutputToContain('Removed 2 telemetry rows.')
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('sync_telemetry')->count());
    }

    public function test_the_prune_command_falls_back_to_the_configured_ttl(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');
        config(['sync.telemetry.ttl_days' => 1]);

        $this->insertRow('2026-03-08T12:00:00+00:00');
        $this->insertRow('2026-03-09T12:00:00+00:00');

        $this->artisan('sync:telemetry:prune')
            ->expectsOutputToContain('Removed 1 telemetry row.')
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('sync_telemetry')->count());
    }

    private function insertRow(string $occurredAt): void
    {
        DB::table('sync_telemetry')->insert([
            'occurred_at' => $occurredAt,
            'bucket_start' => Carbon::parse($occurredAt)->utc()->format('Y-m-d H:i:00'),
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
