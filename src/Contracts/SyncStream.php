<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Contrato de un stream del feed de deltas.
 *
 * Un stream es un bucket: un conjunto de filas que comparten visibilidad y
 * serialización, por ejemplo 'lists' o 'list_items'. El motor los consulta a
 * todos con la misma clave de orden `(updated_at, id)`, mezcla las páginas en PHP
 * y recorta; el stream sólo tiene que saber consultar su propia tabla.
 *
 * La app implementa este contrato (o extiende el stream Eloquent que trae el
 * paquete) y lo declara en `config('sync.changes.streams')`.
 */
interface SyncStream
{
    /**
     * El nombre del bucket con el que se publican sus filas (`lists`).
     */
    public function name(): string;

    /**
     * La página de filas vivas posteriores a la clave dada.
     *
     * @param  array{t?: string, i?: string}  $after  La clave `(updated_at, id)` de la última fila emitida, o [] al inicio.
     * @param  int  $limit  El máximo de filas a devolver; el motor pide una de más.
     * @return iterable<int, Model> Las filas en orden ascendente por `(updated_at, id)`.
     */
    public function query(array $after, int $limit): iterable;

    /**
     * El payload con el que se publica una fila de este bucket.
     *
     * @param  Model  $model  La fila a serializar.
     * @param  Request  $request  La petición del cliente, para resources que dependen de quién pregunta.
     * @return mixed El payload de la fila.
     */
    public function resource($model, Request $request): mixed;

    /**
     * La página de tombstones posteriores a la clave dada.
     *
     * Devuelve las filas borradas (lo que el paquete Eloquent hace, porque el
     * cursor necesita su `updated_at`) o directamente sus ids. Un id suelto no
     * trae versión, así que ese stream pagina sus tombstones por la posición del
     * cursor; devolver las filas es lo que mantiene el cursor exacto.
     *
     * @param  array{t?: string, i?: string}  $after  La clave `(updated_at, id)` de la última fila emitida, o [] al inicio.
     * @param  int  $limit  El máximo de tombstones a devolver; el motor pide uno de más.
     * @return iterable<int, Model|int|string> Los tombstones en orden ascendente por `(updated_at, id)`.
     */
    public function deletedQuery(array $after, int $limit): iterable;

    /**
     * La clave de orden de una fila del stream.
     *
     * @param  Model  $model  La fila.
     * @return array{t: string, i: string} `updated_at` en formato de base de datos y el id como string.
     */
    public function keyOf(Model $model): array;
}
