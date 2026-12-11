<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Traduce un identificador a un usuario del host.
 *
 * El paquete no conoce el modelo de usuario del host, así que el host aporta el
 * resolvedor: la implementación busca por id, email, username o lo que su app
 * use como identificador estable y devuelve el usuario, o null cuando no existe.
 *
 * Un replay corre con una identidad real puesta en el guard configurado, y así el
 * middleware, las policies y la auditoría ven a un usuario en vez de a una
 * llamada anónima. Un resolvedor que devuelva null no deja correr el replay: un
 * identificador que nadie resolvió nunca cae en silencio a una llamada sin
 * credenciales.
 */
interface ReplayAuthenticator
{
    /**
     * Resuelve el usuario con el que corre el replay.
     *
     * @param  string  $identifier  El identificador que el host pasó con `--as`.
     * @return Authenticatable|null El usuario, o null cuando ningún usuario del host coincide.
     */
    public function resolve(string $identifier): ?Authenticatable;
}
