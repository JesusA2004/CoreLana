<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\ParametrosEvaluacion;
use App\Dominios\Originacion\Modelos\ReglaEvaluacion;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reglas de pre-scoring versionadas: publicar una clave crea la versión N+1 y retira la
 * activa (las evaluaciones guardan clave+versión, así que el historial no cambia).
 * Parámetros de evaluación por producto (o generales con producto NULL).
 */
final class GestionarReglasEvaluacion
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos  Validados: clave, nombre, variable, operador, valor (cadena), puntaje?, decision_sugerida?, prioridad?, producto_crediticio_id?
     */
    public function publicar(array $datos, User $usuario): ReglaEvaluacion
    {
        return DB::transaction(function () use ($datos, $usuario) {
            $anteriores = ReglaEvaluacion::query()->where('clave', $datos['clave'])->lockForUpdate()->get();
            $activa = $anteriores->firstWhere('activa', true);
            $activa?->forceFill(['activa' => false, 'retirada_en' => Carbon::now()])->save();

            $regla = ReglaEvaluacion::create([
                'producto_crediticio_id' => $datos['producto_crediticio_id'] ?? null,
                'clave' => $datos['clave'],
                'version' => (int) $anteriores->max('version') + 1,
                'nombre' => $datos['nombre'],
                'variable' => $datos['variable'],
                'operador' => $datos['operador'],
                'valor' => Decimal::desdeEntrada($datos['valor'])->toScale(12, RoundingMode::Unnecessary),
                'puntaje' => $datos['puntaje'] ?? 0,
                'decision_sugerida' => $datos['decision_sugerida'] ?? null,
                'prioridad' => $datos['prioridad'] ?? 100,
                'activa' => true,
                'creado_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('originacion.regla_evaluacion.publicada', $regla, $activa === null ? null : ['version' => $activa->version], [
                'clave' => $regla->clave, 'version' => $regla->version, 'variable' => $datos['variable'], 'operador' => $datos['operador'], 'valor' => (string) $regla->valor,
            ]);

            return $regla;
        });
    }

    public function retirar(ReglaEvaluacion $regla): ReglaEvaluacion
    {
        return DB::transaction(function () use ($regla) {
            /** @var ReglaEvaluacion $r */
            $r = ReglaEvaluacion::query()->whereKey($regla->id)->lockForUpdate()->firstOrFail();
            if (! $r->activa) {
                throw ErrorOriginacion::conflicto('La regla ya está retirada.', 'regla_retirada');
            }
            $r->forceFill(['activa' => false, 'retirada_en' => Carbon::now()])->save();
            $this->auditoria->registrar('originacion.regla_evaluacion.retirada', $r, ['activa' => true], ['activa' => false]);

            return $r;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  Validados: producto_crediticio_id?, ratio_maximo_cuota_ingreso, incluir_deudas_en_egresos?, puntaje_minimo_sugerir_aprobar?, distancia_maxima_visita_metros?
     */
    public function guardarParametros(array $datos, User $usuario): ParametrosEvaluacion
    {
        return DB::transaction(function () use ($datos, $usuario) {
            $productoId = $datos['producto_crediticio_id'] ?? null;
            /** @var ParametrosEvaluacion|null $p */
            $p = ParametrosEvaluacion::query()->when($productoId === null, fn ($q) => $q->whereNull('producto_crediticio_id'), fn ($q) => $q->where('producto_crediticio_id', $productoId))->lockForUpdate()->first();
            $antes = $p === null ? null : ['ratio_maximo_cuota_ingreso' => (string) $p->ratio_maximo_cuota_ingreso, 'puntaje_minimo_sugerir_aprobar' => $p->puntaje_minimo_sugerir_aprobar];
            $p ??= new ParametrosEvaluacion(['producto_crediticio_id' => $productoId]);
            $p->fill([
                'ratio_maximo_cuota_ingreso' => Decimal::desdeEntrada($datos['ratio_maximo_cuota_ingreso']),
                'incluir_deudas_en_egresos' => $datos['incluir_deudas_en_egresos'] ?? true,
                'puntaje_minimo_sugerir_aprobar' => $datos['puntaje_minimo_sugerir_aprobar'] ?? 0,
                'distancia_maxima_visita_metros' => Decimal::desdeEntrada($datos['distancia_maxima_visita_metros'] ?? ParametrosEvaluacion::DISTANCIA_MAXIMA_POR_DEFECTO),
                'actualizado_por' => $usuario->id,
            ])->save();
            $this->auditoria->registrar('originacion.parametros_evaluacion.guardados', $p, $antes, [
                'ratio_maximo_cuota_ingreso' => (string) $p->ratio_maximo_cuota_ingreso, 'puntaje_minimo_sugerir_aprobar' => $p->puntaje_minimo_sugerir_aprobar,
            ]);

            return $p;
        });
    }
}
