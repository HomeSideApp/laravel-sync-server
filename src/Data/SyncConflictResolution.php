<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Data;

/**
 * Qué hace el servidor con una escritura obsoleta después de que un resolver respondió.
 *
 * `reject()` conserva el 409 que el cliente ya conoce, `accept()` deja pasar la
 * escritura entrante, y `accepted()` la deja pasar con el payload que el resolver
 * fusionó encima. Un merge sin payload es lo mismo que un accept.
 */
final readonly class SyncConflictResolution
{
    /**
     * Crea una resolución inmutable.
     *
     * @param  SyncConflictDecision  $decision  Qué hacer con la escritura.
     * @param  array<string, mixed>|null  $mergedPayload  El payload a fusionar sobre el entrante, cuando la decisión es `Merge`.
     */
    private function __construct(
        public SyncConflictDecision $decision,
        public ?array $mergedPayload = null,
    ) {}

    /**
     * Conserva el conflicto: la escritura sigue siendo un `409 stale_write` resuelto a mano.
     */
    public static function reject(): self
    {
        return new self(SyncConflictDecision::Reject);
    }

    /**
     * Aplica la escritura entrante sobre la fila viva.
     */
    public static function accept(): self
    {
        return new self(SyncConflictDecision::Accept);
    }

    /**
     * Aplica un payload que el resolver fusionó sobre el entrante.
     *
     * @param  array<string, mixed>  $mergedPayload  Las claves de entrada que reemplazan a las del payload entrante.
     */
    public static function accepted(array $mergedPayload): self
    {
        return new self(SyncConflictDecision::Merge, $mergedPayload);
    }
}
