<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use HomeSide\SyncServer\Tests\Fixtures\SyncTestController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

final class EnsureIdempotentRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SyncTestController::reset();

        Route::middleware('sync-idempotency')->post('idempotent', function (Request $request) {
            SyncTestController::$calls++;

            return response()->json([
                'calls' => SyncTestController::$calls,
                'value' => $request->input('value'),
            ]);
        })->name('idempotent.store');
    }

    public function test_the_first_call_runs_and_the_replay_returns_the_stored_response(): void
    {
        $first = $this->withHeader('Idempotency-Key', 'abc-123')->postJson('/idempotent', ['value' => 1]);

        $first->assertOk();
        $this->assertSame(['calls' => 1, 'value' => 1], $first->json());

        $second = $this->withHeader('Idempotency-Key', 'abc-123')->postJson('/idempotent', ['value' => 1]);

        $second->assertOk();
        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, SyncTestController::$calls);
        $this->assertSame('86400', $second->headers->get('Idempotency-TTL'));
    }

    public function test_the_same_key_with_a_different_body_is_a_conflict(): void
    {
        $this->withHeader('Idempotency-Key', 'abc-123')->postJson('/idempotent', ['value' => 1])->assertOk();

        $conflict = $this->withHeader('Idempotency-Key', 'abc-123')->postJson('/idempotent', ['value' => 2]);

        // 409: la misma clave con otro contenido es un conflicto, no una validación.
        $conflict->assertStatus(409);
        $this->assertSame('idempotency_key_conflict', $conflict->json('code'));
        $this->assertSame(1, SyncTestController::$calls);
    }

    public function test_a_missing_key_is_rejected_in_required_mode(): void
    {
        $missing = $this->postJson('/idempotent', ['value' => 1]);

        $missing->assertStatus(422);
        $this->assertSame('idempotency_key_required', $missing->json('code'));
        $this->assertArrayHasKey('Idempotency-Key', $missing->json('errors'));
        $this->assertSame(0, SyncTestController::$calls);
    }

    public function test_optional_mode_passes_through_without_a_key(): void
    {
        Route::middleware('sync-idempotency:optional')->post('optional', function () {
            SyncTestController::$calls++;

            return response()->json(['calls' => SyncTestController::$calls]);
        })->name('idempotent.optional');

        $this->postJson('/optional')->assertOk();

        $this->assertSame(1, SyncTestController::$calls);
    }

    public function test_the_ttl_comes_from_the_configuration(): void
    {
        config(['sync.idempotency.ttl' => 60]);

        $response = $this->withHeader('Idempotency-Key', 'ttl-key')->postJson('/idempotent', ['value' => 1]);

        $response->assertOk();
        $this->assertSame('60', $response->headers->get('Idempotency-TTL'));
    }
}
