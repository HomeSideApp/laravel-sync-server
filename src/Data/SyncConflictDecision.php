<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Data;

/**
 * Las tres respuestas que puede dar un resolver de conflictos.
 *
 * `Reject` es el comportamiento por defecto y no necesita resolver: la escritura
 * sigue siendo un `409 stale_write` que el usuario resuelve a mano. `Accept`
 * aplica la escritura entrante sobre la fila viva. `Merge` aplica el payload que
 * armó el resolver.
 */
enum SyncConflictDecision: string
{
    case Reject = 'reject';
    case Accept = 'accept';
    case Merge = 'merge';
}
