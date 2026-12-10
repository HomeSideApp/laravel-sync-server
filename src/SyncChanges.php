<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use HomeSide\SyncServer\Contracts\SyncStream;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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
     */
    public function __construct(iterable $streams)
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
     * El techo configurado de filas por página.
     */
    private function maxLimit(): int
    {
        return max(1, (int) config('sync.changes.max_limit', self::MAX_LIMIT));
    }
}
