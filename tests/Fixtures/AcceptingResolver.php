<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use HomeSide\SyncServer\Contracts\SyncConflictResolver;
use HomeSide\SyncServer\Data\SyncConflictContext;
use HomeSide\SyncServer\Data\SyncConflictResolution;

/**
 * Un resolver que acepta la escritura entrante, para probar que la app puede
 * habilitar esa política sin tocar el middleware.
 */
final class AcceptingResolver implements SyncConflictResolver
{
    public function resolve(SyncConflictContext $context): SyncConflictResolution
    {
        return SyncConflictResolution::accept();
    }
}
