<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Http\Controllers;

use HomeSide\SyncServer\SyncChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sirve el feed de deltas que consume el outbox del dispositivo.
 *
 * El controlador es delgado a propósito: valida el sobre de la query, resuelve el
 * límite configurado y delega en el motor. Un cursor que no decodifica es un
 * error de validación del motor (`since` -> 422), nunca un feed desde cero.
 */
final class SyncChangesController
{
    public function __construct(
        private readonly SyncChanges $changes,
    ) {}

    /**
     * Devuelve toda fila visible que cambió después del cursor opaco dado.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => ['sometimes', 'nullable', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1'],
        ]);

        $since = $validated['since'] ?? null;
        $limit = isset($validated['limit'])
            ? (int) $validated['limit']
            : max(1, (int) config('sync.changes.limit', SyncChanges::DEFAULT_LIMIT));

        return response()->json([
            'data' => $this->changes->execute($request, is_string($since) ? $since : null, $limit),
        ]);
    }
}
