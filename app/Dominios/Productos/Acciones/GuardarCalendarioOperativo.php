<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Crea o modifica un calendario operativo (clave única por empresa).
 * $datos['sucursal_id'] ya resuelto desde el uuid y validado dentro de la empresa.
 */
final class GuardarCalendarioOperativo
{
    private const CAMPOS = ['clave', 'nombre', 'sucursal_id', 'dias_descanso', 'activo'];

    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(array $datos, ?CalendarioOperativo $calendario = null): CalendarioOperativo
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($datos, $calendario) {
            $c = $calendario === null ? new CalendarioOperativo : CalendarioOperativo::query()->whereKey($calendario->id)->lockForUpdate()->firstOrFail();
            $antes = $c->exists ? $c->only(self::CAMPOS) : null;
            $c->fill(Arr::only($datos, self::CAMPOS));
            if (isset($datos['dias_descanso'])) {
                $dias = array_values(array_unique(array_map('intval', $datos['dias_descanso'])));
                sort($dias);
                $c->dias_descanso = $dias;
            }

            $duplicado = CalendarioOperativo::query()->where('clave', $c->clave)
                ->when($c->exists, fn ($q) => $q->whereKeyNot($c->id))->exists();
            if ($duplicado) {
                throw ErrorConfiguracionProducto::validacion(['clave' => ['Ya existe un calendario con esa clave.']]);
            }

            $c->save();
            $this->auditoria->registrar($antes === null ? 'productos.calendario.creado' : 'productos.calendario.modificado', $c, $antes, $c->only(self::CAMPOS));

            return $c;
        }));
    }
}
