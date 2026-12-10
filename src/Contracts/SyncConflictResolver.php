<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Contracts;

use HomeSide\SyncServer\Data\SyncConflictContext;
use HomeSide\SyncServer\Data\SyncConflictResolution;

/**
 * Contrato para una respuesta configurable a una escritura offline en conflicto.
 *
 * Un cliente offline edita una copia de una fila, encola la escritura y la empuja
 * más tarde. Cuando la versión desde la que editó está detrás de la fila viva, la
 * respuesta por defecto es `409 stale_write` con la fila viva, para que el usuario
 * resuelva el conflicto a mano. La app puede registrar un resolver por entidad
 * para responder ese conflicto automáticamente; por defecto no hay ninguno
 * registrado, así que una instalación que no opta por esto conserva el
 * comportamiento manual tal cual.
 *
 * Un resolver sólo ve una escritura que ya fue rechazada por obsoleta, y nunca se
 * le pregunta por una escritura sobre la versión actual de la fila.
 */
interface SyncConflictResolver
{
    /**
     * Decide en qué se convierte una escritura obsoleta.
     *
     * @param  SyncConflictContext  $context  La fila viva, el payload entrante y la versión sobre la que se escribió.
     * @return SyncConflictResolution Qué responder: conservar el conflicto, aplicar la escritura entrante o aplicar un payload fusionado.
     */
    public function resolve(SyncConflictContext $context): SyncConflictResolution;
}
