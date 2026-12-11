<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Http\Recursos;

use App\Dominios\Grupos\Datos\ConteoSexo;
use App\Dominios\Grupos\Modelos\CicloGrupo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Modelos\IntegranteGrupo;
use App\Dominios\Grupos\Modelos\ParticipacionCiclo;
use App\Dominios\Grupos\Modelos\PoliticaIntegrantesGrupo;
use App\Dominios\Grupos\Servicios\ServicioGrupos;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Models\User;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Closure;

/**
 * Serialización pública de Grupos: solo uuid (nunca ids internos), sin PII completa de integrantes
 * (nombre para mostrar y uuid de persona/cliente).
 */
final class PresentadorGrupos
{
    /** Llaves foráneas del grupo → tabla del uuid (precarga en lote para listados). */
    private const REFERENCIAS_GRUPO = [
        'sucursal_id' => 'sucursales', 'nodo_id' => 'nodos_operativos', 'producto_crediticio_id' => 'productos_crediticios',
        'promotor_usuario_id' => 'users', 'coordinador_usuario_id' => 'users',
    ];

    /** @var array<int, ConteoSexo>|null */
    private static ?array $conteos = null;

    /** @var array<int, array{latitud: string, longitud: string}>|null */
    private static ?array $ubicaciones = null;

    /**
     * Ejecuta $bloque (serialización de una página de grupos) con uuid de referencias, conteos por
     * sexo y ubicaciones precargados en lote: número de consultas constante por página.
     *
     * @template R
     *
     * @param  iterable<GrupoSolidario>  $grupos
     * @param  Closure(): R  $bloque
     * @return R
     */
    public static function conPrecarga(iterable $grupos, Closure $bloque): mixed
    {
        $grupos = is_array($grupos) ? array_values($grupos) : iterator_to_array($grupos, false);
        $ids = array_map(fn (GrupoSolidario $g) => (int) $g->id, $grupos);
        $servicio = app(ServicioGrupos::class);
        self::$conteos = $servicio->conteosPorSexo($ids);
        self::$ubicaciones = $servicio->ubicaciones($ids);

        try {
            return PrecargaUuids::durante($grupos, self::REFERENCIAS_GRUPO, $bloque);
        } finally {
            self::$conteos = null;
            self::$ubicaciones = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function grupo(GrupoSolidario $g, bool $detalle = false): array
    {
        $servicio = app(ServicioGrupos::class);
        $datos = [
            'uuid' => $g->uuid,
            'clave' => $g->clave,
            'nombre' => $g->nombre,
            'estado' => $g->estado->value,
            'sucursal_uuid' => PrecargaUuids::uuid('sucursales', $g->sucursal_id, fn () => Sucursal::query()->whereKey($g->sucursal_id)->value('uuid')),
            'nodo_uuid' => PrecargaUuids::uuid('nodos_operativos', $g->nodo_id, fn () => NodoOperativo::query()->whereKey($g->nodo_id)->value('uuid')),
            'producto_uuid' => PrecargaUuids::uuid('productos_crediticios', $g->producto_crediticio_id, fn () => ProductoCrediticio::query()->whereKey($g->producto_crediticio_id)->value('uuid')),
            'promotor_uuid' => PrecargaUuids::uuid('users', $g->promotor_usuario_id, fn () => User::query()->whereKey($g->promotor_usuario_id)->value('uuid')),
            'coordinador_uuid' => PrecargaUuids::uuid('users', $g->coordinador_usuario_id, fn () => User::query()->whereKey($g->coordinador_usuario_id)->value('uuid')),
            'reunion' => [
                'dia' => $g->dia_reunion,
                'hora' => $g->hora_reunion !== null ? substr($g->hora_reunion, 0, 5) : null,
                'lugar' => $g->lugar_reunion,
                'ubicacion' => self::$ubicaciones !== null ? (self::$ubicaciones[$g->id] ?? null) : $servicio->ubicacion($g),
            ],
            'ciclo_actual' => $g->ciclo_actual,
            'fecha_formacion' => $g->fecha_formacion->toDateString(),
            'fecha_disolucion' => $g->fecha_disolucion?->toDateString(),
            'garantia_solidaria' => $g->garantia_solidaria,
            'garantia_cruzada' => $g->garantia_cruzada,
            'integrantes' => (self::$conteos !== null ? (self::$conteos[$g->id] ?? new ConteoSexo(0, 0, 0, 0)) : $servicio->conteoPorSexo($g))->aArreglo(),
        ];
        if ($detalle) {
            $datos['integrantes_activas'] = IntegranteGrupo::query()->with(['persona', 'cliente'])
                ->where('grupo_solidario_id', $g->id)->whereNull('fecha_baja')->orderBy('id')->get()
                ->map(fn (IntegranteGrupo $i) => self::integrante($i))->all();
        }

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    public static function integrante(IntegranteGrupo $i): array
    {
        return [
            'uuid' => $i->uuid,
            'persona_uuid' => $i->persona->uuid,
            'nombre' => $i->persona->nombre_completo,
            'cliente_uuid' => $i->cliente?->uuid,
            'numero_cliente' => $i->cliente?->numero_cliente,
            'cargo' => $i->cargo->value,
            'fecha_alta' => $i->fecha_alta->toDateString(),
            'fecha_baja' => $i->fecha_baja?->toDateString(),
            'motivo_baja' => $i->motivo_baja,
            'ciclo_ingreso' => $i->ciclo_ingreso,
            'ciclo_baja' => $i->ciclo_baja,
            'garante_solidario' => $i->garante_solidario,
            'activa' => $i->activo(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function ciclo(CicloGrupo $c): array
    {
        return [
            'uuid' => $c->uuid,
            'numero' => $c->numero,
            'estado' => $c->estado->value,
            'fecha_inicio' => $c->fecha_inicio->toDateString(),
            'fecha_fin' => $c->fecha_fin?->toDateString(),
            'producto_uuid' => $c->producto_crediticio_id !== null ? ProductoCrediticio::query()->whereKey($c->producto_crediticio_id)->value('uuid') : null,
            'integrantes_al_inicio' => $c->integrantes_al_inicio,
            'tiene_credito_grupal' => $c->credito_grupal_id !== null,
            'motivo_cierre' => $c->motivo_cierre,
            'participaciones' => $c->participaciones()->with('integrante')->orderBy('id')->get()->map(fn (ParticipacionCiclo $p) => [
                'integrante_uuid' => $p->integrante->uuid,
                'cargo' => $p->cargo,
                'monto_solicitado' => $p->monto_solicitado !== null ? (string) $p->monto_solicitado : null,
                'tiene_credito' => $p->credito_id !== null,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function politica(PoliticaIntegrantesGrupo $p): array
    {
        return [
            'uuid' => $p->uuid,
            'tipo_producto' => $p->tipo_producto,
            'producto_uuid' => $p->producto_crediticio_id !== null ? ProductoCrediticio::query()->whereKey($p->producto_crediticio_id)->value('uuid') : null,
            'minimo_integrantes' => $p->minimo_integrantes,
            'maximo_integrantes' => $p->maximo_integrantes,
            'permite_multiples_grupos' => $p->permite_multiples_grupos,
        ];
    }
}
