<?php

declare(strict_types=1);

namespace HomeSide\SyncServer\Tests;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Documenta la regla más importante de la superficie del paquete: no trae UI.
 *
 * No es una preferencia de estilo. Una vista, un componente de Inertia o un
 * asset obligan al host a tener el stack que esa vista usa, y este paquete lo
 * consumen apps que no comparten ninguno. La superficie publicada son clases de
 * dominio, configuración y comandos de artisan; el replay es un comando, nunca
 * una pantalla. Si algo de acá suena a dashboard, no pertenece al paquete.
 */
final class PackageSurfaceTest extends TestCase
{
    /**
     * Las referencias que delatarían una capa de presentación.
     *
     * @var array<int, string>
     */
    private const array UI_REFERENCES = [
        'Blade::',
        'Illuminate\View',
        'Inertia\\',
        '@extends',
        '@section',
        '->view(',
        'View::make',
        'Vite::',
    ];

    public function test_the_package_ships_no_user_interface(): void
    {
        $root = dirname(__DIR__);

        // El paquete publicado no tiene carpeta de vistas ni de assets.
        $this->assertDirectoryDoesNotExist($root.'/resources');

        $found = [];

        // La superficie que se publica: dominio, configuración y migraciones.
        foreach (['src', 'config', 'database'] as $directory) {
            foreach ($this->filesIn($root.'/'.$directory) as $file) {
                if ($this->isUiArtifact($file)) {
                    $found[] = $file;

                    continue;
                }

                $contents = (string) file_get_contents($file);

                foreach (self::UI_REFERENCES as $reference) {
                    if (str_contains($contents, $reference)) {
                        $found[] = $file.': '.$reference;
                    }
                }
            }
        }

        $this->assertSame([], $found);
    }

    public function test_the_package_ships_no_presentation_artifacts(): void
    {
        $root = dirname(__DIR__);
        $found = [];

        foreach ($this->filesIn($root) as $file) {
            if ($this->isUiArtifact($file)) {
                $found[] = $file;
            }
        }

        $this->assertSame([], $found);
    }

    public function test_the_package_requires_no_presentation_stack(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.json'), true);

        $this->assertIsArray($composer);

        $requirements = array_keys((array) ($composer['require'] ?? []));
        $devRequirements = array_keys((array) ($composer['require-dev'] ?? []));
        $packages = array_merge($requirements, $devRequirements);

        foreach ($packages as $package) {
            $this->assertStringNotContainsString('inertia', $package);
            $this->assertStringNotContainsString('view', $package);
            $this->assertStringNotContainsString('blade', $package);
        }
    }

    /**
     * Si el archivo es un artefacto de presentación por su extensión.
     */
    private function isUiArtifact(string $file): bool
    {
        $name = strtolower(basename($file));

        return str_ends_with($name, '.blade.php')
            || str_ends_with($name, '.vue')
            || str_ends_with($name, '.jsx')
            || str_ends_with($name, '.tsx')
            || str_ends_with($name, '.css')
            || str_ends_with($name, '.scss');
    }

    /**
     * Todos los archivos del paquete, sin vendor ni metadatos de git.
     *
     * @return array<int, string>
     */
    private function filesIn(string $root): array
    {
        $excluded = ['vendor', '.git', '.idea', '.phpunit.cache'];
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            $relative = ltrim(str_replace($root, '', $path), DIRECTORY_SEPARATOR);

            foreach ($excluded as $directory) {
                if (str_starts_with($relative, $directory.DIRECTORY_SEPARATOR) || $relative === $directory) {
                    continue 2;
                }
            }

            if ($entry->isFile()) {
                $files[] = $path;
            }
        }

        sort($files);

        return $files;
    }
}
