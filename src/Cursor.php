<?php

declare(strict_types=1);

namespace HomeSide\SyncServer;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Codifica y decodifica el cursor opaco del feed de deltas.
 *
 * El payload lleva el `updated_at` y el `id` de la última fila emitida, así la
 * siguiente llamada continúa exactamente en la misma tupla `(updated_at, id)`.
 * Las dos mitades van envueltas en base64url y la forma no se documenta a
 * propósito: el cliente trata el valor como un token opaco, así que la clave de
 * orden puede cambiar sin romperlo.
 *
 * El formato de cable es el mismo que usa el cliente offline, de modo que un
 * cursor emitido antes de este paquete se sigue leyendo igual.
 */
final class Cursor
{
    /**
     * La posición más vieja representable, usada cuando el feed arranca sin filas.
     */
    public const string INITIAL_TIMESTAMP = '1970-01-01 00:00:00';

    private const string TIMESTAMP_PATTERN = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    /**
     * Construye la clave que representa "todavía no se emitió nada".
     *
     * @return array{t: string, i: string} La clave inicial.
     */
    public static function initial(): array
    {
        return ['t' => self::INITIAL_TIMESTAMP, 'i' => ''];
    }

    /**
     * Codifica la clave de orden de la última fila emitida.
     *
     * @param  array{t?: mixed, i?: mixed}  $key  La clave `(updated_at, id)`.
     * @return string El cursor opaco.
     */
    public static function encode(array $key): string
    {
        $payload = json_encode([
            't' => (string) ($key['t'] ?? self::INITIAL_TIMESTAMP),
            'i' => (string) ($key['i'] ?? ''),
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /**
     * Decodifica un cursor recibido del cliente.
     *
     * Un cursor ausente, vacío o roto no es una posición: devuelve null para que
     * el motor lo convierta en un error de validación y nunca en un feed desde
     * cero por accidente.
     *
     * @param  string|null  $cursor  El cursor opaco.
     * @return array{t: string, i: string}|null La clave de orden, o null cuando el cursor no sirve.
     */
    public static function decode(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $base64 = strtr($cursor, '-_', '+/');
        $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);

        $json = base64_decode($base64, true);

        if ($json === false) {
            return null;
        }

        try {
            $payload = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($payload)) {
            return null;
        }

        $timestamp = $payload['t'] ?? null;
        $id = $payload['i'] ?? null;

        if (! is_string($timestamp) || ! is_string($id) || preg_match(self::TIMESTAMP_PATTERN, $timestamp) !== 1) {
            return null;
        }

        return ['t' => $timestamp, 'i' => $id];
    }

    /**
     * Lee la clave de orden de una fila sincronizada.
     *
     * Toda consulta del feed ya exige `updated_at`, así que una fila sin versión
     * es un error de programación y no un estado que el feed pueda describir.
     *
     * @return array{t: string, i: string} La clave `(updated_at, id)` de la fila.
     *
     * @throws RuntimeException Cuando la fila no lleva `updated_at`.
     */
    public static function keyOf(Model $model): array
    {
        $updatedAt = $model->getAttribute('updated_at');

        $timestamp = match (true) {
            $updatedAt instanceof DateTimeInterface => $updatedAt->format('Y-m-d H:i:s'),
            is_string($updatedAt) => $updatedAt,
            default => throw new RuntimeException('Every synced row must carry a non-null updated_at.'),
        };

        return ['t' => $timestamp, 'i' => (string) $model->getKey()];
    }
}
