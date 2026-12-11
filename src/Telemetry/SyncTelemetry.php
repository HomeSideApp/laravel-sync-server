<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Telemetry;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Registra y agrega la telemetría de sincronización.
 *
 * Una fila por petición: cuántas operaciones o filas movió, cómo terminaron y
 * cuánto tardó. Es barato a propósito — el detalle operación por operación vive
 * en el dispositivo, no acá.
 *
 * La regla que manda sobre todo lo demás: la telemetría NUNCA rompe la
 * sincronización. Cada escritura está envuelta; si la tabla no existe o la base
 * falla, se reporta la excepción y el push o el pull siguen su camino. Por eso
 * también está apagada por defecto: prenderla es una decisión de observabilidad
 * del host, no un requisito del protocolo.
 *
 * El resumen se agrega en PHP sobre filas ya agrupadas por el motor, así que no
 * usa funciones de fecha de ningún motor (sqlite y mysql incluidos) y el mismo
 * `bucket_start` se puede re-cortar a otro tamaño de bucket al leer.
 */
final class SyncTelemetry
{
    public const string TABLE = 'sync_telemetry';

    public const int DEFAULT_TTL_DAYS = 7;

    public const int DEFAULT_BUCKET_MINUTES = 5;

    /**
     * @param  bool  $enabled  Si se registra algo; apagado por defecto.
     * @param  int  $ttlDays  Retención por defecto del comando de purga.
     * @param  int  $bucketMinutes  Ancho del bucket de agregación por defecto.
     */
    public function __construct(
        private readonly bool $enabled = false,
        private readonly int $ttlDays = self::DEFAULT_TTL_DAYS,
        private readonly int $bucketMinutes = self::DEFAULT_BUCKET_MINUTES,
    ) {}

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function ttlDays(): int
    {
        return max(1, $this->ttlDays);
    }

    public function bucketMinutes(): int
    {
        return max(1, $this->bucketMinutes);
    }

