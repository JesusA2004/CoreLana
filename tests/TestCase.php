<?php

namespace Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\ParallelTesting;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    private static ?string $tokenAlmacenamiento = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->aislarDiscosFalsos();
    }

    /**
     * Storage::fake() usa storage/framework/testing/disks/{disco} y lo VACÍA al iniciar cada prueba:
     * dos procesos de prueba simultáneos (cada agente con su base corelana_tN) se borraban archivos entre
     * sí. Fuera de `--parallel` (que ya da un TEST_TOKEN por proceso) se fija un token único por base y
     * proceso, de modo que la raíz queda en disks/{disco}_test_{base}_{pid}; se elimina al terminar.
     */
    private function aislarDiscosFalsos(): void
    {
        if (! empty($_SERVER['LARAVEL_PARALLEL_TESTING'])) {
            return;
        }

        if (self::$tokenAlmacenamiento === null) {
            $conexion = (string) config('database.default');
            $base = (string) config("database.connections.{$conexion}.database", 'base');
            self::$tokenAlmacenamiento = (preg_replace('/[^A-Za-z0-9_]/', '_', $base) ?? 'base').'_'.getmypid();

            $patron = storage_path('framework/testing/disks/*_test_'.self::$tokenAlmacenamiento);
            register_shutdown_function(static function () use ($patron): void {
                $archivos = new Filesystem;
                foreach (glob($patron, GLOB_ONLYDIR) ?: [] as $directorio) {
                    $archivos->deleteDirectory($directorio);
                }
            });
        }

        $token = self::$tokenAlmacenamiento;
        ParallelTesting::resolveTokenUsing(static fn (): string => $token);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
