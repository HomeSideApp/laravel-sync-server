<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * La entidad mínima del fixture: lo que el feed necesita (id, updated_at) y un
 * tombstone por soft delete.
 */
final class Widget extends Model
{
    use SoftDeletes;

    protected $table = 'widgets';

    protected $guarded = [];
}
