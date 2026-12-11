<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Replay;

use Carbon\CarbonImmutable;
use HomeSide\SyncServer\Contracts\ReplayAuthenticator;
use HomeSide\SyncServer\PushOperations;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Reproduce una operación capturada con una identidad nueva.
 *
 * Un replay no reescribe la fila capturada: arma una operación NUEVA (otro
 * `op_id`, otra `Idempotency-Key`, uuid4 los dos) con el verbo, el path y el
 * cuerpo originales, y la vuelve a despachar por `PushOperations`. Así corre
 * exactamente el camino de un push: la allowlist de nombres de ruta, el contexto
 * de autenticación, las policies y la idempotencia siguen aplicando. Un replay
 * que se saltara ese camino sería una puerta trasera con otro nombre.
 *
 * `preview()` es de sólo lectura y no necesita el interruptor. `apply()` escribe
 * de verdad, así que exige `sync.replay.enabled`: sin eso se niega y no despacha
 * nada. Cada replay deja una fila de auditoría en `sync_push_replays`; un fallo al
 * escribirla se reporta y el desenlace del replay se devuelve igual.
 *
 * El replay es un comando, no una pantalla: el paquete no trae UI, ni Blade, ni
 * Inertia, ni assets. Mostrar esto en el host es trabajo del host.
 *
 * Cuando `sync.replay.capture` está encendido, la operación nueva también queda
 * capturada con su propio desenlace, así que se puede inspeccionar después.
 *
 * La identidad es explícita. Con `sync.replay.authenticator` configurado, el
 * replay resuelve el usuario del identificador (`--as`) y lo pone en el guard
 * configurado mientras dura el despacho, así el middleware, las policies y la
 * auditoría ven a un usuario real; al terminar, el guard vuelve a su usuario
 * anterior. Sin authenticator el replay corre sin identidad, que sólo alcanza
 * rutas públicas, y el resultado lo declara (`authenticated` en false).
 */
final class ReplayOperation
{
    public const string OPERATIONS_TABLE = PushOperationRecorder::TABLE;

    public const string REPLAYS_TABLE = 'sync_push_replays';

    public const int DEFAULT_TTL_DAYS = 7;

    /**
     * @param  PushOperations  $push  El motor que re-despacha la operación nueva.
     * @param  bool  $enabled  El interruptor de `apply()`; apagado por defecto.
     * @param  int  $ttlDays  Retención por defecto del comando de purga.
     * @param  int  $maxBytes  Techo de bytes de la respuesta guardada en la auditoría.
     * @param  ReplayAuthenticator|null  $authenticator  El resolvedor que traduce `--as` a un usuario; null deja el replay sin identidad.
     * @param  string  $guard  El guard sobre el que se autentica el replay.
     */
    public function __construct(
        private readonly PushOperations $push,
        private readonly bool $enabled = false,
        private readonly int $ttlDays = self::DEFAULT_TTL_DAYS,
        private readonly int $maxBytes = PushOperationRecorder::DEFAULT_MAX_BYTES,
        private readonly ?ReplayAuthenticator $authenticator = null,
        private readonly string $guard = 'sanctum',
    ) {}

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Si el replay exige un identificador para correr.
     *
     * Es la señal que usa el comando para negarse a despachar sin `--as`: con
     * authenticator configurado nunca se cae a una llamada anónima.
     */
    public function requiresIdentity(): bool
    {
        return $this->authenticator !== null;
    }

    public function ttlDays(): int
    {
        return max(1, $this->ttlDays);
    }

    /**
     * Devuelve la operación capturada sin tocar nada.
     *
     * @param  string  $opId  El `op_id` que mandó el dispositivo.
     * @return array{op_id: string, batch_id: string, method: string, path: string, body: array<string, mixed>|null, status: string, status_code: int, response: string|null, occurred_at: string} La operación capturada y su desenlace original.
     *
     * @throws RuntimeException Cuando esa operación nunca se capturó.
     */
    public function preview(string $opId): array
    {
        $row = $this->find($opId);

        if ($row === null) {
            throw new RuntimeException(sprintf(
                'No captured sync push operation [%s] was found. Capture operations with [sync.replay.capture] before previewing or replaying them.',
                $opId,
            ));
        }

        return [
            'op_id' => (string) $row->op_id,
            'batch_id' => (string) $row->batch_id,
            'method' => (string) $row->method,
            'path' => (string) $row->path,
            'body' => CapturedPayload::decode($row->body === null ? null : (string) $row->body),
            'status' => (string) $row->status,
            'status_code' => (int) $row->status_code,
            'response' => $row->response === null ? null : (string) $row->response,
            'occurred_at' => (string) $row->occurred_at,
        ];
    }

