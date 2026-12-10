<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;

/**
 * El llamador autenticado del fixture: un usuario Eloquent mínimo, sin tabla,
 * para que la petición tenga identidad.
 */
final class TestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];
}
