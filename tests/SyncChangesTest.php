<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Cursor;
use HomeSide\SyncServer\SyncChanges;
use HomeSide\SyncServer\Tests\Fixtures\Widget;
use HomeSide\SyncServer\Tests\Fixtures\WidgetStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class SyncChangesTest extends TestCase
{
    public function test_it_merges_two_streams_by_key_order(): void
    {
        $old = $this->widget('w-old', '2026-01-01 10:00:00');
        $this->widget('o-mid', '2026-01-01 11:00:00');
        $this->widget('w-new', '2026-01-01 12:00:00');

        $engine = $this->engine();

        $first = $engine->execute($this->request(), null, 1);

        $this->assertTrue($first['has_more']);
        $this->assertSame([$this->payload($old)], $first['changes']['widgets']);
        $this->assertSame([], $first['changes']['others']);
        $this->assertSame(
            ['t' => '2026-01-01 10:00:00', 'i' => (string) $old->id],
            Cursor::decode($first['cursor']),
        );

        $second = $engine->execute($this->request(), $first['cursor'], 10);

        $this->assertFalse($second['has_more']);
        $this->assertSame('w-new', $second['changes']['widgets'][0]['name']);
        $this->assertSame('o-mid', $second['changes']['others'][0]['name']);
        $this->assertSame(
            ['t' => '2026-01-01 12:00:00', 'i' => (string) Widget::query()->where('name', 'w-new')->value('id')],
            Cursor::decode($second['cursor']),
        );
    }

    public function test_has_more_is_false_when_every_row_fits(): void
    {
        $this->widget('w-one', '2026-01-01 10:00:00');
        $this->widget('w-two', '2026-01-01 11:00:00');

        $page = $this->engine()->execute($this->request(), null, 10);

        $this->assertFalse($page['has_more']);
        $this->assertCount(2, $page['changes']['widgets']);
    }

    public function test_it_respects_the_limit(): void
    {
        $this->widget('w-one', '2026-01-01 10:00:00');
        $this->widget('w-two', '2026-01-01 11:00:00');
        $this->widget('w-three', '2026-01-01 12:00:00');

        $page = $this->engine()->execute($this->request(), null, 2);

        $this->assertCount(2, $page['changes']['widgets']);
        $this->assertTrue($page['has_more']);
        $this->assertSame(
            ['t' => '2026-01-01 11:00:00', 'i' => (string) Widget::query()->where('name', 'w-two')->value('id')],
            Cursor::decode($page['cursor']),
        );
    }

    public function test_it_clamps_the_limit_to_the_configured_maximum(): void
    {
        config(['sync.changes.max_limit' => 2]);

        $this->widget('w-one', '2026-01-01 10:00:00');
        $this->widget('w-two', '2026-01-01 11:00:00');
        $this->widget('w-three', '2026-01-01 12:00:00');

        $page = $this->engine()->execute($this->request(), null, 50);

        $this->assertCount(2, $page['changes']['widgets']);
        $this->assertTrue($page['has_more']);
    }

    public function test_tombstones_are_separate_from_changes(): void
    {
        $live = $this->widget('w-live', '2026-01-01 10:00:00');
        $gone = $this->widget('w-gone', '2026-01-01 11:00:00');
        $gone->delete();

        $page = $this->engine()->execute($this->request(), null, 10);

        $this->assertSame([$this->payload($live)], $page['changes']['widgets']);
        $this->assertSame([(string) $gone->id], $page['deleted']['widgets']);
        $this->assertSame([], $page['deleted']['others']);
    }

    public function test_an_invalid_cursor_is_a_validation_error(): void
    {
        try {
            $this->engine()->execute($this->request(), 'not-a-cursor', 10);
            $this->fail('The invalid cursor was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('since', $exception->errors());
            $this->assertSame('The given sync cursor is not valid.', $exception->errors()['since'][0]);
        }
    }

    public function test_an_empty_feed_starts_at_the_initial_cursor(): void
    {
        $page = $this->engine()->execute($this->request(), null, 10);

        $this->assertSame(Cursor::encode(Cursor::initial()), $page['cursor']);
        $this->assertFalse($page['has_more']);
        $this->assertSame([], $page['changes']['widgets']);
        $this->assertSame([], $page['deleted']['widgets']);
    }

    public function test_the_provider_builds_the_engine_from_the_configured_streams(): void
    {
        config(['sync.changes.streams' => [WidgetStream::class]]);

        $this->widget('w-one', '2026-01-01 10:00:00');

        $page = $this->app->make(SyncChanges::class)->execute($this->request(), null, 10);

        $this->assertSame('w-one', $page['changes']['widgets'][0]['name']);
    }

    private function engine(): SyncChanges
    {
        return new SyncChanges([
            new WidgetStream('widgets', fn (Builder $query) => $query->where('name', 'like', 'w-%')),
            new WidgetStream('others', fn (Builder $query) => $query->where('name', 'like', 'o-%')),
        ]);
    }

    private function widget(string $name, string $updatedAt): Widget
    {
        $widget = new Widget(['name' => $name]);
        $widget->updated_at = Carbon::parse($updatedAt);
        $widget->save();

        return $widget;
    }

    /**
     * @return array{id: string, name: string, updated_at: string}
     */
    private function payload(Widget $widget): array
    {
        return [
            'id' => (string) $widget->id,
            'name' => $widget->name,
            'updated_at' => $widget->updated_at?->toDateTimeString(),
        ];
    }

    private function request(): Request
    {
        return Request::create('/api/v1/sync/changes', 'GET');
    }
}