    /**
     * Registra una petición de push con el resultado del lote.
     *
     * @param  string|null  $clientHash  sha256 del id del llamador, o null cuando no hay identidad.
     * @param  int  $operations  Operaciones del lote.
     * @param  int  $applied  Operaciones aplicadas (2xx).
     * @param  int  $rejected  Operaciones rechazadas (4xx que no son conflicto).
     * @param  int  $failed  Operaciones fallidas (5xx o excepción).
     * @param  int  $conflicts  Operaciones que respondieron conflicto (409).
     * @param  int  $durationMs  Duración del lote en milisegundos.
     */
    public function recordPush(?string $clientHash, int $operations, int $applied, int $rejected, int $failed, int $conflicts, int $durationMs): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->write([
            'direction' => 'push',
            'client_hash' => $clientHash,
            'operations' => max(0, $operations),
            'applied' => max(0, $applied),
            'rejected' => max(0, $rejected),
            'failed' => max(0, $failed),
            'conflicts' => max(0, $conflicts),
            'rows' => 0,
            'duration_ms' => max(0, $durationMs),
            'status' => $this->pushStatus($operations, $applied, $failed),
        ]);
    }

    /**
     * Registra una petición de pull.
     *
     * `$hasMore` viaja en la firma porque describe la página que se sirvió, pero
     * el esquema no guarda una columna para eso: el bucket sólo acumula filas
     * emitidas, tiempo y estado.
     *
     * @param  string|null  $clientHash  sha256 del id del llamador, o null cuando no hay identidad.
     * @param  int  $rows  Filas emitidas en `changes`.
     * @param  bool  $hasMore  Si la página dejó más filas para el siguiente cursor.
     * @param  int  $durationMs  Duración de la página en milisegundos.
     * @param  bool  $validationError  Si la petición murió con un error de validación.
     */
    public function recordPull(?string $clientHash, int $rows, bool $hasMore, int $durationMs, bool $validationError = false): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->write([
            'direction' => 'pull',
            'client_hash' => $clientHash,
            'operations' => 0,
            'applied' => 0,
            'rejected' => 0,
            'failed' => 0,
            'conflicts' => 0,
            'rows' => max(0, $rows),
            'duration_ms' => max(0, $durationMs),
            'status' => $validationError ? 'validation_error' : 'ok',
        ]);
    }

    /**
     * Agrega las filas registradas desde `$since` por bucket y dirección.
     *
     * El corte del bucket se recalcula acá, así que pedir un ancho distinto al
     * configurado re-agrupa filas ya registradas en vez de mentir con el
     * `bucket_start` guardado. Los totales suman ambas direcciones.
     *
     * `conflict_rate` es conflictos sobre operaciones; `failure_rate` es
     * rechazadas + fallidas + errores de validación sobre operaciones (o sobre
     * peticiones cuando el bucket no movió operaciones, que es el caso de un
     * pull). Las dos tasas son 0.0 cuando el denominador es cero.
     *
     * @param  CarbonImmutable  $since  Desde cuándo agregar; se compara contra `occurred_at`.
     * @param  int|null  $bucketMinutes  Ancho del bucket, o null para el configurado.
     * @return array{buckets: array<int, array<string, mixed>>, totals: array<string, mixed>} El resumen y sus totales.
     */
    public function summary(CarbonImmutable $since, ?int $bucketMinutes = null): array
    {
        $bucketMinutes = max(1, $bucketMinutes ?? $this->bucketMinutes());
        $empty = ['buckets' => [], 'totals' => $this->metrics($this->emptyCounters(), 0, 0)];

        try {
            if (! Schema::hasTable(self::TABLE)) {
                return $empty;
            }

            // `rows` es palabra reservada en mysql 8, así que la columna se
            // envuelve con la gramática del motor en vez de escribir SQL a mano.
            $rowsColumn = DB::connection()->getQueryGrammar()->wrap('rows');

            $rows = DB::table(self::TABLE)
                ->where('occurred_at', '>=', $since->utc()->toIso8601String())
                ->groupBy('bucket_start', 'direction', 'client_hash', 'status')
                ->select(['bucket_start', 'direction', 'client_hash', 'status'])
                ->selectRaw(sprintf(
                    'count(*) as requests,
                     coalesce(sum(operations), 0) as operations,
                     coalesce(sum(applied), 0) as applied,
                     coalesce(sum(rejected), 0) as rejected,
                     coalesce(sum(failed), 0) as failed,
                     coalesce(sum(conflicts), 0) as conflicts,
                     coalesce(sum(%s), 0) as rows_emitted',
                    $rowsColumn,
                ))
                ->get();
        } catch (Throwable $exception) {
            report($exception);

            return $empty;
        }

        /** @var array<string, array<string, int|string>> $counters */
        $counters = [];
        /** @var array<string, array<string, true>> $clients */
        $clients = [];
        /** @var array<string, int> $validationErrors */
        $validationErrors = [];

        foreach ($rows as $row) {
            $bucket = $this->bucketStart(
                CarbonImmutable::parse((string) $row->bucket_start, 'UTC'),
                $bucketMinutes,
            )->toIso8601String();

            $direction = (string) $row->direction;
            $key = $bucket.'|'.$direction;

            $counters[$key] ??= ['bucket' => $bucket, 'direction' => $direction] + $this->emptyCounters();
            $counters[$key]['requests'] += (int) $row->requests;
            $counters[$key]['operations'] += (int) $row->operations;
            $counters[$key]['applied'] += (int) $row->applied;
            $counters[$key]['rejected'] += (int) $row->rejected;
            $counters[$key]['failed'] += (int) $row->failed;
            $counters[$key]['conflicts'] += (int) $row->conflicts;
            $counters[$key]['rows'] += (int) $row->rows_emitted;

            if ($row->client_hash !== null) {
                $clients[$key][(string) $row->client_hash] = true;
            }

            if ((string) $row->status === 'validation_error') {
                $validationErrors[$key] = ($validationErrors[$key] ?? 0) + (int) $row->requests;
            }
        }

        $totals = $this->emptyCounters();
        $totalClients = [];

        $buckets = [];

        foreach ($counters as $key => $bucket) {
            $buckets[] = [
                'bucket' => (string) $bucket['bucket'],
                'direction' => (string) $bucket['direction'],
            ] + $this->metrics(
                $this->countersOf($bucket),
                count($clients[$key] ?? []),
                $validationErrors[$key] ?? 0,
            );

            foreach ($this->countersOf($bucket) as $field => $value) {
                $totals[$field] += $value;
            }

            $totalClients += $clients[$key] ?? [];
        }

        usort($buckets, static fn (array $left, array $right): int => [
            $left['bucket'],
            $left['direction'],
        ] <=> [
            $right['bucket'],
            $right['direction'],
        ]);

        return [
            'buckets' => $buckets,
            'totals' => $this->metrics($totals, count($totalClients), array_sum($validationErrors)),
        ];
    }

    /**
     * Borra las filas más viejas que la retención pedida.
     *
     * La comparación es de cadenas ISO-8601 UTC, que ordenan igual que el
     * tiempo, así que no hace falta ninguna función de fecha del motor.
     *
     * @param  int  $days  Días de retención; 0 borra todo lo anterior a ahora.
     * @return int La cantidad de filas borradas.
     */
    public function prune(int $days): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }

        $cutoff = CarbonImmutable::now()->utc()->subDays(max(0, $days))->toIso8601String();

        return (int) DB::table(self::TABLE)->where('occurred_at', '<', $cutoff)->delete();
    }

    /**
     * Inserta la fila con su momento y su bucket ya resueltos.
     *
     * @param  array<string, mixed>  $row  La fila salvo `occurred_at` y `bucket_start`.
     */
    private function write(array $row): void
    {
        $now = CarbonImmutable::now();

        try {
            DB::table(self::TABLE)->insert($row + [
                'occurred_at' => $now->utc()->toIso8601String(),
                'bucket_start' => $this->bucketStart($now, $this->bucketMinutes())->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $exception) {
            // Telemetría nunca rompe sync: se reporta y la petición sigue.
            report($exception);
        }
    }

    /**
     * Deriva el estado de un push de sus resultados.
     *
     * @param  int  $operations  Operaciones del lote.
     * @param  int  $applied  Operaciones aplicadas.
     * @param  int  $failed  Operaciones fallidas.
     * @return string `ok`, `partial` o `unavailable`.
     */
    private function pushStatus(int $operations, int $applied, int $failed): string
    {
        return match (true) {
            $operations <= 0 => 'ok',
            $failed >= $operations => 'unavailable',
            $applied >= $operations => 'ok',
            default => 'partial',
        };
    }

    /**
     * Recorta un instante al inicio de su bucket, en UTC.
     *
     * @param  CarbonImmutable  $at  El instante a recortar.
     * @param  int  $bucketMinutes  Ancho del bucket en minutos.
     * @return CarbonImmutable El inicio del bucket, en UTC.
     */
    private function bucketStart(CarbonImmutable $at, int $bucketMinutes): CarbonImmutable
    {
        $seconds = max(1, $bucketMinutes) * 60;
        $floored = (int) (floor($at->getTimestamp() / $seconds) * $seconds);

        return CarbonImmutable::createFromTimestamp($floored, 'UTC');
    }

    /**
     * @return array{requests: int, operations: int, applied: int, rejected: int, failed: int, conflicts: int, rows: int}
     */
    private function emptyCounters(): array
    {
        return [
            'requests' => 0,
            'operations' => 0,
            'applied' => 0,
            'rejected' => 0,
            'failed' => 0,
            'conflicts' => 0,
            'rows' => 0,
        ];
    }

    /**
     * @param  array<string, int|string>  $bucket  Un bucket acumulado.
     * @return array{requests: int, operations: int, applied: int, rejected: int, failed: int, conflicts: int, rows: int}
     */
    private function countersOf(array $bucket): array
    {
        $counters = $this->emptyCounters();

        foreach ($counters as $field => $value) {
            $counters[$field] = (int) ($bucket[$field] ?? $value);
        }

        return $counters;
    }

    /**
     * Agrega las tasas derivadas a un acumulado.
     *
     * @param  array{requests: int, operations: int, applied: int, rejected: int, failed: int, conflicts: int, rows: int}  $counters
     * @param  int  $clients  Clientes distintos del bucket.
     * @param  int  $validationErrors  Pulls con error de validación.
     * @return array<string, int|float> El acumulado con sus tasas.
     */
    private function metrics(array $counters, int $clients, int $validationErrors): array
    {
        $operations = $counters['operations'];
        $failures = $counters['rejected'] + $counters['failed'] + $validationErrors;
        // Un push se mide en operaciones; un pull no mueve operaciones, así que
        // su tasa de fallo se mide sobre peticiones.
        $denominator = $operations > 0 ? $operations : $counters['requests'];

        return [
            'requests' => $counters['requests'],
            'operations' => $operations,
            'applied' => $counters['applied'],
            'rejected' => $counters['rejected'],
            'failed' => $counters['failed'],
            'conflicts' => $counters['conflicts'],
            'rows' => $counters['rows'],
            'conflict_rate' => $operations > 0 ? (float) $counters['conflicts'] / $operations : 0.0,
            'failure_rate' => $denominator > 0 ? (float) $failures / $denominator : 0.0,
            'clients' => $clients,
        ];
    }
}
