<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Data;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lo que se le cuenta a un resolver sobre una escritura offline en conflicto.
 *
 * Lo arma el middleware que rechazó la escritura, en el servidor: lleva la fila
 * viva, el payload que mandó el dispositivo, la versión sobre la que escribió y
 * quién lo hizo. El resolver nunca consulta nada de eso, así que su respuesta no
 * se puede calcular sobre una fila distinta de la que se le mostró al cliente.
 */
final readonly class SyncConflictContext
{
    /**
     * Crea un contexto de conflicto inmutable.
     *
     * @param  string  $entityKey  La clave de registro de la entidad protegida (`list_item`).
     * @param  Model  $model  La fila viva contra la que se rechazó la escritura.
     * @param  array<string, mixed>  $payload  El payload entrante, tal como lo mandó el dispositivo.
     * @param  Carbon|null  $version  La versión sobre la que se escribió, o null cuando no mandó ninguna.
     * @param  string|null  $operationId  La Idempotency-Key del cliente para esta escritura, cuando la mandó.
     * @param  Model|null  $user  El llamador dueño de la escritura.
     */
    public function __construct(
        public string $entityKey,
        public Model $model,
        public array $payload,
        public ?Carbon $version,
        public ?string $operationId,
        public ?Model $user,
    ) {}
}
