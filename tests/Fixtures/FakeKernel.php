<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;

/**
 * Un kernel que despacha por el router real sin correr el pipeline de
 * middleware: lo que el lote tiene que probar es qué ruta alcanza y cómo mapea
 * su respuesta, no el stack del host.
 */
final class FakeKernel implements Kernel
{
    public static int $handled = 0;

    public function __construct(
        private readonly Application $app,
    ) {}

    public function bootstrap(): void {}

    public function handle($request)
    {
        self::$handled++;
        $this->app->instance('request', $request);

        return $this->app->make(Router::class)->dispatch($request);
    }

    public function terminate($request, $response): void {}

    public function getApplication(): Application
    {
        return $this->app;
    }

    public static function reset(): void
    {
        self::$handled = 0;
    }
}
