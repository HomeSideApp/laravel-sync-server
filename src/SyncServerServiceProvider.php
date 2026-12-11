<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use HomeSide\SyncServer\Console\PruneTelemetryCommand;
use HomeSide\SyncServer\Console\TelemetrySummaryCommand;
use HomeSide\SyncServer\Contracts\SyncStream;
use HomeSide\SyncServer\Http\Controllers\SyncChangesController;
use HomeSide\SyncServer\Http\Controllers\SyncPushController;
use HomeSide\SyncServer\Http\Middleware\EnsureIdempotentRequest;
use HomeSide\SyncServer\Http\Middleware\EnsureWriteIsNotStale;
use HomeSide\SyncServer\Telemetry\SyncTelemetry;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registra el lado servidor del protocolo de sincronización: configuración, los
 * dos motores, la telemetría opcional con sus comandos, los alias de middleware
 * y, opcionalmente, las rutas.
 *
 * Los streams se resuelven desde `config('sync.changes.streams')`, así que la app
 * declara su superficie de lectura sin tocar el paquete. Las rutas están apagadas
 * por defecto: la app decide el prefijo, el middleware y el momento de montarlas.
 * La telemetría también: el motor la recibe como dependencia opcional, así que un
 * host que no la enciende no paga nada más que el `null`.
 */
final class SyncServerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sync.php', 'sync');

        $this->app->singleton(SyncConflictResolvers::class);

        $this->app->singleton(SyncTelemetry::class, fn (): SyncTelemetry => new SyncTelemetry(
            (bool) config('sync.telemetry.enabled', false),
            max(1, (int) config('sync.telemetry.ttl_days', SyncTelemetry::DEFAULT_TTL_DAYS)),
            max(1, (int) config('sync.telemetry.bucket_minutes', SyncTelemetry::DEFAULT_BUCKET_MINUTES)),
        ));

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

            return new SyncChanges($streams, $this->app->make(SyncTelemetry::class));
        });

        $this->app->singleton(PushOperations::class, fn (): PushOperations => new PushOperations(
            $this->app->make(Kernel::class),
            array_values((array) config('sync.push.allowed_routes', [])),
            max(1, (int) config('sync.push.max_operations', PushOperations::DEFAULT_MAX_OPERATIONS)),
            (int) config('sync.push.rejected_status', 422),
            $this->app->make(SyncTelemetry::class),
        ));
    }

    public function boot(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('sync-idempotency', EnsureIdempotentRequest::class);
        $router->aliasMiddleware('sync-not-stale', EnsureWriteIsNotStale::class);

        // La tabla de telemetría viaja con el paquete: el host no tiene que
        // copiar ninguna migración para que los comandos funcionen.
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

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

        $this->commands([
            PruneTelemetryCommand::class,
            TelemetrySummaryCommand::class,
        ]);

        $this->publishes([
            __DIR__.'/../config/sync.php' => config_path('sync.php'),
        ], 'sync-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'sync-migrations');
    }
}
