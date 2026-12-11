<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Idempotencia\ConflictoIdempotencia;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use App\Nucleo\Outbox\PublicarEventoOutbox;
use App\Nucleo\Outbox\RelevoOutbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
});

describe('Idempotencia', function () {
    it('ejecuta una sola vez y reproduce la respuesta original en reintentos', function () {
        $ejecuciones = 0;
        $operacion = function () use (&$ejecuciones) {
            $ejecuciones++;

            return new ResultadoOperacion(['pago' => 'P-1', 'monto' => '150.00'], 'pago', 10);
        };

        $servicio = app(Idempotencia::class);
        $primera = $servicio->ejecutar('pagos.aplicar', 'clave-1', ['credito' => 'X', 'monto' => '150.00'], $operacion);
        $segunda = $servicio->ejecutar('pagos.aplicar', 'clave-1', ['monto' => '150.00', 'credito' => 'X'], $operacion);

        expect($ejecuciones)->toBe(1)
            ->and($primera->repetida)->toBeFalse()
            ->and($segunda->repetida)->toBeTrue()
            ->and($segunda->respuesta)->toBe(['pago' => 'P-1', 'monto' => '150.00'])
            ->and($segunda->recursoId)->toBe(10);
    });

    it('rechaza reutilizar la clave con contenido distinto', function () {
        $servicio = app(Idempotencia::class);
        $op = fn () => new ResultadoOperacion(['ok' => true]);

        $servicio->ejecutar('pagos.aplicar', 'clave-2', ['monto' => '100.00'], $op);
        $servicio->ejecutar('pagos.aplicar', 'clave-2', ['monto' => '100.01'], $op);
    })->throws(ConflictoIdempotencia::class);

    it('si la operación falla no deja la clave consumida y permite reintentar', function () {
        $servicio = app(Idempotencia::class);

        try {
            $servicio->ejecutar('desembolsos.ejecutar', 'clave-3', ['a' => 1], fn () => throw new RuntimeException('proveedor caído'));
        } catch (RuntimeException) {
        }

        $resultado = $servicio->ejecutar('desembolsos.ejecutar', 'clave-3', ['a' => 1], fn () => new ResultadoOperacion(['ok' => true]));

        expect($resultado->repetida)->toBeFalse();
    });

    it('aísla claves por empresa', function () {
        $otra = Empresa::factory()->create();
        $servicio = app(Idempotencia::class);
        $op = fn () => new ResultadoOperacion(['ok' => true]);

        $servicio->ejecutar('pagos.aplicar', 'misma', ['x' => 1], $op);
        $resultado = app(ContextoEmpresa::class)->ejecutarEn($otra->id, fn () => $servicio->ejecutar('pagos.aplicar', 'misma', ['x' => 2], $op));

        expect($resultado->repetida)->toBeFalse();
    });
});

describe('Folios', function () {
    it('genera folios consecutivos por serie y ámbito sin MAX(id)', function () {
        $folios = app(Folios::class);

        expect($folios->siguiente('recibo', 'SUC01', 'R-', 6))->toBe('R-000001')
            ->and($folios->siguiente('recibo', 'SUC01', 'R-', 6))->toBe('R-000002')
            ->and($folios->siguiente('recibo', 'SUC02', 'R-', 6))->toBe('R-000001')
            ->and($folios->siguiente('credito'))->toBe('00000001');
    });

    it('libera el número si la transacción de negocio revierte', function () {
        $folios = app(Folios::class);
        $folios->siguiente('poliza');

        try {
            DB::transaction(function () use ($folios) {
                $folios->siguiente('poliza');
                throw new RuntimeException('falla');
            });
        } catch (RuntimeException) {
        }

        expect($folios->siguiente('poliza'))->toBe('00000002');
    });
});

describe('Auditoría', function () {
    it('registra con datos sensibles enmascarados y es inmutable', function () {
        app(Auditoria::class)->registrar('clientes.actualizar', $this->empresa, ['rfc' => 'ABCD800101XX1'], ['nombre' => 'Ana', 'password' => 'secreta123']);

        $fila = DB::selectOne('SELECT * FROM bitacoras_auditoria ORDER BY id DESC LIMIT 1');
        $antes = json_decode($fila->valores_antes, true);
        $despues = json_decode($fila->valores_despues, true);

        expect((int) $fila->empresa_id)->toBe($this->empresa->id)
            ->and($antes['rfc'])->toBe('*********1XX1')
            ->and($despues['password'])->not->toContain('secreta');

        DB::statement('SAVEPOINT antes_update');
        expect(fn () => DB::update('UPDATE bitacoras_auditoria SET accion = ?', ['alterada']))->toThrow(QueryException::class);
        DB::statement('ROLLBACK TO SAVEPOINT antes_update');
    });
});

describe('Outbox', function () {
    it('el relevo publica eventos pendientes una vez y los marca publicados', function () {
        Queue::fake();

        $uuid = app(Outbox::class)->registrar('pagos.pago_aplicado', 'pago', 1, ['monto' => '10.00']);

        expect(app(RelevoOutbox::class)->publicarLote())->toBe(1)
            ->and(app(RelevoOutbox::class)->publicarLote())->toBe(0);

        Queue::assertPushed(PublicarEventoOutbox::class, fn ($job) => $job->evento->uuid === $uuid && $job->evento->carga['monto'] === '10.00');
    });

    it('un consumidor procesa cada evento una sola vez', function () {
        $veces = 0;
        $efecto = function () use (&$veces) {
            $veces++;
        };

        $uuid = (string) Str::uuid7();
        ProcesadorIdempotente::unaVez('notificaciones.recibo', $uuid, $efecto);
        ProcesadorIdempotente::unaVez('notificaciones.recibo', $uuid, $efecto);
        ProcesadorIdempotente::unaVez('contabilidad.poliza', $uuid, $efecto);

        expect($veces)->toBe(2);
    });
});
