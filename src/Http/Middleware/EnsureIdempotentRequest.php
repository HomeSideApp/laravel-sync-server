<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hace idempotente una escritura mediante la cabecera `Idempotency-Key`.
 *
 * El dispositivo genera una clave por operación lógica, no por reintento. La
 * primera llamada corre, guarda su respuesta y la reproduce tal cual para
 * cualquier reintento con la misma clave; así un flush que se cortó a mitad de
 * camino no aplica la misma escritura dos veces.
 *
 * La huella del cuerpo detecta el caso peligroso: la misma clave con otro
 * contenido no es un reintento, es un cliente reutilizando la clave, y se
 * responde `409 idempotency_key_conflict` (configurable) en vez de devolver una
 * respuesta que no
 * corresponde. Las respuestas 5xx no se guardan: no son un resultado, son un
 * fallo que el cliente debe poder reintentar. Un StreamedResponse tampoco se
 * guarda porque su contenido no es recuperable.
 *
 * El alias `sync-idempotency` lo registra el provider. El modo se pasa como
 * parámetro del middleware: `sync-idempotency:optional` deja pasar una petición
 * sin clave, `sync-idempotency` (o `:required`) la exige.
 */
final class EnsureIdempotentRequest
{
    /**
     * La ventana de replay cuando la app no configura `sync.idempotency.ttl`.
     */
    public const int DEFAULT_TTL_SECONDS = 86400;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $mode = 'required'): Response
    {
        $ttl = $this->ttl();
        $idempotencyKey = $request->header('Idempotency-Key');

        if ($idempotencyKey === null && $mode === 'optional') {
            return $next($request);
        }

        if (! is_string($idempotencyKey) || trim($idempotencyKey) === '' || mb_strlen($idempotencyKey) > 255) {
            return response()->json([
                'message' => 'The Idempotency-Key header is required.',
                'code' => 'idempotency_key_required',
                'errors' => ['Idempotency-Key' => ['The Idempotency-Key header is required.']],
            ], 422);
        }

        $userId = (string) $request->user()?->getAuthIdentifier();
        $cacheKey = 'idempotency:'.hash('sha256', $userId.'|'.$request->route()?->getName().'|'.$idempotencyKey);
        $fingerprint = hash('sha256', $request->method().'|'.$request->path().'|'.json_encode(
            $this->canonicalize($request->all()),
            JSON_THROW_ON_ERROR,
        ));

        return Cache::lock($cacheKey.':lock', 10)->block(5, function () use ($request, $next, $cacheKey, $fingerprint, $ttl): Response {
            $stored = Cache::get($cacheKey);

            if (is_array($stored)) {
                if (($stored['fingerprint'] ?? null) !== $fingerprint) {
                    return response()->json([
                        'message' => 'This idempotency key was already used with a different request.',
                        'code' => 'idempotency_key_conflict',
                        'errors' => (object) [],
                    ], (int) config('sync.idempotency.conflict_status', 409));
                }

                return response($stored['content'], $stored['status'], $stored['headers'])
                    ->header('Idempotency-TTL', (string) $ttl);
            }

            $response = $next($request);
            $response->headers->set('Idempotency-TTL', (string) $ttl);

            if ($response->getStatusCode() < 500 && ! $response instanceof StreamedResponse) {
                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'content' => $response->getContent(),
                    'status' => $response->getStatusCode(),
                    'headers' => $response->headers->all(),
                ], $ttl);
            }

            return $response;
        });
    }

    /**
     * Los segundos que se guarda una respuesta idempotente.
     */
    private function ttl(): int
    {
        return max(1, (int) config('sync.idempotency.ttl', self::DEFAULT_TTL_SECONDS));
    }

    /**
     * Ordena el cuerpo para que la huella no dependa del orden de las claves.
     */
    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return [
                'original_name' => $value->getClientOriginalName(),
                'size' => $value->getSize(),
                'mime_type' => $value->getMimeType(),
                'sha256' => $value->isValid() ? hash_file('sha256', $value->getRealPath()) : null,
            ];
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }
}
