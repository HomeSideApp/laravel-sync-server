<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Console;

use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use Illuminate\Console\Command;

/**
 * Purga las filas de telemetría más viejas que la retención.
 *
 * La retención por defecto sale de `sync.telemetry.ttl_days`; el host puede
 * pisarla para una corrida puntual con `--days`.
 */
final class PruneTelemetryCommand extends Command
{
    protected $signature = 'sync:telemetry:prune
                            {--days= : Días a retener; por defecto sync.telemetry.ttl_days}';

    protected $description = 'Delete sync telemetry rows older than the configured retention.';

    public function handle(SyncTelemetry $telemetry): int
    {
        $days = $this->option('days');

        $days = is_string($days) && $days !== ''
            ? max(0, (int) $days)
            : $telemetry->ttlDays();

        $removed = $telemetry->prune($days);

        $this->info(sprintf(
            'Removed %d telemetry %s.',
            $removed,
            $removed === 1 ? 'row' : 'rows',
        ));

        return self::SUCCESS;
    }
}
