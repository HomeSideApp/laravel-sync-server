<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Console;

use HomeSide\SyncServer\Replay\ReplayOperation;
use Illuminate\Console\Command;

/**
 * Purga las operaciones capturadas y las filas de auditoría más viejas que la
 * retención.
 *
 * Las dos tablas se purgan juntas a propósito: una operación capturada sin su
 * auditoría (o al revés) deja un replay sin rastro. La retención por defecto sale
 * de `sync.replay.ttl_days`; el host puede pisarla con `--days`.
 */
final class PruneReplayCommand extends Command
{
    protected $signature = 'sync:replay:prune
                            {--days= : Días a retener; por defecto sync.replay.ttl_days}';

    protected $description = 'Delete captured push operations and replay audit rows older than the configured retention.';

    public function handle(ReplayOperation $replay): int
    {
        $days = $this->option('days');

        $days = is_string($days) && $days !== ''
            ? max(0, (int) $days)
            : $replay->ttlDays();

        $operations = $replay->pruneOperations($days);
        $replays = $replay->pruneReplays($days);

        $this->info(sprintf(
            'Removed %d captured %s and %d replay audit %s.',
            $operations,
            $operations === 1 ? 'operation' : 'operations',
            $replays,
            $replays === 1 ? 'row' : 'rows',
        ));

        return self::SUCCESS;
    }
}
