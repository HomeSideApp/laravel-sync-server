<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use HomeSide\SyncServer\Contracts\SyncStream;
use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Construye una página del feed de deltas offline.
 *
 * Cada stream se consulta con el mismo predicado keyset `(updated_at, id)` y se
 * ordena igual, así que no hace falta un UNION entre tablas. Las páginas por
 * stream se mezclan en PHP, se ordenan por la misma clave y se recortan al límite
 * pedido; el cursor es la clave de la última fila emitida. Los tombstones viajan
 * en `deleted.<bucket>` y quedan fuera de `changes`.
 *
 * Los streams se inyectan (el provider los arma desde
 * `config('sync.changes.streams')`), así que el motor no conoce ninguna entidad
 * de la app.
 */
final class SyncChanges
{
    public const int DEFAULT_LIMIT = 500;

    public const int MAX_LIMIT = 500;

    /**
     * @var array<int, SyncStream>
     */
    private readonly array $streams;

    /**
     * @param  iterable<SyncStream>  $streams  Los buckets que forman el feed.
     * @param  SyncTelemetry|null  $telemetry  La telemetría que registra la página; null no registra nada.
     */
    public function __construct(iterable $streams, private readonly ?SyncTelemetry $telemetry = null)
    {
        $streams = is_array($streams) ? $streams : iterator_to_array($streams, false);

        foreach ($streams as $stream) {
            if (! $stream instanceof SyncStream) {
                throw new InvalidArgumentException(sprintf(
                    'Every sync stream must implement %s.',
                    SyncStream::class,
                ));
            }
        }

        $this->streams = array_values($streams);
    }

    /**
     * Arma la página de deltas para el llamador de la petición.
     *
     * @param  Request  $request  La petición entrante, usada para serializar los resources.
     * @param  string|null  $since  El cursor opaco desde el que continuar, o null para el estado inicial.
     * @param  int  $limit  El máximo de filas a emitir; se recorta entre 1 y `changes.max_limit`.
     * @return array{cursor: string, has_more: bool, changes: array<string, array<int, mixed>>, deleted: array<string, array<int, string>>} La página de deltas.
     *
     * @throws ValidationException Cuando el cursor no se puede decodificar.
     */
    public function execute(Request $request, ?string $since, int $limit): array
    {
        $clientHash = $this->clientHash($request);
        $startedAt = microtime(true);

        try {
            $page = $this->page($request, $since, $limit);
        } catch (ValidationException $exception) {
            // Se registra antes de re-lanzar: un cursor inválido sigue siendo un
            // 422 para el cliente, y la telemetría no se lo come.
            $this->telemetry?->recordPull($clientHash, 0, false, $this->elapsedMs($startedAt), true);

            throw $exception;
        }

        $this->telemetry?->recordPull(
            $clientHash,
            $this->countRows($page['changes']),
            (bool) $page['has_more'],
            $this->elapsedMs($startedAt),
        );

        return $page;
    }

    /**
     * Consulta los streams y arma la página.
     *
     * @param  Request  $request  La petición entrante, usada para serializar los resources.
     * @param  string|null  $since  El cursor opaco desde el que continuar, o null para el estado inicial.
     * @param  int  $limit  El máximo de filas a emitir; se recorta entre 1 y `changes.max_limit`.
     * @return array{cursor: string, has_more: bool, changes: array<string, array<int, mixed>>, deleted: array<string, array<int, string>>} La página de deltas.
     *
     * @throws ValidationException Cuando el cursor no se puede decodificar.
     */
    private function page(Request $request, ?string $since, int $limit): array
    {
        $after = null;

        if ($since !== null) {
            $after = Cursor::decode($since);

            if ($after === null) {
                throw ValidationException::withMessages(['since' => 'The given sync cursor is not valid.']);
            }
        }

        $limit = min(max($limit, 1), $this->maxLimit());
        $fetchLimit = $limit + 1;

        $entries = [];
        $buckets = [];

        foreach ($this->streams as $stream) {
            $bucket = $stream->name();
            $buckets[$bucket] = true;

            foreach ($stream->query($after ?? [], $fetchLimit) as $model) {
                $entries[] = [
                    'key' => $stream->keyOf($model),
                    'bucket' => $bucket,
                    'kind' => 'changes',
                    'model' => $model,
                    'stream' => $stream,
                ];
            }

            foreach ($stream->deletedQuery($after ?? [], $fetchLimit) as $tombstone) {
                $entries[] = [
                    'key' => $tombstone instanceof Model
                        ? $stream->keyOf($tombstone)
                        : ['t' => (string) ($after['t'] ?? Cursor::INITIAL_TIMESTAMP), 'i' => (string) $tombstone],
                    'bucket' => $bucket,
                    'kind' => 'deleted',
                    'model' => $tombstone,
                    'stream' => $stream,
                ];
            }
        }

        usort($entries, static fn (array $left, array $right): int => [
            $left['key']['t'],
            $left['key']['i'],
        ] <=> [
            $right['key']['t'],
            $right['key']['i'],
        ]);

        $hasMore = count($entries) > $limit;
        $emitted = array_slice($entries, 0, $limit);
        $last = $emitted === [] ? null : $emitted[array_key_last($emitted)];

        // Todos los buckets aparecen siempre, aunque la página no traiga filas
        // suyas: el cliente puede leer `changes.lists` sin comprobar la clave.
        $changes = [];
        $deleted = [];

        foreach (array_keys($buckets) as $bucket) {
            $changes[$bucket] = [];
            $deleted[$bucket] = [];
        }

        foreach ($emitted as $entry) {
            if ($entry['kind'] === 'changes') {
                $changes[$entry['bucket']][] = $entry['stream']->resource($entry['model'], $request);

                continue;
            }

            $deleted[$entry['bucket']][] = $entry['model'] instanceof Model
                ? (string) $entry['model']->getKey()
                : (string) $entry['model'];
        }

        return [
            'cursor' => $last === null
                ? ($since ?? Cursor::encode(Cursor::initial()))
                : Cursor::encode($last['key']),
            'has_more' => $hasMore,
            'changes' => $changes,
            'deleted' => $deleted,
        ];
    }

    /**
     * El total de filas emitidas en `changes`, sumando todos los buckets.
     *
     * @param  array<string, array<int, mixed>>  $changes  Las filas emitidas por bucket.
     * @return int Cuántas filas se emitieron.
     */
    private function countRows(array $changes): int
    {
        $rows = 0;

        foreach ($changes as $bucket) {
            $rows += count($bucket);
        }

        return $rows;
    }

    /**
     * El hash con el que se identifica al llamador en la telemetría.
     *
     * Resolver la identidad puede tocar la base (el guard), así que un fallo se
     * reporta y devuelve null: la telemetría no puede romper el pull. Cuando la
     * telemetría está apagada ni siquiera se resuelve.
     *
     * @param  Request  $request  La petición de la página.
     * @return string|null sha256 del id del llamador, o null cuando no hay identidad.
     */
    private function clientHash(Request $request): ?string
    {
        if ($this->telemetry === null || ! $this->telemetry->enabled()) {
            return null;
        }

        try {
            $user = $request->user();
            $id = $user === null ? null : $user->getAuthIdentifier();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $id === null ? null : hash('sha256', (string) $id);
    }

    /**
     * La duración transcurrida en milisegundos enteros.
     *
     * @param  float  $startedAt  El `microtime(true)` del arranque.
     * @return int Milisegundos enteros.
     */
    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * El techo configurado de filas por página.
     */
    private function maxLimit(): int
    {
        return max(1, (int) config('sync.changes.max_limit', self::MAX_LIMIT));
    }
}