    /**
     * Re-despacha la operación capturada con una identidad nueva y audita el replay.
     *
     * Con `sync.replay.authenticator` configurado, `$identifier` es obligatorio y
     * tiene que resolver a un usuario: se pone en el guard configurado para que
     * el middleware y las policies vean a esa persona, y el guard vuelve a su
     * usuario anterior al terminar. Sin authenticator el replay corre sin
     * identidad, igual que antes, y el resultado lo declara.
     *
     * @param  string  $opId  El `op_id` de la operación capturada.
     * @param  string|null  $actor  Quién dispara el replay, para la auditoría.
     * @param  string|null  $identifier  El identificador del usuario con el que corre el replay.
     * @return array{source_op_id: string, new_op_id: string, status: string, status_code: int, body: mixed, authenticated: bool, actor: string|null} El desenlace del replay.
     *
     * @throws RuntimeException Cuando `sync.replay.enabled` está apagado, la operación nunca se capturó, falta el identificador o el authenticator no lo resuelve.
     */
    public function apply(string $opId, ?string $actor = null, ?string $identifier = null): array
    {
        if (! $this->enabled) {
            throw new RuntimeException(
                'Replaying a captured sync push operation requires [sync.replay.enabled] to be true: a replay writes for real.',
            );
        }

        $user = $this->resolveUser($identifier);
        $authenticated = $user !== null;
        $resolvedActor = $authenticated ? $identifier : $actor;

        $source = $this->preview($opId);
        $newOpId = (string) Str::uuid();

        // El usuario anterior se captura antes de pisar el guard para poder
        // devolverlo: un replay no deja su identidad en el resto del proceso.
        $previous = $authenticated ? Auth::guard($this->guard)->user() : null;

        try {
            if ($authenticated) {
                Auth::guard($this->guard)->setUser($user);
            }

            $results = $this->push->execute($this->request(), [[
                'op_id' => $newOpId,
                'method' => $source['method'],
                'path' => $source['path'],
                'idempotency_key' => (string) Str::uuid(),
                'body' => $source['body'],
            ]]);
        } finally {
            if ($authenticated) {
                // El motor descarta los guards resueltos al terminar, así que la
                // restauración se hace sobre el guard vigente y no sobre la
                // instancia que quedó colgada. Un guard no tiene forma genérica
                // de volver a "sin usuario" (`setUser` exige un usuario), así que
                // sin usuario anterior se descartan las instancias resueltas: el
                // próximo `user()` vuelve a resolver desde cero.
                if ($previous !== null) {
                    Auth::guard($this->guard)->setUser($previous);
                } else {
                    Auth::forgetGuards();
                }
            }
        }

        $result = $results[0] ?? [
            'op_id' => $newOpId,
            'status' => 'failed',
            'status_code' => 500,
            'body' => null,
        ];

        $this->recordAudit($opId, $newOpId, $resolvedActor, $result);

        return [
            'source_op_id' => $opId,
            'new_op_id' => $newOpId,
            'status' => (string) $result['status'],
            'status_code' => (int) $result['status_code'],
            'body' => $result['body'],
            'authenticated' => $authenticated,
            'actor' => $resolvedActor,
        ];
    }

