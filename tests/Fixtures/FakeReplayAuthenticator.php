<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use HomeSide\SyncServer\Contracts\ReplayAuthenticator;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Un resolvedor de identidad controlado: los identificadores de la tabla existen
 * y el resto devuelve null, que es lo que el host recibiría con un id que nadie
 * tiene.
 */
final class FakeReplayAuthenticator implements ReplayAuthenticator
{
    /**
     * Los identificadores conocidos y el id del usuario que representan.
     *
     * @var array<string, int>
     */
    public const array DEFAULT_USERS = ['operator' => 42, 'user-42' => 7];

    public static int $calls = 0;

    /**
     * @param  array<string, int>  $users  identificador => id del usuario
     */
    public function __construct(private readonly array $users = self::DEFAULT_USERS) {}

    public function resolve(string $identifier): ?Authenticatable
    {
        self::$calls++;

        if (! array_key_exists($identifier, $this->users)) {
            return null;
        }

        $user = new TestUser;
        $user->id = $this->users[$identifier];

        return $user;
    }

    public static function reset(): void
    {
        self::$calls = 0;
    }
}
