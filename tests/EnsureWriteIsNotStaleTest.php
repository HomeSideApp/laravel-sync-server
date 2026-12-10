<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Tests\Fixtures\AcceptingResolver;
use HomeSide\SyncServer\Tests\Fixtures\MergingResolver;
use HomeSide\SyncServer\Tests\Fixtures\TestUser;
use HomeSide\SyncServer\Tests\Fixtures\Widget;
use HomeSide\SyncServer\Tests\Fixtures\WidgetResource;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

final class EnsureWriteIsNotStaleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['sync.not_stale.targets' => [
            'widget' => [
                'model' => Widget::class,
                'resource' => WidgetResource::class,
                'entity' => 'widget',
            ],
        ]]);

        $this->actingAs(new TestUser(['id' => 1]));

        Route::middleware('sync-not-stale')->put('widgets/{widget}', function (Request $request) {
            return response()->json(['data' => ['name' => $request->input('name')]]);
        })->name('widgets.update');
    }

    public function test_a_fresh_version_passes(): void
    {
        $widget = $this->widget();

        $this->withHeader('If-Unmodified-Since', '2026-01-01 10:00:00')
            ->putJson('/widgets/'.$widget->id, ['name' => 'new name'])
            ->assertOk()
            ->assertJsonPath('data.name', 'new name');
    }

    public function test_an_older_version_is_a_stale_write_with_the_live_resource(): void
    {
        $widget = $this->widget();

        $stale = $this->withHeader('If-Unmodified-Since', '2026-01-01 09:00:00')
            ->putJson('/widgets/'.$widget->id, ['name' => 'new name']);

        $stale->assertStatus(409);
        $this->assertSame('stale_write', $stale->json('code'));
        $this->assertSame([
            'id' => (string) $widget->id,
            'name' => 'live name',
            'updated_at' => '2026-01-01 10:00:00',
        ], $stale->json('data'));
        $this->assertSame([], $stale->json('errors'));
        $this->assertStringContainsString('"errors":{}', $stale->getContent());
    }

    public function test_the_body_field_is_a_version_source_too(): void
    {
        $widget = $this->widget();

        $stale = $this->putJson('/widgets/'.$widget->id, [
            'name' => 'new name',
            'updated_at' => '2026-01-01 08:00:00',
        ]);

        $stale->assertStatus(409);
        $this->assertSame('stale_write', $stale->json('code'));
    }

    public function test_a_malformed_header_version_is_a_validation_error(): void
    {
        $widget = $this->widget();

        $invalid = $this->withHeader('If-Unmodified-Since', 'not-a-date')
            ->putJson('/widgets/'.$widget->id, ['name' => 'new name']);

        $invalid->assertStatus(422);
        $this->assertSame('validation_failed', $invalid->json('code'));
        $this->assertArrayHasKey('If-Unmodified-Since', $invalid->json('errors'));
    }

    public function test_a_malformed_body_version_is_a_validation_error(): void
    {
        $widget = $this->widget();

        $invalid = $this->putJson('/widgets/'.$widget->id, [
            'name' => 'new name',
            'updated_at' => ['not', 'a', 'date'],
        ]);

        $invalid->assertStatus(422);
        $this->assertSame('validation_failed', $invalid->json('code'));
        $this->assertArrayHasKey('updated_at', $invalid->json('errors'));
    }

    public function test_an_unversioned_request_passes(): void
    {
        $widget = $this->widget();

        $this->putJson('/widgets/'.$widget->id, ['name' => 'new name'])->assertOk();
    }

    public function test_a_configured_resolver_can_accept_the_write(): void
    {
        config(['sync.conflict_resolvers' => ['widget' => AcceptingResolver::class]]);

        $widget = $this->widget();

        $this->withHeader('If-Unmodified-Since', '2026-01-01 09:00:00')
            ->putJson('/widgets/'.$widget->id, ['name' => 'device name'])
            ->assertOk()
            ->assertJsonPath('data.name', 'device name');
    }

    public function test_a_configured_resolver_can_merge_a_payload(): void
    {
        config(['sync.conflict_resolvers' => ['widget' => MergingResolver::class]]);

        $widget = $this->widget();

        $this->withHeader('If-Unmodified-Since', '2026-01-01 09:00:00')
            ->putJson('/widgets/'.$widget->id, ['name' => 'device name'])
            ->assertOk()
            ->assertJsonPath('data.name', 'merged');
    }

    private function widget(): Widget
    {
        $widget = new Widget(['name' => 'live name']);
        $widget->updated_at = Carbon::parse('2026-01-01 10:00:00');
        $widget->save();

        return $widget;
    }
}
