<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\SyncServerServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    protected function getPackageProviders($app): array
    {
        return [SyncServerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        // Las migraciones del paquete se corren acá porque Testbench no ejecuta
        // las que el provider carga con `loadMigrationsFrom`. Se recorren todas
        // para que una tabla nueva no obligue a tocar este archivo.
        foreach (glob(__DIR__.'/../database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }
    }

    protected function defineRoutes($router): void
    {
        $router->prefix('api/v1')->group(function ($router): void {
            $router->post('applied', [Fixtures\SyncTestController::class, 'applied'])->name('sync.tests.applied');
            $router->post('conflict', [Fixtures\SyncTestController::class, 'conflict'])->name('sync.tests.conflict');
            $router->post('rejected', [Fixtures\SyncTestController::class, 'rejected'])->name('sync.tests.rejected');
            $router->match(['POST', 'DELETE'], 'failed', [Fixtures\SyncTestController::class, 'failed'])->name('sync.tests.failed');
            $router->post('echo', [Fixtures\SyncTestController::class, 'echo'])->name('sync.tests.echo');
            $router->match(['POST', 'PUT', 'PATCH'], 'inspect', [Fixtures\SyncTestController::class, 'inspect'])->name('sync.tests.inspect');
            $router->post('unlisted', [Fixtures\SyncTestController::class, 'unlisted'])->name('sync.tests.unlisted');
            // Ruta protegida: el replay sólo la alcanza con una identidad puesta
            // en el guard configurado.
            $router->post('protected', [Fixtures\SyncTestController::class, 'protectedWrite'])
                ->middleware(Fixtures\RequireAuthenticatedUser::class)
                ->name('sync.tests.protected');
        });
    }
}
