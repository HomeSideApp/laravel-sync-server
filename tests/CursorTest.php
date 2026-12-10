<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Cursor;
use HomeSide\SyncServer\Tests\Fixtures\Widget;
use Illuminate\Support\Carbon;

final class CursorTest extends TestCase
{
    public function test_it_roundtrips_the_ordering_key(): void
    {
        $cursor = Cursor::encode(['t' => '2026-01-02 03:04:05', 'i' => '42']);

        $this->assertIsString($cursor);
        $this->assertSame(['t' => '2026-01-02 03:04:05', 'i' => '42'], Cursor::decode($cursor));
    }

    public function test_the_wire_format_stays_the_same(): void
    {
        // Un cursor emitido por el cliente que ya está en producción: base64url de
        // {"t":"2026-01-02 03:04:05","i":"42"}.
        $this->assertSame(
            'eyJ0IjoiMjAyNi0wMS0wMiAwMzowNDowNSIsImkiOiI0MiJ9',
            Cursor::encode(['t' => '2026-01-02 03:04:05', 'i' => '42']),
        );
    }

    public function test_initial_key_is_the_oldest_position(): void
    {
        $initial = Cursor::initial();

        $this->assertSame('1970-01-01 00:00:00', $initial['t']);
        $this->assertSame('', $initial['i']);
        $this->assertSame($initial, Cursor::decode(Cursor::encode($initial)));
    }

    public function test_invalid_cursors_decode_to_null(): void
    {
        $this->assertNull(Cursor::decode(null));
        $this->assertNull(Cursor::decode(''));
        $this->assertNull(Cursor::decode('not a cursor'));
        $this->assertNull(Cursor::decode(base64_encode('not json')));
        $this->assertNull(Cursor::decode(rtrim(strtr(base64_encode('{"t":"ayer","i":"1"}'), '+/', '-_'), '=')));
        $this->assertNull(Cursor::decode(rtrim(strtr(base64_encode('{"t":"2026-01-02 03:04:05"}'), '+/', '-_'), '=')));
        $this->assertNull(Cursor::decode(rtrim(strtr(base64_encode('{"t":1,"i":"1"}'), '+/', '-_'), '=')));
    }

    public function test_cursors_keep_the_ordering_pattern(): void
    {
        $first = Cursor::decode(Cursor::encode(['t' => '2026-01-01 10:00:00', 'i' => 'a'])) ?? [];
        $second = Cursor::decode(Cursor::encode(['t' => '2026-01-01 10:00:00', 'i' => 'b'])) ?? [];
        $third = Cursor::decode(Cursor::encode(['t' => '2026-01-01 11:00:00', 'i' => 'a'])) ?? [];

        $this->assertSame(-1, [$first['t'], $first['i']] <=> [$second['t'], $second['i']]);
        $this->assertSame(-1, [$second['t'], $second['i']] <=> [$third['t'], $third['i']]);
        $this->assertSame(
            -1,
            Cursor::initial() <=> ['t' => '2026-01-01 10:00:00', 'i' => 'a'],
        );
    }

    public function test_key_of_a_model_formats_the_version_and_casts_the_id(): void
    {
        $widget = new Widget(['name' => 'widget']);
        $widget->id = 7;
        $widget->updated_at = Carbon::parse('2026-01-02 03:04:05');

        $this->assertSame(
            ['t' => '2026-01-02 03:04:05', 'i' => '7'],
            Cursor::keyOf($widget),
        );
    }
}
