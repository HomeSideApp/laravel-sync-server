<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Replay;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Guarda el desenlace de cada operación de un push.
 *
 * Una fila por operación: qué pidió el dispositivo (verbo, path, clave de
 * idempotencia, cuerpo recortado), cómo terminó (estado, código, respuesta
 * recortada) y de qué lote salió. Es lo que después lee `ReplayOperation` para
 * mostrar o re-despachar una operación.
 *
 * La regla que manda sobre todo lo demás: capturar NUNCA rompe el push. La
 * escritura está envuelta; una tabla ausente o una base caída se reportan por el
 * canal de excepciones y el lote responde igual. Por eso también está apagado por
 * defecto: guarda cuerpos de usuario, y encenderlo es una decisión de privacidad
 * del host, no un requisito del protocolo.
 */
final class PushOperationRecorder
{
    public const string TABLE = 'sync_push_operations';

    public const int DEFAULT_MAX_BYTES = 16384;

    /**
     * @param  bool  $capture  Si se guarda algo; apagado por defecto.
     * @param  int  $maxBytes  Techo de bytes de los cuerpos y las respuestas guardadas.
     */
    public function __construct(
        private readonly bool $capture = false,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {}

    public function enabled(): bool
    {
        return $this->capture;
    }

    public function maxBytes(): int
    {
        return max(1, $this->maxBytes);
    }

    /**
     * Guarda una fila por cada operación del lote, emparejada con su resultado.
     *
     * El emparejamiento es por posición porque `PushOperations` devuelve un
     * resultado por operación en el orden de la petición.
     *
     * @param  string  $batchId  El uuid del lote, compartido por todas sus filas.
     * @param  string|null  $clientHash  sha256 del id del llamador, o null cuando no hay identidad.
     * @param  array<int, array{op_id: string, method: string, path: string, idempotency_key: string, body?: mixed}>  $operations  Las operaciones encoladas.
     * @param  array<int, array{op_id: string, status: string, status_code: int, body: mixed}>  $results  Sus desenlaces, en el mismo orden.
     */
    public function recordBatch(string $batchId, ?string $clientHash, array $operations, array $results): void
    {
        if (! $this->enabled()) {
            return;
        }

        $occurredAt = CarbonImmutable::now()->utc()->toIso8601String();
        $rows = [];

        foreach ($results as $index => $result) {
            $operation = $operations[$index] ?? null;

            if (! is_array($operation)) {
                continue;
            }

            $rows[] = [
                'batch_id' => $batchId,
                'op_id' => (string) ($operation['op_id'] ?? ''),
                'method' => (string) ($operation['method'] ?? ''),
                'path' => (string) ($operation['path'] ?? ''),
                'idempotency_key' => (string) ($operation['idempotency_key'] ?? ''),
                'body' => CapturedPayload::encode($operation['body'] ?? null, $this->maxBytes()),
                'status' => (string) $result['status'],
                'status_code' => (int) $result['status_code'],
                'response' => CapturedPayload::encode($result['body'] ?? null, $this->maxBytes()),
                'client_hash' => $clientHash,
                'occurred_at' => $occurredAt,
            ];
        }

        if ($rows === []) {
            return;
        }

        try {
            DB::table(self::TABLE)->insert($rows);
        } catch (Throwable $exception) {
            // Capturar nunca rompe sync: se reporta y el lote sigue.
            report($exception);
        }
    }
}
