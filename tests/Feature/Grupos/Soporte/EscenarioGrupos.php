<?php

namespace Tests\Feature\Grupos\Soporte;

use App\Dominios\Grupos\Enums\CargoIntegrante;
use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Modelos\PoliticaIntegrantesGrupo;
use App\Dominios\Grupos\Servicios\ServicioGrupos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Utilidades compartidas por las pruebas de Grupos.
 */
final class EscenarioGrupos
{
    public static function empresa(): Empresa
    {
        $empresa = Empresa::factory()->create();
        app(ContextoEmpresa::class)->establecer($empresa->id);

        return $empresa;
    }

    /** Persona física con sexo H | M | X | null. */
    public static function persona(?string $sexo = 'M'): Persona
    {
        $persona = Persona::factory()->create();
        DB::table('personas_fisicas')->where('persona_id', $persona->id)->update(['sexo' => $sexo]);

        return $persona;
    }

    /** Política de la empresa para productos grupales. */
    public static function politica(int $minimo, int $maximo, bool $multiples = false): PoliticaIntegrantesGrupo
    {
        return PoliticaIntegrantesGrupo::query()->create([
            'tipo_producto' => 'grupal', 'minimo_integrantes' => $minimo, 'maximo_integrantes' => $maximo, 'permite_multiples_grupos' => $multiples,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function formar(?Sucursal $sucursal = null, array $extra = []): GrupoSolidario
    {
        return app(ServicioGrupos::class)->formar($extra + [
            'nombre' => 'Mujeres emprendedoras',
            'sucursal_id' => ($sucursal ?? Sucursal::factory()->create())->id,
            'dia_reunion' => 2,
            'hora_reunion' => '10:30',
            'lugar_reunion' => 'Casa de la presidenta, Calle Hidalgo 12',
            'fecha_formacion' => '2026-01-05',
        ]);
    }

    /**
     * Grupo activo con $n integrantes (la primera es presidenta). Devuelve [grupo, personas].
     *
     * @param  list<string|null>|null  $sexos
     * @return array{0: GrupoSolidario, 1: list<Persona>}
     */
    public static function grupoActivo(int $n = 3, ?array $sexos = null, ?Sucursal $sucursal = null): array
    {
        $servicio = app(ServicioGrupos::class);
        $grupo = self::formar($sucursal);
        $personas = [];
        for ($i = 0; $i < $n; $i++) {
            $persona = self::persona($sexos[$i] ?? 'M');
            $servicio->agregarIntegrante($grupo, $persona, $i === 0 ? CargoIntegrante::Presidenta : CargoIntegrante::Integrante, '2026-01-05');
            $personas[] = $persona;
        }
        $grupo = $servicio->cambiarEstado($grupo, EstadoGrupo::Activo, 'Grupo completo y capacitado');

        return [$grupo, $personas];
    }
}
