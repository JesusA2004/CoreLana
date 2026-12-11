<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Modelos\DiaInhabil;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Alta y baja de días inhábiles de un calendario. Afectan solo cálculos de fechas futuros:
 * los calendarios de pago ya generados de créditos existentes no se recalculan.
 */
final class GestionarDiaInhabil
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function agregar(CalendarioOperativo $calendario, string $fecha, string $descripcion): DiaInhabil
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($calendario, $fecha, $descripcion) {
            if (DiaInhabil::query()->where('calendario_operativo_id', $calendario->id)->whereDate('fecha', $fecha)->exists()) {
                throw ErrorConfiguracionProducto::validacion(['fecha' => ['La fecha ya está registrada como inhábil en el calendario.']]);
            }

            $dia = new DiaInhabil(['fecha' => $fecha, 'descripcion' => $descripcion]);
            $dia->forceFill(['calendario_operativo_id' => $calendario->id])->save();
            $this->auditoria->registrar('productos.dia_inhabil.agregado', $dia, null, ['fecha' => $fecha, 'descripcion' => $descripcion, 'calendario_uuid' => $calendario->uuid]);

            return $dia;
        }));
    }

    public function eliminar(DiaInhabil $dia): void
    {
        DB::transaction(function () use ($dia) {
            $this->auditoria->registrar('productos.dia_inhabil.eliminado', $dia, ['fecha' => $dia->fecha->format('Y-m-d'), 'descripcion' => $dia->descripcion]);
            $dia->delete();
        });
    }
}
