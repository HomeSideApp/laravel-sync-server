<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Replay;

/**
 * Convierte un cuerpo a texto guardable y de vuelta.
 *
 * Las dos columnas de cuerpo del replay (`body` y `response`) son texto recortado
 * a `sync.replay.max_bytes`, así que la codificación y el recorte viven en un solo
 * lugar: si el techo cambia, cambia para lo que se guarda y para lo que se lee.
 *
 * El recorte es por bytes, no por caracteres: el techo tiene que ser un techo de
 * almacenamiento, y un cuerpo en UTF-8 ocupa más de un byte por carácter.
 */
final class CapturedPayload
{
    /**
     * Codifica un cuerpo a texto y lo recorta al techo de bytes.
     *
     * @param  mixed  $value  El cuerpo a guardar; null no guarda nada.
     * @param  int  $maxBytes  El techo de bytes.
     * @return string|null El texto recortado, o null cuando no hay cuerpo.
     */
    public static function encode(mixed $value, int $maxBytes): ?string
    {
        if ($value === null) {
            return null;
        }

        $encoded = is_string($value)
            ? $value
            : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! is_string($encoded)) {
            return null;
        }

        $maxBytes = max(1, $maxBytes);

        return strlen($encoded) <= $maxBytes ? $encoded : substr($encoded, 0, $maxBytes);
    }

    /**
     * Decodifica un cuerpo guardado.
     *
     * Un cuerpo recortado no es JSON válido y devuelve null: el replay de un
     * cuerpo más grande que `sync.replay.max_bytes` viaja sin esos bytes, y eso
     * es preferible a fallar el replay entero por un cuerpo incompleto.
     *
     * @param  string|null  $encoded  El texto guardado.
     * @return array<string, mixed>|null El cuerpo decodificado, o null.
     */
    public static function decode(?string $encoded): ?array
    {
        if ($encoded === null || trim($encoded) === '') {
            return null;
        }

        $decoded = json_decode($encoded, true);

        return is_array($decoded) ? $decoded : null;
    }
}
