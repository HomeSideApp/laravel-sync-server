<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use HomeSide\SyncServer\Contracts\SyncConflictResolver;
use InvalidArgumentException;

/**
 * El registro de resolvers de conflictos que la app habilitó.
 *
 * `config('sync.conflict_resolvers')` mapea una clave de entidad a una clase de
 * resolver, y un array vacío —el valor por defecto— significa que toda escritura
 * obsoleta sigue respondiendo `409 stale_write` para que el usuario la resuelva.
 * El registro resuelve la clase en cada conflicto en vez de cachearla, así un
 * test o un tenant que cambia la configuración recibe el resolver configurado.
 */
final class SyncConflictResolvers
{
    /**
     * Resuelve el resolver configurado para una entidad.
     *
     * @param  string  $entityKey  La clave de entidad (`list_item`).
     * @return SyncConflictResolver|null El resolver configurado, o null cuando la entidad conserva el comportamiento manual.
     *
     * @throws InvalidArgumentException Cuando la entrada configurada no es una clase de resolver.
     */
    public function for(string $entityKey): ?SyncConflictResolver
    {
        $configured = config('sync.conflict_resolvers');

        if (! is_array($configured)) {
            return null;
        }

        $resolver = $configured[$entityKey] ?? null;

        if ($resolver === null) {
            return null;
        }

        if (! is_string($resolver) || ! class_exists($resolver)) {
            throw new InvalidArgumentException(sprintf(
                'The sync conflict resolver configured for [%s] is not an existing class.',
                $entityKey,
            ));
        }

        $instance = app($resolver);

        if (! $instance instanceof SyncConflictResolver) {
            throw new InvalidArgumentException(sprintf(
                'The sync conflict resolver configured for [%s] must implement %s.',
                $entityKey,
                SyncConflictResolver::class,
            ));
        }

        return $instance;
    }
}
