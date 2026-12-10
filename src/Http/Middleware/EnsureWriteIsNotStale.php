<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Http\Middleware;

use Closure;
use HomeSide\SyncServer\Data\SyncConflictContext;
use HomeSide\SyncServer\Data\SyncConflictDecision;
use HomeSide\SyncServer\Data\SyncConflictResolution;
use HomeSide\SyncServer\SyncConflictResolvers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Rechaza una escritura basada en una versión que la fila ya dejó atrás.
 *
 * Un cliente offline edita una copia, encola la escritura y la empuja después.
 * La versión desde la que editó viaja en la cabecera `If-Unmodified-Since` o en
 * un campo `updated_at` (cuerpo o query). Cuando la fila del servidor es más
 * nueva, la respuesta es `409 stale_write` junto con la fila viva, para que el
 * cliente fusione en vez de pisar el cambio de otro. Una petición sin versión es
 * menos confiable, pero no cambia: es lo que todo cliente mandaba antes de que
 * existiera este contrato.
 *
 * Se registra después de la idempotencia a propósito: una escritura reproducida
 * responde con su respuesta guardada y nunca llega a esta comparación.
 *
 * Un conflicto se resuelve a mano salvo que la app haya registrado un resolver
 * para la entidad en `config('sync.conflict_resolvers')`. El resolver se consulta
 * sólo cuando la escritura ya sería rechazada; una entidad sin resolver, o uno
 * que responde `reject()`, conserva el 409 tal como era.
 *
 * Los objetivos protegidos se configuran en `sync.not_stale.targets`, mapeando el
 * parámetro de ruta a su modelo, su resource y su clave de entidad. Un objetivo
 * cuya fila el llamador no puede escribir se deja pasar: la autorización del
 * endpoint responde por ella y este middleware no filtra un resource a través del
 * cuerpo del 409. Si el modelo tiene una policy registrada, esa policy decide; si
 * no la tiene, la autorización vive en el middleware de la ruta y no se
 * reimplementa acá.
 */
final class EnsureWriteIsNotStale
{
    public function __construct(
        private readonly SyncConflictResolvers $resolvers,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $target = $this->target($request);

        if ($target === null) {
            return $next($request);
        }

        [$model, $resource, $entityKey] = $target;

        $version = $this->version($request);

        if ($version instanceof JsonResponse) {
            return $version;
        }

        if ($version === null) {
            return $next($request);
        }

        if ($model->getAttribute('updated_at') !== null && Carbon::parse($model->getAttribute('updated_at'))->greaterThan($version)) {
            $resolution = $this->resolution($request, $entityKey, $model, $version);

            if ($resolution === null || $resolution->decision === SyncConflictDecision::Reject) {
                return $this->stale($request, $model, $resource);
            }

            if ($resolution->decision === SyncConflictDecision::Merge) {
                // Las claves del resolver reemplazan a las entrantes y todo lo
                // demás que mandó el dispositivo queda: la validación corre sobre
                // el payload fusionado igual que en una llamada directa.
                $request->merge($resolution->mergedPayload ?? []);
            }
        }

        return $next($request);
    }

    /**
     * Le pregunta al resolver configurado en qué se convierte una escritura que ya sería rechazada.
     *
     * Una respuesta null es el comportamiento de fábrica: no hay resolver para la
     * entidad, así que el conflicto queda en manos del usuario.
     *
     * @param  string|null  $entityKey  La clave de entidad del parámetro de ruta protegido.
     */
    private function resolution(Request $request, ?string $entityKey, Model $model, Carbon $version): ?SyncConflictResolution
    {
        if ($entityKey === null) {
            return null;
        }

        $resolver = $this->resolvers->for($entityKey);

        if ($resolver === null) {
            return null;
        }

        return $resolver->resolve(new SyncConflictContext(
            entityKey: $entityKey,
            model: $model,
            payload: $request->all(),
            version: $version,
            operationId: $request->header('Idempotency-Key'),
            user: $request->user(),
        ));
    }

    /**
     * Resuelve la fila protegida de la ruta actual.
     *
     * @return array{0: Model, 1: class-string<JsonResource>, 2: string|null}|null La fila, su resource y su clave de entidad.
     *
     * @throws InvalidArgumentException Cuando un objetivo configurado no es válido.
     */
    private function target(Request $request): ?array
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return null;
        }

        $targets = config('sync.not_stale.targets');

        if (! is_array($targets)) {
            return null;
        }

        foreach ($targets as $parameter => $target) {
            if (! is_string($parameter) || ! is_array($target) || ! $route->hasParameter($parameter)) {
                continue;
            }

            $modelClass = $target['model'] ?? null;
            $resourceClass = $target['resource'] ?? null;

            if (! is_string($modelClass) || ! is_a($modelClass, Model::class, true)) {
                throw new InvalidArgumentException(sprintf(
                    'The sync not-stale target [%s] must declare a model class.',
                    $parameter,
                ));
            }

            if (! is_string($resourceClass) || ! is_a($resourceClass, JsonResource::class, true)) {
                throw new InvalidArgumentException(sprintf(
                    'The sync not-stale target [%s] must declare a resource class extending %s.',
                    $parameter,
                    JsonResource::class,
                ));
            }

            $bound = $route->parameter($parameter);
            $model = $bound instanceof $modelClass
                ? $bound
                : $modelClass::query()->whereKey($bound)->first();

            if (! $model instanceof $modelClass || ! $this->mayWrite($request, $model)) {
                return null;
            }

            $entityKey = $target['entity'] ?? null;

            return [$model, $resourceClass, is_string($entityKey) ? $entityKey : null];
        }

        return null;
    }

    /**
     * Determina si el llamador puede escribir la fila resuelta.
     */
    private function mayWrite(Request $request, Model $model): bool
    {
        $user = $request->user();

        if ($user === null) {
            return false;
        }

        $gate = Gate::forUser($user);

        if ($gate->getPolicyFor($model::class) === null) {
            // Sin policy, la autorización vive en el middleware de la ruta.
            return true;
        }

        return $user->can($request->isMethod('DELETE') ? 'delete' : 'update', $model);
    }

    /**
     * Lee la versión sobre la que se basa la escritura, si mandó alguna.
     *
     * Una fuente en blanco es como si no hubiera fuente. Una fuente presente que
     * no se puede leer como fecha es un 422: ignorarla en silencio dejaría pasar
     * la escritura sobre una versión que el cliente nunca tuvo.
     */
    private function version(Request $request): Carbon|JsonResponse|null
    {
        $sources = [
            'If-Unmodified-Since' => $request->header('If-Unmodified-Since'),
            'updated_at' => $request->input('updated_at'),
        ];

        foreach ($sources as $source => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if (! is_string($value)) {
                return $this->unreadableVersion($source);
            }

            try {
                return Carbon::parse($value);
            } catch (Throwable) {
                return $this->unreadableVersion($source);
            }
        }

        return null;
    }

    /**
     * Responde una escritura obsoleta con la fila viva para que el cliente fusione.
     *
     * @param  class-string<JsonResource>  $resource
     */
    private function stale(Request $request, Model $model, string $resource): JsonResponse
    {
        return response()->json([
            'message' => 'This record changed after the version this write is based on.',
            'code' => 'stale_write',
            'errors' => (object) [],
            'data' => $resource::make($model)->resolve($request),
        ], 409);
    }

    private function unreadableVersion(string $source): JsonResponse
    {
        return response()->json([
            'message' => 'The version this write is based on could not be read as a date.',
            'code' => 'validation_failed',
            'errors' => [$source => ['The version must be a date.']],
        ], 422);
    }
}
