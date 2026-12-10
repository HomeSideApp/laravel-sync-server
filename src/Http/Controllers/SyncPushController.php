<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Http\Controllers;

use HomeSide\SyncServer\PushOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Vacía el outbox del dispositivo: una petición idempotente lleva las escrituras
 * encoladas y responde un resultado por operación, en el orden en que el
 * dispositivo las mandó.
 *
 * El controlador sólo valida el sobre del lote. El verbo y el path se dejan
 * sueltos a propósito: una operación que nombra una ruta fuera de la allowlist
 * tiene que responder `rejected` por su cuenta sin detener al resto del lote. El
 * techo de operaciones es una regla de la petición completa, y la aplica el motor
 * con un 422.
 */
final class SyncPushController
{
    public function __construct(
        private readonly PushOperations $push,
    ) {}

    /**
     * Re-despacha cada operación encolada y reporta qué respondió cada una.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['required', 'array'],
            'operations.*.op_id' => ['required', 'string', 'max:255'],
            'operations.*.idempotency_key' => ['required', 'string', 'max:255'],
            'operations.*.method' => ['required', 'string', 'max:16'],
            'operations.*.path' => ['required', 'string', 'max:2048'],
            'operations.*.body' => ['sometimes', 'nullable', 'array'],
        ]);

        /** @var array<int, array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}> $operations */
        $operations = array_values($validated['operations']);

        return response()->json([
            'data' => [
                'results' => $this->push->execute($request, $operations),
            ],
        ]);
    }
}
