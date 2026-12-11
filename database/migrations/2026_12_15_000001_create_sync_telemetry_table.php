<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de telemetría de sincronización.
     *
     * Es idempotente a propósito: un host que ya publicó su propia copia de
     * esta tabla (o una versión temprana de esta migración) conserva su esquema
     * en vez de fallar por un `create` duplicado.
     */
    public function up(): void
    {
        if (Schema::hasTable('sync_telemetry')) {
            return;
        }

        Schema::create('sync_telemetry', function (Blueprint $table): void {
            $table->id();
            // Momento de la petición en ISO-8601 UTC y su bucket ya recortado:
            // el bucket es una cadena para que el resumen se agrupe en PHP sin
            // funciones de fecha específicas de cada motor.
            $table->string('occurred_at');
            $table->string('bucket_start');
            $table->string('direction'); // push|pull
            // sha256 del id del llamador: identifica clientes distintos sin
            // guardar el id ni ningún dato personal en claro.
            $table->string('client_hash')->nullable();
            $table->unsignedInteger('operations')->default(0);
            $table->unsignedInteger('applied')->default(0);
            $table->unsignedInteger('rejected')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('conflicts')->default(0);
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('status');

            $table->index('bucket_start');
            $table->index(['direction', 'bucket_start']);
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_telemetry');
    }
};
