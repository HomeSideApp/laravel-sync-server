<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use HomeSide\SyncServer\Replay\PushOperationRecorder;
use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route as RouteRegistrar;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Ejecuta un lote de escrituras offline.
 *
 * Cada operación se re-despacha por el kernel HTTP, así que corre exactamente el
 * stack de middleware que correría una llamada directa: autenticación, locale,
 * permisos, policies, idempotencia y obsolescencia. Validar y autorizar acá sería
 * reimplementar el camino directo, y ahí es donde el lote se desvía de él.
 *
 * La frontera de seguridad es la allowlist de nombres de ruta: una operación se
 * despacha sólo cuando su `method` + `path` resuelven a una ruta cuyo NOMBRE está
 * configurado en `sync.push.allowed_routes`. Una comprobación por prefijo o
 * patrón dejaría entrar una ruta de administración, una de lectura o el borrado
 * de un recurso ajeno. Todo lo demás se responde `rejected` sin despacharse, así
 * que nunca toca datos.
 */
final class PushOperations
{
    /**
     * El máximo de operaciones por lote cuando la app no configura otro.
     */
    public const int DEFAULT_MAX_OPERATIONS = 50;

    /**
     * Los únicos verbos que el lote puede alcanzar.
     *
     * @var array<int, string>
     */
    public const array ALLOWED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param  Kernel  $kernel  El kernel que re-ejecuta cada operación.
     * @param  array<int, string>  $allowedRoutes  Los nombres de ruta que el lote puede alcanzar.
     * @param  int  $maxOperations  El techo de operaciones por lote.
     * @param  int  $rejectedStatus  El código con el que se rechaza una operación no permitida.
     * @param  SyncTelemetry|null  $telemetry  La telemetría que registra el lote; null no registra nada.
     * @param  PushOperationRecorder|null  $recorder  El capturador del desenlace de cada operación; null no captura nada.
     */
    public function __construct(
        private readonly Kernel $kernel,
        private readonly array $allowedRoutes = [],
        private readonly int $maxOperations = self::DEFAULT_MAX_OPERATIONS,
        private readonly int $rejectedStatus = 422,
        private readonly ?SyncTelemetry $telemetry = null,
        private readonly ?PushOperationRecorder $recorder = null,
    ) {}

    /**
     * Ejecuta todas las operaciones y devuelve un resultado por operación, en orden.
     *
     * @param  Request  $request  La petición del lote, usada por su token y su identidad.
     * @param  array<int, array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}>  $operations  Las operaciones encoladas.
     * @return array<int, array{op_id: string, status: string, status_code: int, body: mixed}> Los resultados, en el orden de la petición.
     *
     * @throws ValidationException Cuando el lote supera `sync.push.max_operations`.
     */
    public function execute(Request $request, array $operations): array
    {
        if (count($operations) > $this->maxOperations) {
            throw ValidationException::withMessages([
                'operations' => [sprintf('A sync push batch may not contain more than %d operations.', $this->maxOperations)],
            ]);
        }

        $token = $request->bearerToken();
        // La identidad se captura antes de despachar: una sub-petición reemplaza
        // el binding `request` y el usuario resuelto, así que después del lote
        // ya no es el llamador del lote.
        $clientHash = $this->clientHash($request);
        $startedAt = microtime(true);
        $results = [];

        try {
            foreach ($operations as $operation) {
                $results[] = $this->run($request, $operation, $token);
            }
        } finally {
            // Una sub-petición reemplazó el binding `request` del contenedor y el
            // usuario resuelto en el guard mientras corría; la petición externa
            // tiene que quedarse con los suyos.
            app()->instance('request', $request);
            Facade::clearResolvedInstance('request');

            if (app()->bound('auth')) {
                Auth::forgetGuards();
            }
        }

        $this->telemetry?->recordPush(
            $clientHash,
            count($results),
            $this->countStatus($results, 'applied'),
            $this->countStatus($results, 'rejected'),
            $this->countStatus($results, 'failed'),
            $this->countStatus($results, 'conflict'),
            $this->elapsedMs($startedAt),
        );

        // Capturar el desenlace es lo que hace posible un replay posterior; el
        // uuid identifica al lote y viaja en todas sus filas.
        $this->recorder?->recordBatch((string) Str::uuid(), $clientHash, $operations, $results);

        return $results;
    }

