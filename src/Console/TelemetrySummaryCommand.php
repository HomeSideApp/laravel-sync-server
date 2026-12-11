<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Console;

use Carbon\CarbonImmutable;
use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use Illuminate\Console\Command;

/**
 * Muestra el resumen de telemetría de las últimas horas.
 *
 * Una fila por bucket y dirección: peticiones, operaciones, resultados, tasas y
 * clientes distintos. La última línea son los totales de la ventana.
 */
final class TelemetrySummaryCommand extends Command
{
    protected $signature = 'sync-telemetry
                            {--hours=24 : Ventana a resumir, en horas hacia atrás}';

    protected $description = 'Show aggregated sync telemetry for the recent window.';

    public function handle(SyncTelemetry $telemetry): int
    {
        $hours = max(1, (int) ($this->option('hours') ?? 24));
        $summary = $telemetry->summary(CarbonImmutable::now()->subHours($hours));

        $this->table(
            ['bucket', 'direction', 'requests', 'ops', 'applied', 'rejected', 'failed', 'conflicts', 'conflict rate', 'failure rate', 'clients'],
            array_map(static fn (array $bucket): array => [
                $bucket['bucket'],
                $bucket['direction'],
                $bucket['requests'],
                $bucket['operations'],
                $bucket['applied'],
                $bucket['rejected'],
                $bucket['failed'],
                $bucket['conflicts'],
                number_format((float) $bucket['conflict_rate'], 2),
                number_format((float) $bucket['failure_rate'], 2),
                $bucket['clients'],
            ], $summary['buckets']),
        );

        $totals = $summary['totals'];

        $this->line(sprintf(
            'Totals: %d requests, %d ops, %d applied, %d rejected, %d failed, %d conflicts, %d rows, conflict rate %s, failure rate %s, %d clients.',
            $totals['requests'],
            $totals['operations'],
            $totals['applied'],
            $totals['rejected'],
            $totals['failed'],
            $totals['conflicts'],
            $totals['rows'],
            number_format((float) $totals['conflict_rate'], 2),
            number_format((float) $totals['failure_rate'], 2),
            $totals['clients'],
        ));

        return self::SUCCESS;
    }
}
