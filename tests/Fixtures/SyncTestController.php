<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Los endpoints que el lote re-despacha: cada uno responde el status que el
 * motor tiene que clasificar.
 */
final class SyncTestController
{
    public static int $calls = 0;

    public static int $unlistedCalls = 0;

    public function applied(Request $request): JsonResponse
    {
        self::$calls++;

        return response()->json(['applied' => true, 'name' => $request->input('name')], 201);
    }

    public function conflict(): JsonResponse
    {
        return response()->json(['message' => 'Conflict.', 'code' => 'conflict'], 409);
    }

    public function rejected(): JsonResponse
    {
        return response()->json(['message' => 'Invalid.', 'code' => 'validation_failed'], 422);
    }

    public function failed(): JsonResponse
    {
        return response()->json(['message' => 'Server error.', 'code' => 'server_error'], 500);
    }

    public function echo(Request $request): JsonResponse
    {
        return response()->json([
            'authorization' => $request->header('Authorization'),
            'idempotency_key' => $request->header('Idempotency-Key'),
            'if_unmodified_since' => $request->header('If-Unmodified-Since'),
        ]);
    }

    public function unlisted(): JsonResponse
    {
        self::$unlistedCalls++;

        return response()->json(['reached' => true]);
    }

    public static function reset(): void
    {
        self::$calls = 0;
        self::$unlistedCalls = 0;
    }
}
