<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Streams;

use Closure;
use HomeSide\SyncServer\Contracts\SyncStream;
use HomeSide\SyncServer\Cursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;

/**
 * Stream de deltas sobre un modelo Eloquent.
 *
 * Resuelve lo que todos los streams repiten igual: la clave de orden
 * `(updated_at, id)`, la consulta keyset con una fila de más y los tombstones de
 * `onlyTrashed()`. La app sólo declara el modelo, el bucket, el alcance de
 * visibilidad y el resource.
 *
 * El alcance es un closure que recibe el builder y le agrega sus `where`, así una
 * fila que el llamador no puede ver nunca entra al feed: el paquete no conoce
 * políticas ni pertenencias.
 */
abstract class EloquentStream implements SyncStream
{
    /**
     * @param  class-string<Model>  $model  El modelo que respalda el bucket.
     * @param  (Closure(Builder): void)|null  $scope  El alcance de visibilidad, aplicado antes de paginar.
     */
    public function __construct(
        protected readonly string $model,
        protected readonly ?Closure $scope = null,
    ) {
        if (! is_a($this->model, Model::class, true)) {
            throw new InvalidArgumentException(sprintf(
                'The sync stream model [%s] must extend %s.',
                $this->model,
                Model::class,
            ));
        }
    }

    public function query(array $after, int $limit): iterable
    {
        return $this->page($after, $limit)->get();
    }

    public function deletedQuery(array $after, int $limit): iterable
    {
        // Un modelo sin soft deletes no conserva tombstones: el feed no puede
        // inventar una fila borrada que la tabla ya no tiene.
        if (! in_array(SoftDeletes::class, class_uses_recursive($this->model), true)) {
            return [];
        }

        return $this->page($after, $limit)->onlyTrashed()->get();
    }

    public function keyOf(Model $model): array
    {
        return Cursor::keyOf($model);
    }

    /**
     * La página keyset de este bucket, con el alcance ya aplicado.
     *
     * El predicado `(updated_at, id)` es el mismo que usa el resto del feed, y
     * `limit` llega con la fila extra que prueba si hay más.
     *
     * @param  array{t?: string, i?: string}  $after  La clave de la última fila emitida.
     * @return Builder<Model> La consulta lista para ejecutarse.
     */
    protected function page(array $after, int $limit): Builder
    {
        $model = $this->newModel();
        $query = $model->newQuery();

        if ($this->scope !== null) {
            ($this->scope)($query);
        }

        if ($after !== []) {
            $timestamp = (string) ($after['t'] ?? Cursor::INITIAL_TIMESTAMP);
            $id = (string) ($after['i'] ?? '');
            $keyName = $model->getKeyName();

            $query->where(function (Builder $nested) use ($timestamp, $id, $keyName): void {
                $nested->where('updated_at', '>', $timestamp)
                    ->orWhere(function (Builder $sameTimestamp) use ($timestamp, $id, $keyName): void {
                        $sameTimestamp->where('updated_at', '=', $timestamp)
                            ->where($keyName, '>', $id);
                    });
            });
        }

        return $query->orderBy('updated_at')->orderBy($model->getKeyName())->limit($limit);
    }

    /**
     * Una instancia vacía del modelo, para leer su tabla y su clave primaria.
     */
    protected function newModel(): Model
    {
        return new $this->model;
    }
}
