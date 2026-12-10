<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * El resource que describe la fila viva dentro del 409 de obsolescencia.
 */
final class WidgetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'updated_at' => $this->updated_at?->toDateTimeString(),
        ];
    }
}
