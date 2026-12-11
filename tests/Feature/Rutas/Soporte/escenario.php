<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\HorarioOperacion;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Permisos as P;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Escenario de pruebas de Rutas.
|
| Reloj fijo: jueves 2026-12-10 16:00 UTC = 10:00 en America/Mexico_City (UTC−6, sin horario de verano).
| Horario de la sucursal: todos los días 08:00–19:00 (America/Mexico_City).
|
| Geometría calculada a mano sobre el ECUADOR (WGS84, a = 6 378 137 m, e² = 0.00669438):
|  - El trayecto planeado va por el ecuador de lng −78.50 a −78.49 (el ecuador es geodésica).
|  - 1° de latitud en el ecuador = a(1−e²)·π/180 = 6 335 439.3 · 0.01745329 = 110 574.3 m
|      Δlat 0.0005° → 55.29 m del trayecto ; 0.0009° → 99.52 m ; 0.0012° → 132.69 m ; 0.0020° → 221.15 m
|  - 1° de longitud en el ecuador = a·π/180 = 111 319.5 m
|      Δlng 0.001° → 111.32 m ; Δlng 0.1° → 11 131.95 m
|  - Ruta: radio de corredor 50 m, tolerancia 30 m ⇒ un punto está "fuera" si
|      (distancia al trayecto − 50) > 30 + precisión.
*/

const TER_LNG = -78.495;
const TER_AHORA = '2026-12-10 16:00:00';

if (! function_exists('terEscenario')) {
    /**
     * @return array{empresa: Empresa, sucursal: Sucursal, gestor: User, ruta: Ruta}
     */
    function terEscenario(?Empresa $empresa = null): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC'));
        $empresa ??= Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);

        $sucursal = Sucursal::factory()->create(['zona_horaria' => 'America/Mexico_City']);
        terHorario($sucursal);

        $gestor = usuarioConPermisos($empresa, terPermisosGestor(), $sucursal);
        $ruta = terRutaConCorredor($sucursal, $gestor);

        return compact('empresa', 'sucursal', 'gestor', 'ruta');
    }

    function terHorario(Sucursal $sucursal, string $apertura = '08:00', string $cierre = '19:00'): void
    {
        foreach (range(1, 7) as $dia) {
            HorarioOperacion::query()->create([
                'sucursal_id' => $sucursal->id, 'dia_semana' => $dia, 'apertura' => $apertura, 'cierre' => $cierre,
                'zona_horaria' => 'America/Mexico_City', 'activo' => true,
            ]);
        }
    }

    /** @return list<string> */
    function terPermisosGestor(): array
    {
        return [P::JORNADA_INICIAR, P::JORNADA_CERRAR, P::JORNADA_VER_PROPIA, P::RASTREO_REGISTRAR, P::VISITA_REGISTRAR,
            P::EVIDENCIA_SUBIR, P::RUTA_VER_PROPIA];
    }

    /** @return list<string> */
    function terPermisosSupervisor(): array
    {
        return [P::RUTA_VER, P::RUTA_CREAR, P::RUTA_EDITAR, P::RUTA_ASIGNAR, P::RUTA_DESACTIVAR, P::JORNADA_VER, P::JORNADA_CERRAR_EQUIPO,
            P::UBICACION_VER_EQUIPO, P::RECORRIDO_VER, P::ALERTA_VER, P::ALERTA_GESTIONAR, P::VISITA_VER, P::VISITA_PLANEAR,
            P::EVIDENCIA_VER, P::RUTA_VER_COBERTURA, P::COBERTURA_CREAR, P::COBERTURA_FINALIZAR, P::COBERTURA_VER];
    }

    function terRutaConCorredor(Sucursal $sucursal, ?User $gestor = null, float $radio = 50, float $tolerancia = 30): Ruta
    {
        $actor = User::factory()->create();
        $servicio = app(ServicioRutas::class);
        $ruta = $servicio->guardar(null, [
            'clave' => 'R-'.Str::upper(Str::random(5)),
            'nombre' => 'Ruta ecuador',
            'sucursal_id' => $sucursal->id,
            'dias_operacion' => [1, 2, 3, 4, 5, 6, 7],
            'tolerancia_metros' => $tolerancia,
            'trayecto' => [[-78.50, 0.0], [-78.49, 0.0]],
            'radio_corredor_metros' => $radio,
        ], $actor);

        if ($gestor !== null) {
            $ruta = $servicio->asignarGestor($ruta, RolAsignacionRuta::Titular, $gestor, $actor);
        }

        return $ruta;
    }

    function terIniciarJornada(User $gestor, Ruta $ruta): JornadaCampo
    {
        return app(ServicioJornadas::class)->iniciar($gestor, $ruta, ['aviso_privacidad_version' => 'v1'], null);
    }

    /**
     * Punto en el meridiano TER_LNG a $lat grados del ecuador, $minutos después de TER_AHORA.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    function terPunto(float $lat, float $minutos, float $precision = 10, array $extra = []): array
    {
        return $extra + [
            'latitud' => $lat,
            'longitud' => TER_LNG,
            'precision_metros' => $precision,
            'capturado_en' => CarbonImmutable::parse(TER_AHORA, 'UTC')->addSeconds((int) round($minutos * 60))->toIso8601String(),
            'origen' => 'gps',
        ];
    }

    /**
     * Cliente con domicilio geolocalizado (consentimiento de geolocalización incluido).
     *
     * @return array{cliente: Cliente, domicilio_id: int}
     */
    function terClienteConDomicilio(Sucursal $sucursal, float $lat, float $lng): array
    {
        $persona = Persona::factory()->create();
        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        $cliente = new Cliente;
        $cliente->forceFill([
            'persona_id' => $persona->id, 'numero_cliente' => 'C-'.Str::random(6), 'sucursal_id' => $sucursal->id, 'estado' => 'activo',
        ])->save();
        $consentimiento = DB::table('consentimientos')->insertGetId([
            'uuid' => (string) Str::uuid7(), 'empresa_id' => $empresaId, 'persona_id' => $persona->id, 'tipo' => 'geolocalizacion',
            'version_texto' => 'v1', 'hash_texto' => str_repeat('a', 64), 'medio' => 'app', 'otorgado_en' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $domicilio = DB::selectOne(
            "INSERT INTO domicilios (uuid, empresa_id, persona_id, tipo, calle, ubicacion, origen_ubicacion, consentimiento_id, vigente, created_at, updated_at)
             VALUES (?, ?, ?, 'particular', 'Calle 1', ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 'gps_dispositivo', ?, true, now(), now()) RETURNING id",
            [(string) Str::uuid7(), $empresaId, $persona->id, $lng, $lat, $consentimiento]
        );

        return ['cliente' => $cliente, 'domicilio_id' => (int) $domicilio->id];
    }
}
