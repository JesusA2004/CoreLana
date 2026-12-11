<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\ServicioPeriodos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

/*
| Invariantes garantizados por PostgreSQL aun si se omite el servicio (SQL directo).
*/

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $this->periodo = app(ServicioPeriodos::class)->obtenerParaFecha(E::fecha('2026-03-01'));
    $this->caja = E::cuenta('1.1.01');
    $this->otros = E::cuenta('2.3.05');
    $this->ingresos = E::cuenta('4.3.02');
});

function contInsertarPolizaCruda(int $empresaId, int $periodoId, string $fecha = '2026-03-10', string $estado = 'borrador'): int
{
    return (int) DB::selectOne(
        "INSERT INTO polizas (uuid, empresa_id, tipo, fecha_contable, periodo_id, estado, moneda, tipo_cambio, concepto, folio, contabilizada_en, created_at, updated_at)
         VALUES (?, ?, 'diario', ?, ?, ?, 'MXN', 1, 'cruda', ?, ?, now(), now()) RETURNING id",
        [(string) Str::uuid7(), $empresaId, $fecha, $periodoId, $estado, $estado === 'contabilizada' ? 'X-'.Str::random(6) : null, $estado === 'contabilizada' ? now() : null]
    )->id;
}

function contInsertarPartidaCruda(int $empresaId, int $polizaId, int $linea, int $cuentaId, string $cargo, string $abono, ?string $terceroTipo = null, ?int $terceroId = null): void
{
    DB::insert(
        "INSERT INTO partidas_contables (empresa_id, poliza_id, numero_linea, cuenta_id, cargo, abono, moneda, tercero_tipo, tercero_id)
         VALUES (?, ?, ?, ?, ?, ?, 'MXN', ?, ?)",
        [$empresaId, $polizaId, $linea, $cuentaId, $cargo, $abono, $terceroTipo, $terceroId]
    );
}

it('el trigger diferido rechaza una póliza contabilizada descuadrada insertada por SQL directo', function () {
    $mensaje = E::errorBd(function () {
        $id = contInsertarPolizaCruda($this->empresa->id, $this->periodo->id);
        contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->caja->id, '100.00', '0', 'caja', 1);
        contInsertarPartidaCruda($this->empresa->id, $id, 2, $this->otros->id, '0', '90.00');
        // El UPDATE pasa (la verificación es diferida)...
        DB::update("UPDATE polizas SET estado = 'contabilizada', folio = 'D-X', contabilizada_en = now() WHERE id = ?", [$id]);
        // ...y falla al forzar la verificación (equivalente al COMMIT).
        DB::statement('SET CONSTRAINTS polizas_cuadre IMMEDIATE');
    });

    expect($mensaje)->toContain('descuadrada');
});

it('una póliza cuadrada insertada por SQL directo sí pasa la verificación diferida', function () {
    $id = contInsertarPolizaCruda($this->empresa->id, $this->periodo->id);
    contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->caja->id, '100.00', '0', 'caja', 1);
    contInsertarPartidaCruda($this->empresa->id, $id, 2, $this->otros->id, '0', '100.00');
    DB::update("UPDATE polizas SET estado = 'contabilizada', folio = 'D-Y', contabilizada_en = now() WHERE id = ?", [$id]);
    DB::statement('SET CONSTRAINTS polizas_cuadre IMMEDIATE');
    DB::statement('SET CONSTRAINTS polizas_cuadre DEFERRED');

    expect(Poliza::query()->find($id)->estaContabilizada())->toBeTrue();
});

it('una póliza contabilizada sin partidas falla en la verificación diferida', function () {
    $mensaje = E::errorBd(function () {
        contInsertarPolizaCruda($this->empresa->id, $this->periodo->id, estado: 'contabilizada');
        DB::statement('SET CONSTRAINTS polizas_cuadre IMMEDIATE');
    });

    expect($mensaje)->toContain('menos de dos partidas');
});

