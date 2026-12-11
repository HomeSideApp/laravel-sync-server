<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * La protección de una ruta real, en pequeño: sin usuario en el guard `web`
 * responde 401 y no llega al controlador.
 *
 * Es el middleware contra el que se prueba que un replay con identidad alcanza
 * una ruta protegida, en vez del alias `auth` del kernel HTTP: el kernel falso
 * despacha sólo el router, así que registra esta clase directamente.
 */
final class RequireAuthenticatedUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('web')->check()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // Igual que `Authenticate`: el guard que autenticó pasa a ser el que
        // resuelve `$request->user()` dentro del controlador.
        Auth::shouldUse('web');

        return $next($request);
    }
}
