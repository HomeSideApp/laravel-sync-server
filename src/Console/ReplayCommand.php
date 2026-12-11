<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Console;

use HomeSide\SyncServer\Replay\ReplayOperation;
use Illuminate\Console\Command;

/**
 * Muestra o re-despacha una operación capturada.
 *
 * Sin `--apply` sólo imprime lo que se capturó y cómo terminó la primera vez: es
 * de lectura y no necesita el interruptor. Con `--apply` el replay escribe de
 * verdad, así que exige `sync.replay.enabled` en la configuración.
 *
 * Con `sync.replay.authenticator` configurado, `--apply` exige `--as`: el replay
 * corre con ese usuario y el comando se niega a despachar en vez de caer a una
 * llamada anónima. Sin authenticator el replay corre sin identidad y el comando
 * lo avisa, porque sólo alcanza rutas públicas.
 *
 * La salida es una tabla de consola, no una vista: el paquete no trae UI.
 */
final class ReplayCommand extends Command
{
    protected $signature = 'sync:replay
                            {op_id : El id de la operación capturada}
                            {--apply : Re-despacha la operación con una identidad nueva y la audita}
                            {--actor= : Quién dispara el replay, para la auditoría}
                            {--as= : El identificador del usuario con el que corre el replay}';

    protected $description = 'Preview or replay a captured sync push operation.';

    public function handle(ReplayOperation $replay): int
    {
        $opId = (string) $this->argument('op_id');
        $actor = $this->option('actor');
        $actor = is_string($actor) && $actor !== '' ? $actor : null;
        $identifier = $this->option('as');
        $identifier = is_string($identifier) && $identifier !== '' ? $identifier : null;

        if (! (bool) $this->option('apply')) {
            return $this->preview($replay, $opId);
        }

        if ($replay->requiresIdentity() && $identifier === null) {
            $this->error('This replay needs --as=<identifier>: [sync.replay.authenticator] is configured, and a replay never falls back to an anonymous call in that mode.');

            return self::FAILURE;
        }

        $result = $replay->apply($opId, $actor, $identifier);

        $this->info(sprintf(
            'Replayed [%s] as new operation [%s].',
            $result['source_op_id'],
            $result['new_op_id'],
        ));

        if ($result['authenticated']) {
            $this->line(sprintf('Identity: %s.', $result['actor']));
        } else {
            $this->warn('No replay authenticator is configured: the replay ran without an identity, so only public routes answer.');
        }

        $this->line(sprintf('Outcome: %s (%d).', $result['status'], $result['status_code']));

        if ($result['body'] !== null) {
            $this->line('Body: '.$this->payload($result['body']));
        }

        return self::SUCCESS;
    }

    /**
     * Imprime la operación capturada y su desenlace original.
     *
     * @param  ReplayOperation  $replay  El servicio de replay.
     * @param  string  $opId  La operación a mostrar.
     * @return int El código de salida.
     */
    private function preview(ReplayOperation $replay, string $opId): int
    {
        $operation = $replay->preview($opId);

        $this->table(['field', 'value'], [
            ['op_id', $operation['op_id']],
            ['batch_id', $operation['batch_id']],
            ['method', $operation['method']],
            ['path', $operation['path']],
            ['occurred_at', $operation['occurred_at']],
            ['status', $operation['status']],
            ['status_code', (string) $operation['status_code']],
            ['body', $operation['body'] === null ? '' : $this->payload($operation['body'])],
            ['response', $operation['response'] ?? ''],
        ]);

        $this->line('Preview only: pass --apply to replay it with a fresh identity.');

        return self::SUCCESS;
    }

    /**
     * Serializa un cuerpo para la consola.
     *
     * @param  mixed  $body  El cuerpo a imprimir.
     * @return string Su forma textual.
     */
    private function payload(mixed $body): string
    {
        if (is_string($body)) {
            return $body;
        }

        return (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