it('el COMMIT real de una transacción con póliza descuadrada falla y no deja rastro', function () {
    // Conexión independiente (fuera de la transacción envolvente de RefreshDatabase).
    config(['database.connections.pgsql_commit_contabilidad' => config('database.connections.'.config('database.default'))]);
    $c = DB::connection('pgsql_commit_contabilidad');
    $clave = 'CMT'.Str::upper(Str::random(6));

    $c->beginTransaction();
    $empresaId = (int) $c->selectOne("INSERT INTO empresas (uuid, clave, razon_social, nombre_comercial, created_at, updated_at) VALUES (?, ?, 'Prueba commit', 'Prueba commit', now(), now()) RETURNING id", [(string) Str::uuid7(), $clave])->id;
    $catalogoId = (int) $c->selectOne("INSERT INTO catalogos_contables (uuid, empresa_id, nombre, version, vigente, created_at, updated_at) VALUES (?, ?, 'c', 1, true, now(), now()) RETURNING id", [(string) Str::uuid7(), $empresaId])->id;
    $cuentaA = (int) $c->selectOne("INSERT INTO cuentas_contables (uuid, empresa_id, catalogo_id, codigo, nombre, nivel, naturaleza, tipo, acepta_movimientos) VALUES (?, ?, ?, '1', 'A', 1, 'deudora', 'activo', true) RETURNING id", [(string) Str::uuid7(), $empresaId, $catalogoId])->id;
    $cuentaB = (int) $c->selectOne("INSERT INTO cuentas_contables (uuid, empresa_id, catalogo_id, codigo, nombre, nivel, naturaleza, tipo, acepta_movimientos) VALUES (?, ?, ?, '2', 'B', 1, 'acreedora', 'pasivo', true) RETURNING id", [(string) Str::uuid7(), $empresaId, $catalogoId])->id;
    $periodoId = (int) $c->selectOne("INSERT INTO periodos_contables (uuid, empresa_id, anio, mes, fecha_inicio, fecha_fin, estado) VALUES (?, ?, 2026, 3, '2026-03-01', '2026-03-31', 'abierto') RETURNING id", [(string) Str::uuid7(), $empresaId])->id;
    $polizaId = (int) $c->selectOne("INSERT INTO polizas (uuid, empresa_id, tipo, fecha_contable, periodo_id, estado, moneda, concepto) VALUES (?, ?, 'diario', '2026-03-05', ?, 'borrador', 'MXN', 'x') RETURNING id", [(string) Str::uuid7(), $empresaId, $periodoId])->id;
    $c->insert("INSERT INTO partidas_contables (empresa_id, poliza_id, numero_linea, cuenta_id, cargo, abono, moneda) VALUES (?, ?, 1, ?, 50, 0, 'MXN')", [$empresaId, $polizaId, $cuentaA]);
    $c->insert("INSERT INTO partidas_contables (empresa_id, poliza_id, numero_linea, cuenta_id, cargo, abono, moneda) VALUES (?, ?, 2, ?, 0, 49.99, 'MXN')", [$empresaId, $polizaId, $cuentaB]);
    $c->update("UPDATE polizas SET estado = 'contabilizada', folio = 'D-1', contabilizada_en = now() WHERE id = ?", [$polizaId]);

    $error = null;
    try {
        $c->getPdo()->commit();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    DB::purge('pgsql_commit_contabilidad');

    expect($error)->toContain('descuadrada');

    $verificacion = DB::connection('pgsql_commit_contabilidad');
    expect($verificacion->selectOne('SELECT count(*) AS n FROM empresas WHERE clave = ?', [$clave])->n)->toBe(0);
    DB::purge('pgsql_commit_contabilidad');
});

it('una póliza contabilizada y sus partidas son inmutables (UPDATE/DELETE/INSERT)', function () {
    $poliza = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '250.00']]);
    $partida = PartidaContable::query()->where('poliza_id', $poliza->id)->firstOrFail();

    expect(E::errorBd(fn () => DB::update('UPDATE polizas SET concepto = ? WHERE id = ?', ['alterado', $poliza->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::delete('DELETE FROM polizas WHERE id = ?', [$poliza->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::update('UPDATE partidas_contables SET cargo = 1 WHERE id = ?', [$partida->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::delete('DELETE FROM partidas_contables WHERE id = ?', [$partida->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $poliza->id, 9, $this->otros->id, '5.00', '0')))->toContain('ya está contabilizada')
        ->and(E::errorBd(fn () => DB::update("UPDATE polizas SET estado = 'borrador' WHERE id = ?", [$poliza->id])))->toContain('inmutable');

    // Eloquent también queda bloqueado por la base de datos.
    expect(E::errorBd(fn () => $poliza->forceFill(['concepto' => 'otro'])->save()))->toContain('inmutable');
});

it('un periodo cerrado rechaza pólizas por SQL directo', function () {
    $servicio = app(ServicioPeriodos::class);
    E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '10.00']]);
    $servicio->iniciarCierre($this->periodo);
    $servicio->cerrar($this->periodo->refresh());

    expect(E::errorBd(fn () => contInsertarPolizaCruda($this->empresa->id, $this->periodo->id)))->toContain('cerrado')
        ->and(E::errorBd(fn () => DB::update("UPDATE periodos_contables SET estado = 'en_cierre' WHERE id = ?", [$this->periodo->id])))->toContain('Transición de periodo no permitida')
        ->and(E::errorBd(fn () => DB::delete('DELETE FROM periodos_contables WHERE id = ?', [$this->periodo->id])))->toContain('no se eliminan');
});

it('solo cuentas de detalle, activas, de la misma empresa y con auxiliar cuando se exige aceptan partidas', function () {
    $acumulativa = E::cuenta('1.1');
    $id = contInsertarPolizaCruda($this->empresa->id, $this->periodo->id);

    expect(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $acumulativa->id, '1.00', '0')))->toContain('acumulativa')
        ->and(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->caja->id, '1.00', '0')))->toContain('requiere auxiliar');

    $this->otros->forceFill(['activa' => false])->save();
    expect(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->otros->id, '1.00', '0')))->toContain('inactiva');

    $otraEmpresa = Empresa::factory()->create();
    expect(E::errorBd(fn () => contInsertarPartidaCruda($otraEmpresa->id, $id, 1, $this->ingresos->id, '1.00', '0')))->toContain('empresas distintas');

    $cuentaAjena = app(ContextoEmpresa::class)->ejecutarEn($otraEmpresa->id, function () {
        app(InstalarCatalogoBase::class)->ejecutar();

        return E::cuenta('4.3.02');
    });
    expect(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $cuentaAjena->id, '1.00', '0')))->toContain('otra empresa');
});