    /**
     * Resuelve el usuario con el que corre el replay.
     *
     * Sin authenticator devuelve null: el replay corre sin identidad, que es el
     * comportamiento de siempre. Con authenticator, el identificador es
     * obligatorio y tiene que resolver a un usuario; nada de eso cae a una
     * llamada anónima.
     *
     * @param  string|null  $identifier  El identificador pedido con `--as`.
     * @return Authenticatable|null El usuario resuelto, o null sin authenticator.
     *
     * @throws RuntimeException Cuando falta el identificador o el authenticator no lo resuelve.
     */
    private function resolveUser(?string $identifier): ?Authenticatable
    {
        if ($this->authenticator === null) {
            return null;
        }

        if ($identifier === null || $identifier === '') {
            throw new RuntimeException(
                'Replaying with [sync.replay.authenticator] configured requires an identity: pass [--as=<identifier>].',
            );
        }

        $user = $this->authenticator->resolve($identifier);

        if ($user === null) {
            throw new RuntimeException(sprintf(
                'The configured replay authenticator could not resolve [%s]: the replay was not dispatched.',
                $identifier,
            ));
        }

        return $user;
    }

    /**
     * Borra las operaciones capturadas más viejas que la retención pedida.
     *
     * @param  int  $days  Días de retención; 0 borra todo lo anterior a ahora.
     * @return int La cantidad de filas borradas.
     */
    public function pruneOperations(int $days): int
    {
        return $this->prune(self::OPERATIONS_TABLE, 'occurred_at', $days);
    }

    /**
     * Borra las filas de auditoría más viejas que la retención pedida.
     *
     * @param  int  $days  Días de retención; 0 borra todo lo anterior a ahora.
     * @return int La cantidad de filas borradas.
     */
    public function pruneReplays(int $days): int
    {
        return $this->prune(self::REPLAYS_TABLE, 'replayed_at', $days);
    }

    /**
     * Busca la fila capturada más reciente de una operación.
     *
     * @param  string  $opId  El `op_id` capturado.
     * @return object|null La fila, o null cuando no existe o la tabla falta.
     */
    private function find(string $opId): ?object
    {
        if (! Schema::hasTable(self::OPERATIONS_TABLE)) {
            return null;
        }

        return DB::table(self::OPERATIONS_TABLE)
            ->where('op_id', $opId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * La petición de lote con la que se re-despacha el replay.
     *
     * No lleva token: la identidad no viaja en un header sino en el guard que el
     * replay dejó autenticado mientras dura el despacho. La consola no tiene
     * dispositivo, y el guard configurado es lo que el middleware consulta.
     *
     * @return Request La petición sintética del replay.
     */
    private function request(): Request
    {
        return Request::create(
            '/api/v1/sync/push',
            'POST',
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
    }

    /**
     * Escribe la fila de auditoría del replay.
     *
     * Un fallo acá se reporta y no cambia el desenlace: la escritura del replay ya
     * ocurrió, y esconder eso sería peor que perder la fila de auditoría.
     *
     * @param  string  $sourceOpId  La operación capturada que se replayó.
     * @param  string  $newOpId  La operación nueva que se despachó.
     * @param  string|null  $actor  Quién lo disparó.
     * @param  array{op_id: string, status: string, status_code: int, body: mixed}  $result  El desenlace del replay.
     */
    private function recordAudit(string $sourceOpId, string $newOpId, ?string $actor, array $result): void
    {
        try {
            DB::table(self::REPLAYS_TABLE)->insert([
                'source_op_id' => $sourceOpId,
                'new_op_id' => $newOpId,
                'actor' => $actor,
                'status' => (string) $result['status'],
                'status_code' => (int) $result['status_code'],
                'response' => CapturedPayload::encode($result['body'] ?? null, max(1, $this->maxBytes)),
                'replayed_at' => CarbonImmutable::now()->utc()->toIso8601String(),
            ]);
        } catch (Throwable $exception) {
            // La auditoría no puede borrar un replay que ya se ejecutó.
            report($exception);
        }
    }

    /**
     * Borra las filas de una tabla anteriores al corte.
     *
     * La comparación es de cadenas ISO-8601 UTC, que ordenan igual que el tiempo,
     * así que no hace falta ninguna función de fecha del motor.
     *
     * @param  string  $table  La tabla a purgar.
     * @param  string  $column  La columna de fecha a comparar.
     * @param  int  $days  Días de retención.
     * @return int La cantidad de filas borradas.
     */
    private function prune(string $table, string $column, int $days): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $cutoff = CarbonImmutable::now()->utc()->subDays(max(0, $days))->toIso8601String();

        return (int) DB::table($table)->where($column, '<', $cutoff)->delete();
    }
}
