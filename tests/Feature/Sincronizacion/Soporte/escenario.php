<?php

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\CobroDelDiaDispositivo;
use App\Dominios\Sincronizacion\Datos\ElementoCarteraDispositivo;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Permisos as PS;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Rutas/Soporte/escenario.php';

/*
| Escenario de Sincronización: reutiliza el de Rutas (reloj fijo 2026-12-10 16:00 UTC, empresa, sucursal con
| horario, gestor titular de una ruta) y agrega los permisos de sincronización, un supervisor y manejadores de
| prueba (registrados con la etiqueta, igual que lo harán Pagos/Desembolsos).
*/

if (! function_exists('sinEscenario')) {
    /** @return list<string> */
    function sinPermisosGestor(): array
    {
        return [PS::SINCRONIZAR_PROPIO, PS::OPERAR_OFFLINE, PS::OPERACION_VER_PROPIA, PS::FOLIO_RESERVAR, PS::FOLIO_REPORTAR, PS::IMPRESION_REGISTRAR];
    }

    /**
     * @return array<string, mixed>
     */
    function sinEscenario(?Empresa $empresa = null): array
    {
        $e = terEscenario($empresa);
        usuarioConPermisos($e['empresa'], sinPermisosGestor(), $e['sucursal'], $e['gestor']);
        $supervisor = usuarioConPermisos($e['empresa'], [PS::REVISION_VER, PS::REVISION_RESOLVER, PS::ESTADISTICA_VER, ...sinPermisosGestor()], $e['sucursal']);

        app()->tag([ManejadorPruebaFalla::class, ManejadorPruebaIntermitente::class, ManejadorPruebaOrden::class], ManejadorOperacionOffline::ETIQUETA);
        ManejadorPruebaIntermitente::$fallasRestantes = 0;
        ManejadorPruebaOrden::$orden = [];

        return $e + ['supervisor' => $supervisor];
    }

    /** @return array<string, string> */
    function sinEncabezados(User $usuario, Empresa $empresa, ?string $equipo = null): array
    {
        return encabezadosApi($usuario, $empresa, $equipo ?? 'equipo-sinc-'.$usuario->id.'-0000000000');
    }

    function sinDispositivo(User $usuario): Dispositivo
    {
        /** @var Dispositivo $d */
        $d = Dispositivo::query()->withoutGlobalScopes()->where('usuario_id', $usuario->id)->orderByDesc('id')->firstOrFail();

        return $d;
    }

    /**
     * @param  array<string, mixed>  $carga
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    function sinOp(string $tipo, array $carga, array $extra = []): array
    {
        return $extra + [
            'uuid_cliente' => (string) Str::uuid7(),
            'tipo' => $tipo,
            'capturado_en' => CarbonImmutable::now()->subMinutes(30)->toIso8601String(),
            'carga' => $carga,
        ];
    }

    /** @return array<string, mixed> */
    function sinCargaVisita(mixed $ruta, array $extra = []): array
    {
        return $extra + ['resultado' => 'contactado', 'ruta_uuid' => $ruta->uuid, 'latitud' => 0.0, 'longitud' => TER_LNG, 'precision_metros' => 8];
    }

    function sinOperacion(string $uuidCliente): object
    {
        return DB::table('operaciones_offline')->where('uuid_cliente', $uuidCliente)->first() ?? throw new RuntimeException('operación no encontrada');
    }
}

/** Manejador que escribe y luego falla: el efecto parcial debe revertirse y la operación quedar en revisión. */
final class ManejadorPruebaFalla implements ManejadorOperacionOffline
{
    public function tipo(): string
    {
        return 'prueba_falla';
    }

    public function reglas(): array
    {
        return [];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        DB::table('configuraciones')->insert([
            'empresa_id' => $operacion->empresa_id, 'clave' => 'prueba.efecto_parcial', 'tipo' => 'texto', 'valor' => '"x"',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        throw new RuntimeException('Fallo simulado del manejador');
    }
}

/** Falla técnica FUERA del manejador (al obtener reglas) las primeras N veces y luego aplica. */
final class ManejadorPruebaIntermitente implements ManejadorOperacionOffline
{
    public static int $fallasRestantes = 0;

    public static int $aplicaciones = 0;

    public function tipo(): string
    {
        return 'prueba_intermitente';
    }

    public function reglas(): array
    {
        if (self::$fallasRestantes > 0) {
            self::$fallasRestantes--;

            throw new RuntimeException('Base de datos no disponible (simulado)');
        }

        return ['monto' => ['required', 'string']];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        self::$aplicaciones++;

        return ResultadoAplicacionOffline::aplicada(['efecto_uuid' => $operacion->uuid]);
    }
}

/** Registra el orden de aplicación y observa si hay predecesoras sin aplicar. */
final class ManejadorPruebaOrden implements ManejadorOperacionOffline
{
    /** @var list<int|null> */
    public static array $orden = [];

    public function tipo(): string
    {
        return 'prueba_orden';
    }

    public function reglas(): array
    {
        return [];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        self::$orden[] = $operacion->secuencia;

        return $operacion->predecesorasSinAplicar()->isNotEmpty()
            ? ResultadoAplicacionOffline::conObservacion('predecesoras_pendientes', 'Llegó antes que operaciones anteriores del mismo crédito.')
            : ResultadoAplicacionOffline::aplicada();
    }
}

/** Cartera de prueba (lo que implementará Créditos). */
final class CarteraPrueba implements FuenteCarteraDispositivo
{
    /** @var list<ElementoCarteraDispositivo> */
    public static array $elementos = [];

    public function cartera(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        return self::$elementos;
    }

    public function cobrosDelDia(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        foreach (self::$elementos as $e) {
            yield new CobroDelDiaDispositivo($e->creditoUuid, 3, '2026-12-10', $e->cuotaMonto, '0', $e->datoCorteEn);
        }
    }
}