it('cada partida tiene exactamente uno de cargo o abono positivo', function () {
    $id = contInsertarPolizaCruda($this->empresa->id, $this->periodo->id);

    expect(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->ingresos->id, '1.00', '1.00')))->toContain('check constraint')
        ->and(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->ingresos->id, '0', '0')))->toContain('check constraint')
        ->and(E::errorBd(fn () => contInsertarPartidaCruda($this->empresa->id, $id, 1, $this->ingresos->id, '-5.00', '0')))->toContain('check constraint');
});

it('una cuenta con movimientos no cambia su estructura y una de detalle no admite subcuentas', function () {
    E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '10.00']]);

    expect(E::errorBd(fn () => DB::update("UPDATE cuentas_contables SET naturaleza = 'deudora' WHERE id = ?", [$this->otros->id])))->toContain('ya tiene movimientos')
        ->and(E::errorBd(fn () => DB::insert(
            "INSERT INTO cuentas_contables (uuid, empresa_id, catalogo_id, codigo, nombre, nivel, padre_id, naturaleza, tipo, acepta_movimientos)
             VALUES (?, ?, ?, '2.3.05.01', 'hija', 0, ?, 'acreedora', 'pasivo', true)",
            [(string) Str::uuid7(), $this->empresa->id, $this->otros->catalogo_id, $this->otros->id]
        )))->toContain('no puede tener subcuentas');
});
