<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Data\SyncConflictContext;
use HomeSide\SyncServer\Data\SyncConflictDecision;
use HomeSide\SyncServer\Resolvers\LastWriteWinsResolver;
use HomeSide\SyncServer\Tests\Fixtures\Widget;
use Illuminate\Support\Carbon;

final class LastWriteWinsResolverTest extends TestCase
{
    public function test_a_newer_incoming_version_wins(): void
    {
        $resolution = $this->resolver()->resolve($this->context('2026-01-01 11:00:00'));

        $this->assertSame(SyncConflictDecision::Accept, $resolution->decision);
    }

    public function test_an_older_incoming_version_loses(): void
    {
        $resolution = $this->resolver()->resolve($this->context('2026-01-01 09:00:00'));

        $this->assertSame(SyncConflictDecision::Reject, $resolution->decision);
    }

    public function test_a_write_without_a_version_keeps_the_manual_conflict(): void
    {
        $resolution = $this->resolver()->resolve($this->context(null));

        $this->assertSame(SyncConflictDecision::Reject, $resolution->decision);
    }

    public function test_a_row_without_a_timestamp_has_no_version_to_lose(): void
    {
        $resolution = $this->resolver()->resolve(new SyncConflictContext(
            entityKey: 'widget',
            model: new Widget(['name' => 'live name']),
            payload: [],
            version: Carbon::parse('2026-01-01 09:00:00'),
            operationId: null,
            user: null,
        ));

        $this->assertSame(SyncConflictDecision::Accept, $resolution->decision);
    }

    private function resolver(): LastWriteWinsResolver
    {
        return new LastWriteWinsResolver;
    }

    private function context(?string $version): SyncConflictContext
    {
        $live = new Widget(['name' => 'live name']);
        $live->updated_at = Carbon::parse('2026-01-01 10:00:00');

        return new SyncConflictContext(
            entityKey: 'widget',
            model: $live,
            payload: ['name' => 'device name'],
            version: $version === null ? null : Carbon::parse($version),
            operationId: 'operation-key',
            user: null,
        );
    }
}
