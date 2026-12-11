<?php

/*
| Escenario compartido de las pruebas de Cobranza (require_once).
| Reutiliza el apoyo de Créditos: crédito REAL por el flujo de Originación, 10,000.00 al 1 % mensual,
| 12 cuotas niveladas de 888.49 con vencimiento el día 15 desde 2026-02-15 (cuota 1 = 100.00 interés +
| 788.49 capital; sin IVA). Agrega gestores, volante, gerente y dos rutas de la sucursal.
*/

use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\Datos\ResultadoAplicacion;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../../Creditos/Soporte/apoyo.php';

if (! function_exists('cobEscenario')) {
    /**
     * @return array<string, mixed> contexto de prepararCreditos + gestor_a, gestor_b, volante, gerente, ruta_1 (A), ruta_2 (B)
     */
    function cobEscenario(TestCase $prueba): array
    {
        $c = prepararCreditos($prueba);
        DB::table('empresas')->where('id', $c['empresa']->id)->update(['zona_horaria' => 'America/Mexico_City']);
        $c['gestor_a'] = cobUsuario($c, 'Ana Gestora');
        $c['gestor_b'] = cobUsuario($c, 'Beto Gestor');
        $c['volante'] = cobUsuario($c, 'Vero Volante');
        $c['gerente'] = cobUsuario($c, 'Gerardo Gerente');
        $c['ruta_1'] = cobRuta($c, 'R1', $c['gestor_a']);
        $c['ruta_2'] = cobRuta($c, 'R2', $c['gestor_b']);

        return $c;
    }

    /** @param  array<string, mixed>  $c */
    function cobUsuario(array $c, string $nombre): User
    {
        $u = User::factory()->create(['name' => $nombre]);
        asignarAmbito($u, $c['empresa'], $c['sucursal']);

        return $u->fresh() ?? $u;
    }

    /** @param  array<string, mixed>  $c */
    function cobRuta(array $c, string $clave, User $titular): Ruta
    {
        $servicio = app(ServicioRutas::class);
        $ruta = $servicio->guardar(null, [
            'clave' => $clave.'-'.Str::upper(Str::random(4)),
            'nombre' => 'Ruta '.$clave,
            'sucursal_id' => $c['sucursal']->id,
            'dias_operacion' => [1, 2, 3, 4, 5, 6, 7],
            'tolerancia_metros' => 30,
            'trayecto' => [[-78.50, 0.0], [-78.49, 0.0]],
            'radio_corredor_metros' => 50,
        ], $c['usuario']);

        return $servicio->asignarGestor($ruta, RolAsignacionRuta::Titular, $titular, $c['usuario']);
    }

    /**
     * Crédito activo (desembolso $fecha) con titular $gestor en $ruta (asignaciones_cartera de Créditos).
     *
     * @param  array<string, mixed>  $c
     */
    function cobCredito(array $c, User $gestor, Ruta $ruta, string $fecha = '2026-01-15'): Credito
    {
        $antes = Carbon::now();
        Carbon::setTestNow('2026-01-10 16:00:00');
        $credito = creditoActivo($c, $fecha);
        DB::transaction(function () use ($credito, $gestor, $ruta, $c): void {
            $bloqueado = Credito::query()->whereKey($credito->id)->lockForUpdate()->firstOrFail();
            app(ServicioCartera::class)->reasignarTitular($bloqueado, $gestor->id, $ruta->id, 'Asignación de prueba', null, $c['usuario']->id);
        });
        Carbon::setTestNow($antes);

        return $credito->fresh() ?? $credito;
    }

    /** Fija el reloj a mediodía (hora de México) de la fecha de negocio dada. */
    function cobHoy(string $fecha, string $hora = '18:00:00'): void
    {
        Carbon::setTestNow($fecha.' '.$hora); // 18:00 UTC = 12:00 America/Mexico_City
    }

    /** Pago aplicado por Créditos con operador y ruta (atribución de KPI). */
    function cobPagar(Credito $credito, string $monto, string $fecha, User $operador, ?int $rutaId = null): ResultadoAplicacion
    {
        return app(ServicioCredito::class)->aplicarPago(new DatosAplicacionPago(
            creditoUuid: $credito->uuid,
            monto: $monto,
            fechaValor: $fecha,
            origenUuid: (string) Str::uuid7(),
            operador: $operador,
            estrategiaExcedente: EstrategiaExcedente::PagoAdelantado,
            rutaId: $rutaId ?? $credito->ruta_id,
        ));
    }

    /**
     * Entrega a un consumidor los eventos outbox pendientes del tipo dado (el relevo no corre en pruebas).
     *
     * @param  list<string>  $tipos
     */
    function cobEntregar(object $consumidor, array $tipos): int
    {
        $n = 0;
        foreach (DB::table('eventos_outbox')->whereIn('tipo', $tipos)->orderBy('id')->get() as $e) {
            $consumidor->handle(new EventoOutbox((string) $e->uuid, $e->empresa_id !== null ? (int) $e->empresa_id : null, (string) $e->tipo,
                (string) $e->agregado_tipo, (int) $e->agregado_id, json_decode((string) $e->carga, true), $e->id_correlacion));
            $n++;
        }

        return $n;
    }
}
