<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Servicios;

use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Fondeo\Modelos\ProductoElegibleFondeo;
use App\Dominios\Fondeo\Modelos\SucursalElegibleFondeo;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Alta y mantenimiento de fuentes de fondeo, sus criterios de elegibilidad y sus líneas.
 * Toda escritura: transacción + auditoría + evento outbox.
 */
final class ServicioFuentesFondeo
{
    /** Atributos editables de la fuente (condiciones y criterios tipados). */
    public const ATRIBUTOS = [
        'nombre', 'tipo', 'moneda', 'persona_id', 'tipo_tasa', 'tasa_pasiva_anual', 'tasa_referencia', 'convencion_dias',
        'comision_apertura', 'comision_disposicion', 'comision_no_disposicion', 'garantia_requerida', 'porcentaje_garantia_liquida',
        'aforo', 'porcentaje_cartera_elegible', 'limite_exposicion', 'monto_minimo_credito', 'monto_maximo_credito',
        'plazo_maximo_dias', 'prioridad', 'observaciones',
    ];

    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  clave + ATRIBUTOS
     * @param  list<int>|null  $productos  ids de productos elegibles (null/[] = todos)
     * @param  list<int>|null  $sucursales  ids de sucursales elegibles (null/[] = todas)
     */
    public function crear(array $datos, ?array $productos = null, ?array $sucursales = null, ?int $usuarioId = null): FuenteFondeo
    {
        return DB::transaction(function () use ($datos, $productos, $sucursales, $usuarioId) {
            if (FuenteFondeo::query()->where('clave', $datos['clave'])->exists()) {
                throw new ErrorFondeo('clave_duplicada', "Ya existe una fuente de fondeo con clave {$datos['clave']}.", null, 409);
            }

            $fuente = FuenteFondeo::query()->create(
                ['clave' => $datos['clave'], 'estado' => EstadoFuenteFondeo::Activa, 'creado_por' => $usuarioId]
                + array_intersect_key($datos, array_flip(self::ATRIBUTOS))
            );
            $fuente->refresh();
            $this->sincronizarCriterios($fuente, $productos, $sucursales);

            $this->auditoria->registrar('fondeo.fuente.crear', $fuente, null, self::instantanea($fuente));
            $this->outbox->registrar('fondeo.fuente_registrada', 'fuente_fondeo', $fuente->id, ['fuente_uuid' => $fuente->uuid, 'clave' => $fuente->clave, 'tipo' => $fuente->tipo->value]);

            return $fuente;
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<int>|null  $productos  null = no cambiar
     * @param  list<int>|null  $sucursales  null = no cambiar
     */
    public function actualizar(FuenteFondeo $fuente, array $datos, ?array $productos = null, ?array $sucursales = null): FuenteFondeo
    {
        return DB::transaction(function () use ($fuente, $datos, $productos, $sucursales) {
            /** @var FuenteFondeo $fila */
            $fila = FuenteFondeo::query()->whereKey($fuente->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado === EstadoFuenteFondeo::Cerrada) {
                throw new ErrorFondeo('fuente_cerrada', 'Una fuente cerrada no se modifica.', null, 409);
            }
            $antes = self::instantanea($fila);
            $fila->fill(array_intersect_key($datos, array_flip(self::ATRIBUTOS)))->save();
            $this->sincronizarCriterios($fila, $productos, $sucursales);

            $this->auditoria->registrar('fondeo.fuente.editar', $fila, $antes, self::instantanea($fila));
            $this->outbox->registrar('fondeo.fuente_actualizada', 'fuente_fondeo', $fila->id, ['fuente_uuid' => $fila->uuid]);

            return $fila;
        });
    }

    public function cambiarEstado(FuenteFondeo $fuente, EstadoFuenteFondeo $destino, string $motivo, ?int $usuarioId = null): FuenteFondeo
    {
        return DB::transaction(function () use ($fuente, $destino, $motivo, $usuarioId) {
            /** @var FuenteFondeo $fila */
            $fila = FuenteFondeo::query()->whereKey($fuente->id)->lockForUpdate()->firstOrFail();
            $origen = $fila->estado;
            if (! $origen->puedeCambiarA($destino)) {
                throw new ErrorFondeo('transicion_invalida', "La fuente no puede pasar de {$origen->value} a {$destino->value}.", null, 409);
            }
            if ($destino === EstadoFuenteFondeo::Cerrada) {
                $pasivo = BigDecimal::of((string) (DB::table('disposiciones_fondeo')->where('fuente_fondeo_id', $fila->id)->where('estado', 'vigente')->sum('saldo_capital') ?: '0'));
                $asignadas = DB::table('asignaciones_cartera_fondeo')->where('fuente_fondeo_id', $fila->id)->where('estado', 'activa')->exists();
                if ($pasivo->isPositive() || $asignadas) {
                    throw new ErrorFondeo('fuente_con_saldos', 'No se puede cerrar una fuente con pasivo vigente o cartera asignada.', ['pasivo_vigente' => (string) $pasivo, 'cartera_asignada' => $asignadas], 409);
                }
            }

            $fila->estado = $destino;
            $fila->save();
            $this->auditoria->registrar('fondeo.fuente.cambiar_estado', $fila, ['estado' => $origen->value], ['estado' => $destino->value], ['motivo' => $motivo, 'usuario_id' => $usuarioId]);
            $this->outbox->registrar('fondeo.fuente_estado_cambiado', 'fuente_fondeo', $fila->id, ['fuente_uuid' => $fila->uuid, 'de' => $origen->value, 'a' => $destino->value]);

            return $fila;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  monto_autorizado, vigente_desde, vigente_hasta; opcionales: revolvente, tasa_anual, contrato
     */
    public function crearLinea(FuenteFondeo $fuente, array $datos, ?int $usuarioId = null): LineaFondeo
    {
        return DB::transaction(function () use ($fuente, $datos, $usuarioId) {
            /** @var FuenteFondeo $fila */
            $fila = FuenteFondeo::query()->whereKey($fuente->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoFuenteFondeo::Activa) {
                throw new ErrorFondeo('fuente_no_activa', 'Solo una fuente activa recibe líneas nuevas.', null, 409);
            }
            if (! $fila->tipo->generaPasivo()) {
                throw new ErrorFondeo('fuente_sin_pasivo', 'El capital propio no tiene líneas de fondeo.');
            }
            if (CarbonImmutable::parse($datos['vigente_hasta'])->lessThan(CarbonImmutable::parse($datos['vigente_desde']))) {
                throw new ErrorFondeo('vigencia_invalida', 'La vigencia final es anterior a la inicial.');
            }

            $linea = LineaFondeo::query()->create([
                'fuente_fondeo_id' => $fila->id,
                'folio' => $this->folios->siguiente('linea_fondeo', '', 'LF-', 6),
                'contrato' => $datos['contrato'] ?? null,
                'moneda' => $fila->moneda,
                'revolvente' => (bool) ($datos['revolvente'] ?? false),
                'monto_autorizado' => $datos['monto_autorizado'],
                'tasa_anual' => $datos['tasa_anual'] ?? null,
                'vigente_desde' => $datos['vigente_desde'],
                'vigente_hasta' => $datos['vigente_hasta'],
                'estado' => EstadoLineaFondeo::Activa,
                'creado_por' => $usuarioId,
            ]);
            $linea->refresh();

            $this->auditoria->registrar('fondeo.linea.crear', $linea, null, [
                'folio' => $linea->folio, 'fuente' => $fila->clave, 'monto_autorizado' => (string) $linea->monto_autorizado,
            ]);
            $this->outbox->registrar('fondeo.linea_registrada', 'linea_fondeo', $linea->id, [
                'linea_uuid' => $linea->uuid, 'fuente_uuid' => $fila->uuid, 'monto_autorizado' => (string) $linea->monto_autorizado,
            ]);

            return $linea;
        });
    }

    public function cambiarEstadoLinea(LineaFondeo $linea, EstadoLineaFondeo $destino, string $motivo): LineaFondeo
    {
        return DB::transaction(function () use ($linea, $destino, $motivo) {
            /** @var LineaFondeo $fila */
            $fila = LineaFondeo::query()->whereKey($linea->id)->lockForUpdate()->firstOrFail();
            $origen = $fila->estado;
            if (! $origen->puedeCambiarA($destino)) {
                throw new ErrorFondeo('transicion_invalida', "La línea no puede pasar de {$origen->value} a {$destino->value}.", null, 409);
            }
            $fila->estado = $destino;
            $fila->save();
            $this->auditoria->registrar('fondeo.linea.cambiar_estado', $fila, ['estado' => $origen->value], ['estado' => $destino->value], ['motivo' => $motivo]);
            $this->outbox->registrar('fondeo.linea_estado_cambiado', 'linea_fondeo', $fila->id, ['linea_uuid' => $fila->uuid, 'de' => $origen->value, 'a' => $destino->value]);

            return $fila;
        });
    }

    /**
     * @param  list<int>|null  $productos
     * @param  list<int>|null  $sucursales
     */
    private function sincronizarCriterios(FuenteFondeo $fuente, ?array $productos, ?array $sucursales): void
    {
        if ($productos !== null) {
            ProductoElegibleFondeo::query()->where('fuente_fondeo_id', $fuente->id)->delete();
            foreach (array_unique($productos) as $id) {
                ProductoElegibleFondeo::query()->create(['fuente_fondeo_id' => $fuente->id, 'producto_crediticio_id' => $id]);
            }
        }
        if ($sucursales !== null) {
            SucursalElegibleFondeo::query()->where('fuente_fondeo_id', $fuente->id)->delete();
            foreach (array_unique($sucursales) as $id) {
                SucursalElegibleFondeo::query()->create(['fuente_fondeo_id' => $fuente->id, 'sucursal_id' => $id]);
            }
        }
        $fuente->unsetRelation('productosElegibles')->unsetRelation('sucursalesElegibles');
    }

    /**
     * @return array<string, mixed>
     */
    private static function instantanea(FuenteFondeo $f): array
    {
        $datos = [];
        foreach (self::ATRIBUTOS as $a) {
            $v = $f->getAttribute($a);
            $datos[$a] = $v instanceof \BackedEnum ? $v->value : ($v instanceof BigDecimal ? (string) $v : $v);
        }

        return $datos;
    }
}
