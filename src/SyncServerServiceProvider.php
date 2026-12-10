<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use HomeSide\SyncServer\Contracts\SyncStream;
use HomeSide\SyncServer\Http\Controllers\SyncChangesController;
use HomeSide\SyncServer\Http\Controllers\SyncPushController;
use HomeSide\SyncServer\Http\Middleware\EnsureIdempotentRequest;
use HomeSide\SyncServer\Http\Middleware\EnsureWriteIsNotStale;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registra el lado servidor del protocolo de sincronización: configuración, los
 * dos motores, los alias de middleware y, opcionalmente, las rutas.
 *
 * Los streams se resuelven desde `config('sync.changes.streams')`, así que la app
 * declara su superficie de lectura sin tocar el paquete. Las rutas están apagadas
 * por defecto: la app decide el prefijo, el middleware y el momento de montarlas.
 */
final class SyncServerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sync.php', 'sync');

        $this->app->singleton(SyncConflictResolvers::class);

        $this->app->singleton(SyncChanges::class, function (): SyncChanges {
            $streams = [];

            foreach ((array) config('sync.changes.streams', []) as $stream) {
                $instance = is_string($stream) ? $this->app->make($stream) : $stream;

                if (! $instance instanceof SyncStream) {
                    throw new InvalidArgumentException(sprintf(
                        'Every class listed in [sync.changes.streams] must implement %s.',
                        SyncStream::class,
                    ));
                }

                $streams[] = $instance;
            }

            return new SyncChanges($streams);
        });

        $this->app->singleton(PushOperations::class, fn (): PushOperations => new PushOperations(
            $this->app->make(Kernel::class),
            array_values((array) config('sync.push.allowed_routes', [])),
            max(1, (int) config('sync.push.max_operations', PushOperations::DEFAULT_MAX_OPERATIONS)),
            (int) config('sync.push.rejected_status', 422),
        ));
    }

    public function boot(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('sync-idempotency', EnsureIdempotentRequest::class);
        $router->aliasMiddleware('sync-not-stale', EnsureWriteIsNotStale::class);

        if (config('sync.routes.enabled', false)) {
            $router->group([
                'prefix' => (string) config('sync.routes.prefix', 'api/v1/sync'),
                'middleware' => (array) config('sync.routes.middleware', ['api']),
            ], function (Router $router): void {
                $router->get('changes', [SyncChangesController::class, 'index'])->name('sync.changes');
                $router->post('push', [SyncPushController::class, 'store'])->name('sync.push');
            });
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/sync.php' => config_path('sync.php'),
        ], 'sync-config');
    }
}
