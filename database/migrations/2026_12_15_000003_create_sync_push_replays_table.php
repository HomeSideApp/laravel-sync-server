<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de auditoría de replays.
     *
     * Una fila por replay ejecutado: qué operación capturada se replayó, con qué
     * operación nueva, quién lo disparó y cómo terminó. Es la única prueba de que
     * un replay escribió de verdad, así que el comando la escribe siempre.
     *
     * Es idempotente a propósito, igual que las otras tablas del paquete.
     */
    public function up(): void
    {
        if (Schema::hasTable('sync_push_replays')) {
            return;
        }

        Schema::create('sync_push_replays', function (Blueprint $table): void {
            $table->id();
            $table->string('source_op_id');
            $table->string('new_op_id');
            // Quién disparó el replay (`--actor`); null cuando el host no lo dice.
            $table->string('actor')->nullable();
            $table->string('status');
            $table->unsignedInteger('status_code');
            $table->text('response')->nullable();
            // ISO-8601 UTC, recortado a `sync.replay.max_bytes` por el servicio.
            $table->string('replayed_at');

            $table->index('source_op_id');
            $table->index('replayed_at');
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_push_replays');
    }
};
