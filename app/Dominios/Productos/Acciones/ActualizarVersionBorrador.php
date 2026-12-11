<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Enums\TipoMoratorio;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\NivelAutorizacionProducto;
use App\Dominios\Productos\Modelos\PoliticaProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\GuardiaBorrador;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Edita parámetros, políticas y niveles de autorización de un borrador.
 *
 * Datos aceptados: cualquier subconjunto de VersionProducto::CAMPOS_CONFIGURACION,
 * 'politicas' (subconjunto de PoliticaProducto::CAMPOS) y 'niveles_autorizacion'
 * (lista completa que REEMPLAZA la anterior). Un borrador puede quedar incompleto;
 * la completitud se exige al publicar. Las inconsistencias evidentes se rechazan ya.
 */
final class ActualizarVersionBorrador
{
    public function __construct(private readonly GuardiaBorrador $guardia, private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(VersionProducto $version, array $datos): VersionProducto
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($version, $datos) {
            $v = $this->guardia->bloquear($version);

            $campos = Arr::only($datos, VersionProducto::CAMPOS_CONFIGURACION);
            $antes = $v->only(array_keys($campos));
            $v->fill($campos);
            $this->normalizarMoratorio($v, $campos);
            $this->validarRangos($v);
            $v->save();

            $antesPoliticas = null;
            if (isset($datos['politicas']) && is_array($datos['politicas'])) {
                $politica = PoliticaProducto::query()->firstOrNew(['version_producto_id' => $v->id]);
                $camposPolitica = Arr::only($datos['politicas'], PoliticaProducto::CAMPOS);
                $antesPoliticas = $politica->only(array_keys($camposPolitica));
                $politica->fill($camposPolitica)->save();
            }

            if (array_key_exists('niveles_autorizacion', $datos) && is_array($datos['niveles_autorizacion'])) {
                $this->reemplazarNiveles($v, $datos['niveles_autorizacion']);
            }

            $this->auditoria->registrar('productos.version.borrador_editado', $v, [
                ...$antes, 'politicas' => $antesPoliticas,
            ], [
                ...$v->only(array_keys($campos)),
                'politicas' => $datos['politicas'] ?? null,
                'niveles_autorizacion' => $datos['niveles_autorizacion'] ?? null,
            ]);

            return $v;
        }));
    }

    /**
     * Al elegir el tipo de moratorio se anula el parámetro del otro tipo.
     *
     * @param  array<string, mixed>  $campos
     */
    private function normalizarMoratorio(VersionProducto $v, array $campos): void
    {
        if (! array_key_exists('tipo_moratorio', $campos)) {
            return;
        }
        if ($v->tipo_moratorio === TipoMoratorio::TasaAnual) {
            $v->factor_moratorio = null;
        } elseif ($v->tipo_moratorio === TipoMoratorio::FactorOrdinaria) {
            $v->tasa_moratoria_anual = null;
        }
    }

    private function validarRangos(VersionProducto $v): void
    {
        $e = [];
        if ($v->monto_minimo !== null && $v->monto_maximo !== null && $v->monto_minimo->isGreaterThan($v->monto_maximo)) {
            $e['monto_minimo'][] = 'El monto mínimo no puede ser mayor que el máximo.';
        }
        if ($v->plazo_minimo !== null && $v->plazo_maximo !== null && $v->plazo_minimo > $v->plazo_maximo) {
            $e['plazo_minimo'][] = 'El plazo mínimo no puede ser mayor que el máximo.';
        }
        if ($v->periodos_gracia_max > 0 && $v->tipo_gracia === null) {
            $e['tipo_gracia'][] = 'Indique el tipo de gracia si permite periodos de gracia.';
        }
        if ($v->tipo_moratorio === TipoMoratorio::TasaAnual && $v->tasa_moratoria_anual === null) {
            $e['tasa_moratoria_anual'][] = 'Indique la tasa moratoria anual.';
        }
        if ($v->tipo_moratorio === TipoMoratorio::FactorOrdinaria && $v->factor_moratorio === null) {
            $e['factor_moratorio'][] = 'Indique el factor moratorio.';
        }
        if ($e !== []) {
            throw ErrorConfiguracionProducto::validacion($e);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $niveles
     */
    private function reemplazarNiveles(VersionProducto $v, array $niveles): void
    {
        usort($niveles, fn ($a, $b) => Decimal::de($a['monto_desde'])->compareTo(Decimal::de($b['monto_desde'])));
        for ($i = 1; $i < count($niveles); $i++) {
            $hastaAnterior = $niveles[$i - 1]['monto_hasta'] ?? null;
            if ($hastaAnterior === null || Decimal::de($hastaAnterior)->isGreaterThanOrEqualTo(Decimal::de($niveles[$i]['monto_desde']))) {
                throw ErrorConfiguracionProducto::validacion(['politicas.niveles_autorizacion' => ['Los rangos de monto de los niveles de autorización se traslapan.']]);
            }
        }

        NivelAutorizacionProducto::query()->where('version_producto_id', $v->id)->delete();
        foreach ($niveles as $nivel) {
            (new NivelAutorizacionProducto)->forceFill([
                'version_producto_id' => $v->id,
                'nivel' => $nivel['nivel'],
                'monto_desde' => $nivel['monto_desde'],
                'monto_hasta' => $nivel['monto_hasta'] ?? null,
                'instancia' => $nivel['instancia'],
                'aprobaciones_requeridas' => $nivel['aprobaciones_requeridas'] ?? 1,
            ])->save();
        }
    }
}