    /**
     * Cuenta los resultados que terminaron con un estado del vocabulario del lote.
     *
     * @param  array<int, array{op_id: string, status: string, status_code: int, body: mixed}>  $results  Los resultados del lote.
     * @param  string  $status  El estado a contar.
     * @return int Cuántas operaciones terminaron así.
     */
    private function countStatus(array $results, string $status): int
    {
        $count = 0;

        foreach ($results as $result) {
            if (($result['status'] ?? null) === $status) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * El hash con el que se identifica al llamador en la telemetría y en la captura.
     *
     * Resolver la identidad puede tocar la base (el guard), así que un fallo se
     * reporta y devuelve null: ni la telemetría ni la captura pueden romper el
     * lote. Cuando las dos están apagadas ni siquiera se resuelve.
     *
     * @param  Request  $request  La petición del lote.
     * @return string|null sha256 del id del llamador, o null cuando no hay identidad.
     */
    private function clientHash(Request $request): ?string
    {
        if (! $this->capturesIdentity()) {
            return null;
        }

        try {
            $user = $request->user();
            $id = $user === null ? null : $user->getAuthIdentifier();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $id === null ? null : hash('sha256', (string) $id);
    }

    /**
     * Si alguna de las dos salidas del lote necesita la identidad del llamador.
     */
    private function capturesIdentity(): bool
    {
        return ($this->telemetry !== null && $this->telemetry->enabled())
            || ($this->recorder !== null && $this->recorder->enabled());
    }

    /**
     * La duración transcurrida en milisegundos enteros.
     *
     * @param  float  $startedAt  El `microtime(true)` del arranque.
     * @return int Milisegundos enteros.
     */
    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * Ejecuta una operación y mapea su respuesta al vocabulario del lote.
     *
     * @param  Request  $batch  La petición del lote, de la que se copian los headers de versión.
     * @param  array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}  $operation  La operación encolada.
     * @param  string|null  $token  El token del llamador, reenviado a la sub-petición.
     * @return array{op_id: string, status: string, status_code: int, body: mixed} El resultado de esta operación.
     */
    private function run(Request $batch, array $operation, ?string $token): array
    {
        $opId = (string) $operation['op_id'];
        $method = strtoupper((string) $operation['method']);
        $path = (string) $operation['path'];

        try {
            $subRequest = $this->subRequest($batch, $operation, $method, $path, $token);
        } catch (Throwable $exception) {
            report($exception);

            return $this->result($opId, $this->rejectedStatus, 'rejected', $this->notAllowedBody());
        }

        if (! $this->isAllowedOperation($subRequest)) {
            return $this->result($opId, $this->rejectedStatus, 'rejected', $this->notAllowedBody());
        }

        try {
            $response = $this->kernel->handle($subRequest);
        } catch (Throwable $exception) {
            report($exception);

            return $this->result($opId, 500, 'failed', $this->serverErrorBody());
        }

        $statusCode = $response->getStatusCode();

        return $this->result($opId, $statusCode, $this->statusFor($statusCode), $this->decode($response));
    }

    /**
     * Decide si la petición que el kernel está por correr es una escritura permitida.
     *
     * La sonda es la petición que se va a despachar, no una reconstrucción: el
     * nombre de ruta que se comprueba es el que el kernel va a ejecutar, así que
     * ningún header ni normalización de path puede separar a los dos.
     *
     * @param  Request  $request  La sub-petición armada para la operación.
     * @return bool True sólo para una ruta de escritura allowlisted con verbo permitido.
     */
    private function isAllowedOperation(Request $request): bool
    {
        if (! in_array($request->getMethod(), self::ALLOWED_METHODS, true)) {
            return false;
        }

        try {
            $route = RouteRegistrar::getRoutes()->match($request);
        } catch (Throwable) {
            return false;
        }

        $name = $route->getName();

        return is_string($name) && in_array($name, $this->allowedRoutes, true);
    }

    /**
     * La respuesta de lote para una operación que no está permitida.
     *
     * @return array<string, mixed> El cuerpo del rechazo.
     */
    private function notAllowedBody(): array
    {
        $message = 'This operation is not allowed through the sync push batch.';

        return [
            'message' => $message,
            'code' => 'sync_operation_not_allowed',
            // `errors.path` es la forma que los clientes ya parsean: el rechazo
            // apunta a la ruta que no se permitió.
            'errors' => ['path' => [$message]],
        ];
    }

    /**
     * Arma la sub-petición que re-despacha la operación.
     *
     * @param  Request  $batch  La petición del lote.
     * @param  array{op_id: string, method: string, path: string, idempotency_key: string, body?: array<string, mixed>}  $operation  La operación encolada.
     * @param  string  $method  El verbo de la operación, en mayúsculas.
     * @param  string  $path  El path relativo a la API de la operación.
     * @param  string|null  $token  El token del llamador.
     * @return Request La petición a despachar por el kernel.
     */
    private function subRequest(
        Request $batch,
        array $operation,
        string $method,
        string $path,
        ?string $token,
    ): Request {
        $body = $operation['body'] ?? null;

        $request = Request::create(
            $this->uriFor($path),
            $method,
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        );

        $request->headers->set('Accept', 'application/json');
        // La clave que el dispositivo generó para la operación lógica, no para el
        // reintento: la escritura re-despachada se reproduce en vez de correr dos
        // veces.
        $request->headers->set('Idempotency-Key', (string) $operation['idempotency_key']);

        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        // La versión de la fila que el dispositivo editó viaja en el lote y en el
        // cuerpo de cada operación; el header se copia para que `sync-not-stale`
        // vea lo mismo que vería en una llamada directa.
        $version = $batch->headers->get('If-Unmodified-Since');

        if (is_string($version) && $version !== '') {
            $request->headers->set('If-Unmodified-Since', $version);
        }

        return $request;
    }

    /**
     * El URI que el router tiene que ver para el path encolado.
     *
     * Los dispositivos encolan el path relativo a la API (`/v1/lists/...`),
     * mientras la tabla de rutas lo registra detrás del prefijo `api`.
     *
     * @param  string  $path  El path relativo a la API de la operación.
     * @return string El URI a matchear y despachar.
     */
    private function uriFor(string $path): string
    {
        $path = '/'.ltrim(trim($path), '/');

        return preg_match('#^/v1(/|\?|$)#', $path) === 1 ? '/api'.$path : $path;
    }

    /**
     * Clasifica un status code en el vocabulario del lote.
     *
     * Un 5xx es `failed`: nunca un éxito silencioso, y nunca confundido con un
     * rechazo de validación que el cliente no debe reintentar.
     *
     * @param  int  $statusCode  El código que respondió la operación.
     * @return string Uno de `applied`, `conflict`, `rejected` o `failed`.
     */
    private function statusFor(int $statusCode): string
    {
        return match (true) {
            $statusCode >= 200 && $statusCode < 300 => 'applied',
            $statusCode === 409 => 'conflict',
            $statusCode >= 400 && $statusCode < 500 => 'rejected',
            default => 'failed',
        };
    }

    /**
     * Decodifica el cuerpo que respondió la operación.
     *
     * @param  Response  $response  La respuesta de la operación.
     * @return mixed El cuerpo JSON decodificado, el texto crudo cuando no es JSON, o null cuando está vacío.
     */
    private function decode(Response $response): mixed
    {
        $content = $response->getContent();

        if (! is_string($content) || trim($content) === '') {
            return null;
        }

        $decoded = json_decode($content, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $content;
    }

    /**
     * La respuesta usada cuando una operación permitida falla fuera de la capa HTTP.
     *
     * @return array<string, mixed> El cuerpo de error del lote.
     */
    private function serverErrorBody(): array
    {
        return [
            'message' => 'Server error.',
            'code' => 'server_error',
            'errors' => (object) [],
        ];
    }

    /**
     * @return array{op_id: string, status: string, status_code: int, body: mixed} Un resultado del lote.
     */
    private function result(string $opId, int $statusCode, string $status, mixed $body): array
    {
        return [
            'op_id' => $opId,
            'status' => $status,
            'status_code' => $statusCode,
            'body' => $body,
        ];
    }
}
