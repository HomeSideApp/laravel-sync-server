<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use HomeSide\SyncServer\Contracts\SyncConflictResolver;
use HomeSide\SyncServer\Data\SyncConflictContext;
use HomeSide\SyncServer\Data\SyncConflictResolution;

/**
 * Un resolver que fusiona claves sobre la escritura entrante.
 */
final class MergingResolver implements SyncConflictResolver
{
    public function resolve(SyncConflictContext $context): SyncConflictResolution
    {
        return SyncConflictResolution::accepted(['name' => 'merged']);
    }
}
