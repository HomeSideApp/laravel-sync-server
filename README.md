# homeside/laravel-sync-server

Server side of an offline-first sync protocol for Laravel APIs: idempotent push
batches, cursor-paginated deltas with pluggable streams, and optimistic
concurrency.

A device that worked offline comes back with a queue of writes and a stale copy
of the world. This package answers both halves: `POST sync/push` re-runs the
queued writes through the app's own HTTP stack and reports one outcome per
operation, and `GET sync/changes` returns every row that moved since the last
opaque cursor. The third piece is optimism: a write based on a version the row
already left behind gets `409 stale_write` with the live row, so the client can
merge instead of overwriting somebody else.

It is the server counterpart of
[`homeside/laravel-outbox`](https://github.com/HomeSideApp/laravel-outbox).

## What this package owns — and what your app owns

| This package | Your app |
|---|---|
| The cursor codec (`updated_at` + id, opaque on the wire) | Which models sync, and who may read them |
| The delta engine: per-stream keyset paging, merge, limit, tombstones | The `SyncStream` classes: bucket, scope, resource |
| The push engine: re-dispatch, route-name allowlist, outcome mapping | The list of allowed route names |
| `Idempotency-Key` replay and body fingerprinting | Which routes use the middleware, and in which mode |
| The `If-Unmodified-Since` / `updated_at` stale check | The route parameter → model / resource / entity map |
| The conflict resolver contract and registry | Any resolver you actually register (none by default) |
| Optional sync telemetry: one row per request, bucketed metrics, two commands | Whether to turn it on |
| Optional replay: capture per operation, preview/apply and prune commands, audit trail | Whether to capture bodies, and who may apply |
| Optional `changes` and `push` routes | Prefix, middleware and whether to mount them at all |

The package never authorizes and never validates domain rules on its own: it
runs your routes. That is on purpose — a batch path that reimplements the direct
path is how the two drift apart.

It also ships **no user interface**: no Blade views, no Inertia pages, no
Vue/JS assets, no `resources/` directory, no UI routes and no permission checks.
Domain classes, config and artisan commands only — a dashboard belongs in your
app. Replay is a command, never a screen.

## Requirements

- PHP 8.3+
- Laravel / `illuminate/*` 12 or 13 (`support`, `database`, `http`, `routing`,
  `cache`)

## Install

```bash
composer require homeside/laravel-sync-server
php artisan vendor:publish --tag=sync-config
```

The service provider is auto-discovered, merges `config/sync.php` and registers
the `sync-idempotency` and `sync-not-stale` middleware aliases. It registers no
routes until you ask for them.

## Configuration

`config/sync.php` (trimmed to the keys you will actually touch):

```php
return [
    'changes' => [
        // Stream classes, resolved from the container, in bucket order.
        'streams' => [
            App\Sync\ListsStream::class,
            App\Sync\ListItemsStream::class,
        ],
        'limit' => 500,      // page size when the request sends no `limit`
        'max_limit' => 500,  // ceiling any requested `limit` is clamped to
    ],

    'push' => [
        // Route NAMES the batch may reach. Empty = nothing is allowed.
        'allowed_routes' => [
            'api.v1.lists.store',
            'api.v1.lists.update',
            'api.v1.lists.destroy',
            'api.v1.lists.items.update',
        ],
        'max_operations' => 50,
    ],

    'not_stale' => [
        'targets' => [
            'item' => [
                'model' => App\Models\ListItem::class,
                'resource' => App\Http\Resources\ListItemResource::class,
                'entity' => 'list_item',
            ],
        ],
    ],

    'conflict_resolvers' => [], // entity => SyncConflictResolver class

    'routes' => [
        'enabled' => false,
        'prefix' => 'api/v1/sync',
        'middleware' => ['api'],
    ],

    'idempotency' => [
        'ttl' => 86400,
    ],

    'telemetry' => [
        'enabled' => false,      // off by default: it costs one write per request
        'ttl_days' => 7,         // retention used by sync:telemetry:prune
        'bucket_minutes' => 5,   // aggregation width of the summary
    ],

    'replay' => [
        'capture' => false,      // off by default: it stores user bodies
        'enabled' => false,      // the `--apply` switch: a replay writes for real
        'ttl_days' => 7,         // retention used by sync:replay:prune
        'max_bytes' => 16384,    // byte cap for stored bodies and responses
        // Your host resolves `--as` to a user: the package never assumes your model.
        'authenticator' => null, // class implementing Contracts\ReplayAuthenticator
        'guard' => 'sanctum',    // guard the replay authenticates against
    ],
];
```

> **Warning:** `push.allowed_routes` ships empty, so a push batch rejects every
> operation with `sync_operation_not_allowed` until you list your write routes by
> name. That is deliberate: an allowlist that guesses is not an allowlist.

## Streams

One stream per bucket. Extend `EloquentStream` and supply the bucket name, the
scope and the resource — the base class already does the keyset paging and the
tombstones:

```php
use HomeSide\SyncServer\Streams\EloquentStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class ListItemsStream extends EloquentStream
{
    public function __construct()
    {
        parent::__construct(
            ListItem::class,
            fn (Builder $query) => $query->whereIn('list_id', auth()->user()->visibleListIds()),
        );
    }

    public function name(): string
    {
        return 'list_items';
    }

    public function resource($model, Request $request): mixed
    {
        return ListItemResource::make($model)->resolve($request);
    }
}
```

`query()` must return rows in ascending `(updated_at, id)` order after the given
key; `deletedQuery()` returns the tombstones (deleted rows, or just their ids).
`keyOf()` returns `['t' => 'Y-m-d H:i:s', 'i' => (string) $id]`. The engine asks
every stream for `limit + 1` rows, merges the pages by that same key, truncates
and uses the key of the last emitted row as the next cursor.

A model without `SoftDeletes` simply has no tombstones; the feed reports none for
that bucket.

## The two endpoints

Mount them from the config (`routes.enabled = true`) against
`GET {prefix}/changes` and `POST {prefix}/push`, or register your own routes
pointing at `SyncChangesController` and `SyncPushController`.

### `GET sync/changes?since=<cursor>&limit=<n>`

`since` is opaque: only ever send back a cursor this endpoint gave you. Sending
nothing starts from the beginning of time. An unreadable cursor is a validation
error:

```json
{ "errors": { "since": ["The given sync cursor is not valid."] } }
```

Response (`data` wraps the page):

```json
{
  "data": {
    "cursor": "eyJ0IjoiMjAyNi0wMS0wMiAwMzowNDowNSIsImkiOiI0MiJ9",
    "has_more": true,
    "changes": {
      "lists": [{ "id": "1", "name": "Weekend" }],
      "list_items": []
    },
    "deleted": {
      "lists": [],
      "list_items": ["7"]
    }
  }
}
```

Keep calling with the returned `cursor` while `has_more` is `true`. Every bucket
appears in both `changes` and `deleted`, even when it is empty, so the client can
read `changes.lists` without checking for the key first.

### `POST sync/push`

```json
{
  "operations": [
    {
      "op_id": "6f1c…",
      "idempotency_key": "9a02…",
      "method": "PATCH",
      "path": "/v1/lists/1/items/7",
      "body": { "checked": true, "updated_at": "2026-01-02 03:04:05" }
    }
  ]
}
```

Each operation is re-dispatched through the HTTP kernel with the batch's bearer
token, its own `Idempotency-Key` and the batch's version headers, so the real
middleware and policies run. `op_id` is echoed verbatim.

```json
{
  "data": {
    "results": [
      {
        "op_id": "6f1c…",
        "status": "applied",
        "status_code": 200,
        "body": { "data": { "id": "7" } }
      }
    ]
  }
}
```

| `status` | When | What the client should do |
|---|---|---|
| `applied` | 2xx | Drop the operation from the outbox |
| `conflict` | 409 | Merge with the `data` row, then queue the merged write |
| `rejected` | 400–499 | Fix or drop it; retrying unchanged will fail again |
| `failed` | 5xx or a throw outside HTTP | Retry later, keeping the operation |

A method + path that does not resolve to an allowlisted route name is answered
`rejected` with `404` and `{"message": "…", "code": "sync_operation_not_allowed"}`
**without being dispatched at all**, so it never touches data. A batch larger
than `push.max_operations` is rejected whole with `422` and an `operations`
error.

## Idempotent writes

Register the middleware on any write route:

```php
Route::post('lists', [ListController::class, 'store'])
    ->middleware(['auth:sanctum', 'sync-idempotency']);

Route::post('lists/{list}/items', [ListItemController::class, 'store'])
    ->middleware(['auth:sanctum', 'sync-idempotency:optional']);
```

- `required` (default) answers `422 idempotency_key_required` without the header.
- `optional` passes the request through untouched when there is no header.
- A replay with the same key and the same body returns the stored response
  verbatim, with `Idempotency-TTL`.
- The same key with a different body is `422 idempotency_key_conflict`: a reused
  key is never answered with somebody else's response.
- 5xx responses and `StreamedResponse`s are not stored, so a real failure stays
  retryable.
- Responses are cached for `sync.idempotency.ttl` seconds (default one day).

## Optimistic concurrency

```php
Route::patch('lists/{list}/items/{item}', [ListItemController::class, 'update'])
    ->middleware(['auth:sanctum', 'sync-idempotency', 'sync-not-stale']);
```

Put `sync-not-stale` **after** `sync-idempotency`: a replayed write answers with
its stored response and never reaches the comparison.

The version the client edited from travels in the `If-Unmodified-Since` header or
in an `updated_at` field (body or query). When the live row is newer:

```json
{
  "message": "This record changed after the version this write is based on.",
  "code": "stale_write",
  "errors": {},
  "data": { "id": "7", "checked": false, "updated_at": "2026-01-02 04:00:00" }
}
```

A version present but unreadable is `422 validation_failed` with the offending
source in `errors`. A request with no version at all passes, which is what every
client sent before this contract existed.

Only route parameters listed in `sync.not_stale.targets` are guarded, and only
when the caller may write the resolved row. If the model has a policy, the
policy decides (`update`, or `delete` for DELETE). If it has none, the route's own
authorization is trusted and the check still runs.

### Resolvers

Registering a resolver lets the app answer the conflict instead of the user:

```php
'conflict_resolvers' => [
    'list_item' => App\Sync\Resolvers\ServerWinsResolver::class,
],
```

`resolve(SyncConflictContext): SyncConflictResolution` returns one of:

| Answer | Effect |
|---|---|
| `reject()` | Keep the `409 stale_write` (the default behaviour) |
| `accept()` | Apply the incoming write over the live row |
| `accepted(['checked' => false])` | Apply the incoming write with those keys replaced |

Nothing is registered by default. `LastWriteWinsResolver` ships as an example but
is **not** registered: silently letting the newest timestamp win means the other
device's edit disappears without anyone seeing it, so enabling it is a product
decision.

## Sync telemetry

One cheap row per sync request, aggregated on read. Off by default: turning it
on costs one insert per push and per pull, plus the `sync_telemetry` table
(shipped as a migration the provider loads, publishable with
`vendor:publish --tag=sync-migrations`).

```php
'telemetry' => [
    'enabled' => true,
    'ttl_days' => 7,
    'bucket_minutes' => 5,
],
```

Each row records the bucket start, the direction (`push`/`pull`), a sha256 of the
caller id (`client_hash`, null for anonymous callers), how many operations were
pushed and how they ended (`applied`, `rejected`, `failed`, `conflicts`), how
many rows a pull emitted, the duration and a status (`ok`, `partial`,
`unavailable` for a push where every operation failed, `validation_error` for a
rejected cursor).

The rule that outranks everything else: **telemetry never breaks sync**. Every
write is wrapped, so a missing table or a database error is reported through the
exception handler and the push or pull still answers.

```bash
php artisan sync-telemetry                 # last 24 hours, bucket per direction
php artisan sync-telemetry --hours=6
php artisan sync:telemetry:prune           # uses telemetry.ttl_days
php artisan sync:telemetry:prune --days=30
```

`sync-telemetry` prints one row per bucket and direction — requests, operations,
outcomes, rows, clients, and two rates — followed by a totals line.
`conflict_rate` is conflicts over operations. `failure_rate` is rejected +
failed + validation errors over operations, or over requests for a pull bucket
(which moves no operations). Both rates are `0.0` when the denominator is zero.

Changing `bucket_minutes` re-aggregates existing rows on read; it does not
rewrite them.

## Replay captured operations

Replaying is for the case a batch answered and the write still has to happen
again later: a poison operation that failed on another device, a bad deploy that
rejected a whole class of writes, a support request to repeat one operation with
a fresh identity.

**Capture** is a per-operation record of the push (off by default, because it
stores user bodies):

```php
'replay' => [
    'capture' => true,       // record every pushed operation's outcome
    'enabled' => false,      // allow sync:replay --apply
    'ttl_days' => 7,
    'max_bytes' => 16384,    // bodies and responses are cut at this byte cap
    'authenticator' => App\Support\ReplayActorResolver::class, // implements Contracts\ReplayAuthenticator
    'guard' => 'sanctum',    // the guard the replay authenticates against
],
```

Each operation of a batch gets one row in `sync_push_operations`: its `op_id`,
the batch uuid, method, path, `Idempotency-Key`, the body, the outcome
(`status`/`status_code`/`response`), a sha256 of the caller id and the moment.
Body and response are truncated at `max_bytes`; a body cut short is replayed
without the missing bytes, so keep the cap above the largest body you want to be
able to repeat. Capture **never breaks a push**: a missing table or a database
error is reported through the exception handler and the batch still answers.

**Preview** is read-only and needs no switch:

```bash
php artisan sync:replay 6f1c…            # the captured operation and its outcome
```

`--apply` re-dispatches it through the same push engine with a brand-new `op_id`
and `Idempotency-Key` and the original method, path and body. It requires
`replay.enabled`, because it writes for real:

```bash
php artisan sync:replay 6f1c… --apply --actor=ops@example.com
```

A replay does **not** bypass the push rules: the route-name allowlist, the
middleware stack and the policies still apply. To replay a protected write you
must say who it runs as, because a console has no device token:

```bash
php artisan sync:replay 6f1c… --apply --as=ana@example.com
```

`--as` is resolved by the authenticator your host registers (the package never
assumes your user model); the resolved user is put on `replay.guard` for the
duration of the dispatch and the previous identity is restored afterwards. With
an authenticator configured, `--apply` without `--as` refuses and exits non-zero
rather than dispatching anonymously. Without one, the replay runs unauthenticated
(the command warns) and the result reports `authenticated: false`, which is only
useful for public routes. Each replay writes one row to `sync_push_replays`
(source op id, new op id, actor, outcome, response, moment). An audit write
failure is reported and the replay's outcome is still returned.

```bash
php artisan sync:replay:prune            # uses replay.ttl_days, both tables
php artisan sync:replay:prune --days=30
```

`sync:replay:prune` prunes `sync_push_operations` and `sync_push_replays`
together and prints both counts. Both tables ship as migrations the provider
loads and publishes with `vendor:publish --tag=sync-migrations`.

## Testing

```bash
composer test        # phpunit
composer test:lint   # pint --test
```

## License

MIT. See [LICENSE](LICENSE).
