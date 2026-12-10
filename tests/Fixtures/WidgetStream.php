<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Closure;
use HomeSide\SyncServer\Streams\EloquentStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Un stream realista: bucketea un modelo y sólo declara nombre, alcance y
 * resource, que es lo que la app tendría que escribir.
 */
final class WidgetStream extends EloquentStream
{
    /**
     * @param  Closure(Builder): void|null  $scope
     */
    public function __construct(
        private readonly string $bucket = 'widgets',
        ?Closure $scope = null,
    ) {
        parent::__construct(Widget::class, $scope);
    }

    public function name(): string
    {
        return $this->bucket;
    }

    public function resource($model, Request $request): mixed
    {
        return [
            'id' => (string) $model->getKey(),
            'name' => $model->name,
            'updated_at' => $model->updated_at?->toDateTimeString(),
        ];
    }
}
