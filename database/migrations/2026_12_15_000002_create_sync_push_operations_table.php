<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla con el desenlace de cada operación de un push.
     *
     * Es idempotente a propósito: un host que ya publicó su propia copia de
     * esta tabla (o una versión temprana de esta migración) conserva su esquema
     * en vez de fallar por un `create` duplicado.
     */
    public function up(): void
    {
        if (Schema::hasTable('sync_push_operations')) {
            return;
        }

        Schema::create('sync_push_operations', function (Blueprint $table): void {
            $table->id();
            // El lote del que salió la operación y la operación misma, con los
            // ids que el dispositivo mandó: son la clave con la que después se
            // pide un preview o un replay.
            $table->string('batch_id');
            $table->string('op_id');
            $table->string('method');
            $table->string('path');
            $table->string('idempotency_key');
            // Cuerpo y respuesta son texto recortado a `sync.replay.max_bytes`:
            // la tabla guarda cuerpos de usuario, así que no crece sin techo.
            $table->text('body')->nullable();
            $table->string('status');
            $table->unsignedInteger('status_code');
            $table->text('response')->nullable();
            // sha256 del id del llamador: identifica clientes distintos sin
            // guardar el id ni ningún dato personal en claro.
            $table->string('client_hash')->nullable();
            // ISO-8601 UTC, como en la telemetría: ordena igual que el tiempo
            // sin funciones de fecha específicas de cada motor.
            $table->string('occurred_at');

            $table->index('op_id');
            $table->index('batch_id');
            $table->index('occurred_at');
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_push_operations');
    }
};
