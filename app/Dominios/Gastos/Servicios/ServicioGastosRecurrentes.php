<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Enums\PeriodicidadGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\PlantillaGastoRecurrente;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Plantillas de gasto recurrente (renta, servicios…) y generación de borradores por periodo.
 *
 * Idempotencia: un borrador por (plantilla, periodo) garantizado por el índice único
 * gastos_recurrente_unico; la generación bloquea la plantilla y avanza ultimo_periodo_generado.
 * Primera ejecución de una plantilla: solo se genera el periodo vigente más reciente (sin rellenar
 * el pasado); después, todos los periodos vencidos posteriores al último generado.
 */
final class ServicioGastosRecurrentes
{
    public function __construct(
        private readonly ServicioGastos $gastos,
        private readonly Auditoria $auditoria,
        private readonly ConfiguracionGastos $configuracion,
        private readonly ServicioCatalogosGasto $catalogos,
        private readonly AtribucionGastos $atribucion,
    ) {}

    /**
     * @param  array{nombre: string, responsable_id: int, periodicidad: string, dia: int, vigente_desde: string, vigente_hasta?: string|null}  $programa
     */
    public function crear(DatosGasto $datos, array $programa, User $actor): PlantillaGastoRecurrente
    {
        return DB::transaction(function () use ($datos, $programa, $actor) {
            $plantilla = new PlantillaGastoRecurrente(['creado_por' => $actor->id, 'activa' => true]);
            $this->asignar($plantilla, $datos, $programa);
            $plantilla->save();
            $this->auditoria->registrar('gastos.recurrente.crear', $plantilla, null, $this->resumen($plantilla));

            return $plantilla;
        });
    }

    /**
     * @param  array{nombre: string, responsable_id: int, periodicidad: string, dia: int, vigente_desde: string, vigente_hasta?: string|null}  $programa
     */
    public function actualizar(PlantillaGastoRecurrente $plantilla, DatosGasto $datos, array $programa): PlantillaGastoRecurrente
    {
        return DB::transaction(function () use ($plantilla, $datos, $programa) {
            $plantilla = PlantillaGastoRecurrente::query()->whereKey($plantilla->id)->lockForUpdate()->firstOrFail();
            $antes = $this->resumen($plantilla);
            $this->asignar($plantilla, $datos, $programa);
            $plantilla->save();
            $this->auditoria->registrar('gastos.recurrente.editar', $plantilla, $antes, $this->resumen($plantilla));

            return $plantilla;
        });
    }

    public function desactivar(PlantillaGastoRecurrente $plantilla): PlantillaGastoRecurrente
    {
        return DB::transaction(function () use ($plantilla) {
            $plantilla->activa = false;
            $plantilla->save();
            $this->auditoria->registrar('gastos.recurrente.desactivar', $plantilla, ['activa' => true], ['activa' => false]);

            return $plantilla;
        });
    }

    /**
     * Genera los borradores vencidos de todas las plantillas activas de la empresa en contexto.
     *
     * @return list<Gasto> borradores creados en esta ejecución
     */
    public function generar(?CarbonImmutable $hoy = null): array
    {
        $hoy ??= $this->configuracion->hoy();
        $creados = [];
        $ids = PlantillaGastoRecurrente::query()->where('activa', true)->where('vigente_desde', '<=', $hoy->toDateString())->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            array_push($creados, ...$this->generarPlantilla((int) $id, $hoy));
        }

