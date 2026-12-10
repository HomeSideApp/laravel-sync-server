<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Resolvers;

use Carbon\CarbonInterface;
use HomeSide\SyncServer\Contracts\SyncConflictResolver;
use HomeSide\SyncServer\Data\SyncConflictContext;
use HomeSide\SyncServer\Data\SyncConflictResolution;

/**
 * Un resolver de "gana la última escritura", disponible pero NO registrado.
 *
 * Compara la versión que la escritura declara (`If-Unmodified-Since` o
 * `updated_at`) con el `updated_at` de la fila viva: si la entrante es más nueva
 * gana y se aplica, y si no, la escritura sigue siendo un `409` manual.
 *
 * Habilitarlo es una decisión de producto, no un valor por defecto, porque
 * sobrescribe en silencio el cambio que el otro dispositivo ya guardó: el usuario
 * de esa copia pierde su edición sin ver el conflicto y sin poder fusionarla. El
 * paquete entrega el mecanismo con el 409 manual como comportamiento y este
 * resolver existe sólo para que quien lo configure sepa exactamente qué acepta.
 *
 * Nota de encaje: el middleware de obsolescencia sólo consulta el resolver cuando
 * la fila viva es más nueva, así que registrarlo ahí nunca acepta nada. Sirve para
 * hosts que lo invoquen desde su propio camino de conflicto.
 */
final class LastWriteWinsResolver implements SyncConflictResolver
{
    /**
     * Aplica la escritura entrante sólo cuando es más nueva que la fila viva.
     *
     * @param  SyncConflictContext  $context  La fila viva, el payload entrante y la versión sobre la que se escribió.
     * @return SyncConflictResolution `accept()` cuando la versión entrante es más nueva, `reject()` en caso contrario.
     */
    public function resolve(SyncConflictContext $context): SyncConflictResolution
    {
        $incoming = $context->version;

        if ($incoming === null) {
            // Sin versión declarada no hay nada que comparar: se mantiene el
            // conflicto manual en vez de adivinar cuál escritura es más nueva.
            return SyncConflictResolution::reject();
        }

        $live = $context->model->getAttribute('updated_at');

        if (! $live instanceof CarbonInterface) {
            // Una fila sin marca de tiempo no tiene versión que perder.
            return SyncConflictResolution::accept();
        }

        return $incoming->greaterThan($live)
            ? SyncConflictResolution::accept()
            : SyncConflictResolution::reject();
    }
}
