<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\GuardiaBorrador;
use App\Dominios\Productos\Servicios\ValidadorReglasTasa;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Crea o modifica una regla de tasa de un borrador. Rechaza reglas ambiguas (misma
 * prioridad y condiciones traslapadas) con la versión bloqueada FOR UPDATE, de modo que
 * dos guardados concurrentes no puedan crear un traslape.
 */
final class GuardarReglaTasa
{
    public function __construct(
        private readonly GuardiaBorrador $guardia,
        private readonly ValidadorReglasTasa $validador,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(VersionProducto $version, array $datos, ?ReglaTasa $regla = null): ReglaTasa
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($version, $datos, $regla) {
            $v = $this->guardia->bloquear($version);

            if ($regla !== null && $regla->version_producto_id !== $v->id) {
                throw ErrorConfiguracionProducto::validacion(['regla' => ['La regla no pertenece a la versión.']]);
            }

            $regla ??= (new ReglaTasa)->forceFill(['version_producto_id' => $v->id]);
            $antes = $regla->exists ? $regla->only(ReglaTasa::CAMPOS) : null;
            $regla->fill(Arr::only($datos, ReglaTasa::CAMPOS));

            $e = [];
            if ($regla->monto_minimo !== null && $regla->monto_maximo !== null && $regla->monto_minimo->isGreaterThan($regla->monto_maximo)) {
                $e['monto_minimo'][] = 'El monto mínimo de la regla no puede ser mayor que el máximo.';
            }
            if ($regla->plazo_minimo !== null && $regla->plazo_maximo !== null && $regla->plazo_minimo > $regla->plazo_maximo) {
                $e['plazo_minimo'][] = 'El plazo mínimo de la regla no puede ser mayor que el máximo.';
            }
            if ($regla->ciclo_minimo !== null && $regla->ciclo_maximo !== null && $regla->ciclo_minimo > $regla->ciclo_maximo) {
                $e['ciclo_minimo'][] = 'El ciclo mínimo de la regla no puede ser mayor que el máximo.';
            }
            if ($regla->vigente_desde !== null && $regla->vigente_hasta !== null && $regla->vigente_desde->gt($regla->vigente_hasta)) {
                $e['vigente_desde'][] = 'La vigencia de la regla inicia después de terminar.';
            }
            $existentes = ReglaTasa::query()->where('version_producto_id', $v->id)->get();
            foreach ($this->validador->erroresContra($regla, $existentes) as $error) {
                $e['prioridad'][] = $error;
            }
            if ($e !== []) {
                throw ErrorConfiguracionProducto::validacion($e);
            }

            $regla->save();
            $this->auditoria->registrar($antes === null ? 'productos.regla_tasa.creada' : 'productos.regla_tasa.modificada', $regla, $antes, $regla->only(ReglaTasa::CAMPOS), ['version_uuid' => $v->uuid]);

            return $regla;
        }));
    }
}
