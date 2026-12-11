<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Feed de deltas
    |--------------------------------------------------------------------------
    |
    | `streams` es la lista de clases que implementan
    | HomeSide\SyncServer\Contracts\SyncStream. Cada stream aporta su bucket (por
    | ejemplo 'lists'), la consulta keyset por `(updated_at, id)`, sus tombstones
    | y el resource que serializa una fila. La app las resuelve desde el
    | contenedor, así que un stream puede recibir dependencias por constructor.
    |
    | `limit` es el tamaño de página por defecto cuando la petición no manda
    | `limit`; `max_limit` es el techo al que se recorta cualquier valor pedido,
    | para que un cliente no pueda pedir la tabla entera de una sola vez.
    |
    */

    'changes' => [
        'streams' => [],
        'limit' => 500,
        'max_limit' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Lote de escrituras offline
    |--------------------------------------------------------------------------
    |
    | Un push re-ejecuta cada operación por el kernel HTTP, así que el lote no
    | reimplementa autenticación, autorización ni validación: corre el mismo
    | middleware y las mismas policies que una llamada directa.
    |
    | La frontera de seguridad es la allowlist de nombres de ruta. Una operación
    | se despacha sólo cuando su `method` + `path` resuelven a una ruta cuyo
    | NOMBRE está en `allowed_routes`; todo lo demás se responde `rejected` sin
    | llegar a ejecutarse. Por defecto la lista está vacía: no se permite nada
    | hasta que la app declare su superficie de escritura.
    |
    | `max_operations` es el techo de operaciones por lote. Un lote más grande
    | es un error del cliente y se rechaza completo con 422.
    |
    */

    'push' => [
        'allowed_routes' => [],
        'max_operations' => 50,

        /*
         * Código con el que se rechaza una operación cuya ruta no está en la
         * lista. 422 por defecto: el lote llegó bien y lo que no se permite es
         * esa operación, así que el cliente puede marcar sólo esa fila.
         */
        'rejected_status' => 422,
    ],

    /*
    |--------------------------------------------------------------------------
    | Concurrencia optimista
    |--------------------------------------------------------------------------
    |
    | `targets` mapea el parámetro de ruta protegido a su modelo, al resource que
    | describe la fila viva y a la clave de entidad con la que se registra un
    | resolver de conflictos. Un parámetro que no esté acá no se valida: el
    | middleware sólo mira los parámetros que la app declara.
    |
    | Ejemplo:
    |
    | 'targets' => [
    |     'item' => [
    |         'model' => App\Models\ListItem::class,
    |         'resource' => App\Http\Resources\ListItemResource::class,
    |         'entity' => 'list_item',
    |     ],
    | ],
    |
    */

    'not_stale' => [
        'targets' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resolutores de conflictos
    |--------------------------------------------------------------------------
    |
    | Un dispositivo offline edita una copia, encola la escritura y la empuja más
    | tarde. Cuando la fila del servidor ya cambió, la respuesta por defecto es
    | `409 stale_write` con la fila viva y el usuario resuelve a mano; esta lista
    | vacía es lo que mantiene ese comportamiento.
    |
    | La app registra un resolver por clave de entidad (clave de entidad => clase
    | que implementa HomeSide\SyncServer\Contracts\SyncConflictResolver). Una
    | entidad sin entrada conserva el 409 manual. El resolver sólo se consulta
    | cuando la escritura ya sería rechazada por obsoleta: una escritura sobre la
    | versión actual de la fila nunca pasa por él.
    |
    | Ejemplo (gana la última escritura, pisando en silencio lo que el otro
    | dispositivo guardó): es una decisión de producto, no un valor por defecto.
    |
    | 'conflict_resolvers' => [
    |     'list_item' => HomeSide\SyncServer\Resolvers\LastWriteWinsResolver::class,
    | ],
    |
    */

    'conflict_resolvers' => [],

    /*
    |--------------------------------------------------------------------------
    | Rutas del paquete
    |--------------------------------------------------------------------------
    |
    | Apagadas por defecto: la app decide el prefijo y el middleware con el que
    | monta los dos endpoints, o registra los suyos apuntando a los controladores
    | del paquete. Al encenderlas quedan `GET {prefix}/changes` y
    | `POST {prefix}/push`.
    |
    */

    'routes' => [
        'enabled' => false,
        'prefix' => 'api/v1/sync',
        'middleware' => ['api'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotencia
    |--------------------------------------------------------------------------
    |
    | Cuántos segundos se guarda la respuesta de una escritura idempotente. Un
    | reintento con la misma `Idempotency-Key` y el mismo cuerpo dentro de esa
    | ventana reproduce la respuesta original en vez de ejecutar dos veces.
    |
    */

    'idempotency' => [
        'ttl' => 86400,

        /*
         * Código con el que se responde cuando llega la misma clave con otro
         * contenido. Es un conflicto del cliente, no una validación: 409 por
         * defecto, y configurable porque hay hosts que ya publicaron 422.
         */
        'conflict_status' => 409,
    ],

    /*
    |--------------------------------------------------------------------------
    | Telemetría de sincronización
    |--------------------------------------------------------------------------
    |
    | Una fila barata por petición de sync (push o pull), agregada por buckets
    | en el comando `sync-telemetry`. Apagada por defecto: es observabilidad del
    | host, no parte del protocolo, y encenderla cuesta una escritura por
    | petición y una migración.
    |
    | Regla que manda sobre todo lo demás: la telemetría NUNCA rompe la
    | sincronización. Cada escritura está envuelta, así que una tabla ausente o
    | una base caída se reportan por el canal de excepciones y el push o el pull
    | siguen respondiendo.
    |
    | `ttl_days` es la retención que usa `sync:telemetry:prune` cuando no se le
    | pasa `--days`. `bucket_minutes` es el ancho con el que se agrupa el
    | resumen; cambiarlo re-agrupa en lectura, no requiere tocar las filas.
    |
    */

    'telemetry' => [
        'enabled' => false,
        'ttl_days' => 7,
        'bucket_minutes' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Replay de operaciones capturadas
    |--------------------------------------------------------------------------
    |
    | `capture` guarda el desenlace de cada operación de un push (verbo, path,
    | clave de idempotencia, cuerpo, estado y respuesta) en `sync_push_operations`.
    | Apagado por defecto porque guarda cuerpos de usuario: encenderlo es una
    | decisión de privacidad del host, no un requisito del protocolo. `max_bytes`
    | recorta cuerpo y respuesta por bytes; un cuerpo recortado se replaya sin los
    | bytes que faltan, así que el techo tiene que cubrir los cuerpos que el host
    | quiera poder repetir.
    |
    | `enabled` es el interruptor del `--apply` de `sync:replay`: sin él el comando
    | sólo muestra lo capturado, porque un replay escribe de verdad. El interruptor
    | no filtra el preview: leer lo capturado no cambia nada.
    |
    | Cada replay deja una fila en `sync_push_replays` (quién, cuándo, con qué
    | operación nueva y cómo terminó). `ttl_days` es la retención que usa
    | `sync:replay:prune` cuando no se le pasa `--days`, y purga las dos tablas.
    |
    | `authenticator` es la clase que implementa
    | HomeSide\SyncServer\Contracts\ReplayAuthenticator: el paquete no conoce el
    | modelo de usuario del host, por eso el host aporta el resolvedor que traduce
    | un identificador a un usuario. Sin authenticator el replay corre sin
    | identidad, y eso sólo vale para rutas públicas (el comando lo avisa). Con
    | authenticator hay que pasar `--as`: el replay corre con ese usuario puesto
    | en el guard y el comando se niega a despachar sin él, en vez de caer en
    | silencio a una llamada anónima.
    |
    | `guard` es el guard contra el que se autentica el replay; por defecto
    | `sanctum`, y configurable porque el host puede usar otro. Un replay nunca
    | deja su identidad en el resto del proceso: el guard vuelve a su usuario
    | anterior al terminar.
    |
    | El paquete no trae UI: el replay es un comando, no una pantalla. Cualquier
    | vista, panel o botón es trabajo del host.
    |
    */

    'replay' => [
        'capture' => false,
        'enabled' => false,
        'ttl_days' => 7,
        'max_bytes' => 16384,
        'authenticator' => null,
        'guard' => 'sanctum',
    ],

];