        return $creados;
    }

    /**
     * @return list<Gasto>
     */
    public function generarPlantilla(int $plantillaId, CarbonImmutable $hoy): array
    {
        return DB::transaction(function () use ($plantillaId, $hoy) {
            $plantilla = PlantillaGastoRecurrente::query()->whereKey($plantillaId)->lockForUpdate()->firstOrFail();
            if (! $plantilla->activa) {
                return [];
            }
            $hasta = $plantilla->vigente_hasta !== null && $plantilla->vigente_hasta->lessThan($hoy) ? $plantilla->vigente_hasta : $hoy;
            $periodos = $plantilla->periodicidad->periodos($plantilla->vigente_desde, $hasta, $plantilla->dia, 2000);
            if ($plantilla->ultimo_periodo_generado === null) {
                $periodos = array_slice($periodos, -1, 1, true);
            } else {
                $ultimo = $plantilla->ultimo_periodo_generado;
                $periodos = array_filter($periodos, fn (string $clave) => strcmp($clave, $ultimo) > 0, ARRAY_FILTER_USE_KEY);
            }

            $responsable = User::query()->find($plantilla->responsable_id);
            $creados = [];
            foreach ($periodos as $clave => $fecha) {
                if (Gasto::query()->where('plantilla_id', $plantilla->id)->where('periodo_recurrente', $clave)->exists() || $responsable === null) {
                    $plantilla->ultimo_periodo_generado = $clave;

                    continue;
                }
                try {
                    $creados[] = DB::transaction(fn () => $this->gastos->crear(
                        $this->datosDe($plantilla, $fecha, $clave),
                        $responsable,
                        $plantilla,
                        $clave,
                        verificarPermiso: false,
                    ));
                } catch (UniqueConstraintViolationException) {
                    // Otra ejecución concurrente lo generó: idempotente.
                }
                $plantilla->ultimo_periodo_generado = $clave;
            }
            $plantilla->save();

            return $creados;
        });
    }

    private function datosDe(PlantillaGastoRecurrente $p, CarbonImmutable $fecha, string $periodo): DatosGasto
    {
        return new DatosGasto(
            sucursalId: $p->sucursal_id,
            categoriaId: $p->categoria_id,
            concepto: mb_substr("{$p->concepto} ({$periodo})", 0, 300),
            subtotal: $p->subtotal,
            iva: $p->iva,
            fechaGasto: $fecha,
            medioPago: $p->medio_pago,
            nodoOperativoId: $p->nodo_operativo_id,
            centroCostoId: $p->centro_costo_id,
            proveedorId: $p->proveedor_id,
            cuentaBancariaId: $p->cuenta_bancaria_id,
            moneda: $p->moneda,
            alcance: $p->alcance_atribucion,
            atribuidoUsuarioId: $p->atribuido_usuario_id,
            atribuidoRutaId: $p->atribuido_ruta_id,
        );
    }

    /**
     * @param  array{nombre: string, responsable_id: int, periodicidad: string, dia: int, vigente_desde: string, vigente_hasta?: string|null}  $programa
     */
    private function asignar(PlantillaGastoRecurrente $p, DatosGasto $d, array $programa): void
    {
        $categoria = CategoriaGasto::query()->find($d->categoriaId);
        if ($categoria === null || ! $categoria->activa) {
            throw new ErrorGasto('categoria_invalida', 'La categoría no existe o está inactiva.');
        }
        if (! $categoria->iva_aplicable && ! $d->iva->isZero()) {
            throw new ErrorGasto('iva_no_aplicable', "La categoría {$categoria->clave} no admite IVA.");
        }
        if ($d->prorrateo !== []) {
            throw new ErrorGasto('prorrateo_no_soportado', 'Las plantillas recurrentes no admiten prorrateo: atribuya a un colaborador, ruta o unidad.');
        }
        // Valida la atribución como lo hará cada borrador generado.
        $this->atribucion->asignar(new Gasto(['sucursal_id' => $d->sucursalId]), $d, $this->catalogos->resolver($categoria)['alcance']);
        $periodicidad = PeriodicidadGasto::from($programa['periodicidad']);
        $p->fill([
            'alcance_atribucion' => $d->alcance,
            'atribuido_usuario_id' => $d->atribuidoUsuarioId,
            'atribuido_ruta_id' => $d->atribuidoRutaId,
            'nombre' => $programa['nombre'],
            'categoria_id' => $d->categoriaId,
            'proveedor_id' => $d->proveedorId,
            'sucursal_id' => $d->sucursalId,
            'nodo_operativo_id' => $d->nodoOperativoId,
            'centro_costo_id' => $d->centroCostoId,
            'concepto' => $d->concepto,
            'subtotal' => $d->subtotal,
            'iva' => $d->iva,
            'total' => $d->total,
            'moneda' => $d->moneda,
            'medio_pago' => $d->medioPago,
            'cuenta_bancaria_id' => $d->cuentaBancariaId,
            'responsable_id' => $programa['responsable_id'],
            'periodicidad' => $periodicidad,
            'dia' => $programa['dia'],
            'vigente_desde' => $programa['vigente_desde'],
            'vigente_hasta' => $programa['vigente_hasta'] ?? null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(PlantillaGastoRecurrente $p): array
    {
        return [
            'nombre' => $p->nombre, 'categoria_id' => $p->categoria_id, 'sucursal_id' => $p->sucursal_id,
            'total' => (string) $p->total, 'periodicidad' => $p->periodicidad->value, 'dia' => $p->dia,
            'vigente_desde' => $p->vigente_desde->toDateString(), 'vigente_hasta' => $p->vigente_hasta?->toDateString(), 'activa' => $p->activa,
        ];
    }
}
