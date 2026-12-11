<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Riesgos\Contratos\FuenteCarteraRiesgo;
use App\Dominios\Riesgos\Datos\ExposicionPersona;
use App\Dominios\Riesgos\Enums\EstadoAlerta;
use App\Dominios\Riesgos\Enums\SeveridadAlerta;
use App\Dominios\Riesgos\Enums\TipoAlertaRiesgo;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\AlertaRiesgo;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Alertas tempranas de la empresa en contexto (comando corelana:riesgos:alertas, onOneServer):
 *  - Cartera (vía FuenteCarteraRiesgo de Créditos; nula por defecto): múltiples créditos activos,
 *    atraso creciente (atraso actual > atraso de hace 30 días y ≥ umbral) y concentración
 *    (saldo de la persona / cartera total ≥ umbral).
 *  - Garantía cruzada (tablas de Personas y Grupos): avales recíprocos, aval de 3 o más personas e
 *    integrante activo de más de un grupo solidario vigente.
 * No duplica: una alerta abierta con la misma huella (tipo + sujeto) no se vuelve a crear.
 */
final class GeneradorAlertasRiesgo
{
    public function __construct(
        private readonly FuenteCarteraRiesgo $cartera,
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    /** @return int Alertas nuevas */
    public function generar(): int
    {
        $this->contexto->idRequerido();
        $nuevas = 0;

        /** @var list<ExposicionPersona> $exposiciones */
        $exposiciones = [...$this->cartera->exposiciones()];
        $total = Decimal::sumar(array_map(fn (ExposicionPersona $e) => $e->saldoTotal, $exposiciones));
        $umbralConcentracion = BigDecimal::of(ParametrosRiesgos::umbralConcentracion());

        foreach ($exposiciones as $e) {
            if ($e->creditosActivos >= ParametrosRiesgos::umbralMultiplesCreditos()) {
                $nuevas += $this->registrar(TipoAlertaRiesgo::MultiplesCreditos, SeveridadAlerta::Media, $e->personaId, (string) $e->personaId,
                    "La persona tiene {$e->creditosActivos} créditos activos.", ['creditos_activos' => $e->creditosActivos, 'saldo_total' => (string) $e->saldoTotal]);
            }
            if ($e->diasAtrasoActual > $e->diasAtrasoHace30Dias && $e->diasAtrasoActual >= ParametrosRiesgos::umbralAtrasoCreciente()) {
                $nuevas += $this->registrar(TipoAlertaRiesgo::AtrasoCreciente, $e->diasAtrasoActual >= 30 ? SeveridadAlerta::Alta : SeveridadAlerta::Media,
                    $e->personaId, (string) $e->personaId, "El atraso creció de {$e->diasAtrasoHace30Dias} a {$e->diasAtrasoActual} días.",
                    ['dias_atraso_actual' => $e->diasAtrasoActual, 'dias_atraso_hace_30' => $e->diasAtrasoHace30Dias]);
            }
            if ($total->isPositive()) {
                $fraccion = Decimal::dividir($e->saldoTotal, $total);
                if ($fraccion->isGreaterThanOrEqualTo($umbralConcentracion)) {
                    $porcentaje = (string) $fraccion->multipliedBy(100)->toScale(2, Decimal::REDONDEO_POR_DEFECTO);
                    $nuevas += $this->registrar(TipoAlertaRiesgo::Concentracion, SeveridadAlerta::Alta, $e->personaId, (string) $e->personaId,
                        "La persona concentra {$porcentaje} % de la cartera.", ['saldo' => (string) $e->saldoTotal, 'cartera_total' => (string) $total, 'porcentaje' => $porcentaje]);
                }
            }
        }

        return $nuevas + $this->garantiasCruzadas();
    }

    public function atender(AlertaRiesgo $alerta, EstadoAlerta $estado, string $comentario, int $usuarioId): AlertaRiesgo
    {
        if ($estado === EstadoAlerta::Abierta) {
            throw new ErrorRiesgos('estado_invalido', 'Indique atendida o descartada.');
        }

        return DB::transaction(function () use ($alerta, $estado, $comentario, $usuarioId) {
            /** @var AlertaRiesgo $fila */
            $fila = AlertaRiesgo::query()->whereKey($alerta->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoAlerta::Abierta) {
                throw ErrorRiesgos::conflicto('alerta_cerrada', 'La alerta ya fue atendida.');
            }
            $fila->forceFill(['estado' => $estado, 'atendida_en' => CarbonImmutable::now(), 'atendida_por' => $usuarioId, 'comentario_atencion' => $comentario])->save();
            $this->auditoria->registrar('riesgos.alerta.atendida', $fila, ['estado' => 'abierta'], ['estado' => $estado->value]);

            return $fila;
        });
    }

    private function garantiasCruzadas(): int
    {
        $empresa = $this->contexto->idRequerido();
        $nuevas = 0;
        $tiposAval = "('aval','obligado_solidario')";
        $vigente = 'r.vigente AND (r.vigente_hasta IS NULL OR r.vigente_hasta >= CURRENT_DATE)';

        $reciprocos = DB::select("SELECT r.persona_id AS a, r.persona_relacionada_id AS b FROM relaciones_personas r
            JOIN relaciones_personas s ON s.empresa_id = r.empresa_id AND s.persona_id = r.persona_relacionada_id AND s.persona_relacionada_id = r.persona_id
             AND s.tipo IN {$tiposAval} AND s.vigente AND (s.vigente_hasta IS NULL OR s.vigente_hasta >= CURRENT_DATE)
            WHERE r.empresa_id = ? AND r.tipo IN {$tiposAval} AND {$vigente} AND r.persona_id < r.persona_relacionada_id", [$empresa]);
        foreach ($reciprocos as $f) {
            $nuevas += $this->registrar(TipoAlertaRiesgo::GarantiaCruzada, SeveridadAlerta::Alta, (int) $f->a, 'reciproco:'.$f->a.':'.$f->b,
                'Avales recíprocos: dos personas se garantizan mutuamente.', ['regla' => 'avales_reciprocos']);
        }

        $multiAval = DB::select("SELECT r.persona_relacionada_id AS p, count(DISTINCT r.persona_id) AS n FROM relaciones_personas r
            WHERE r.empresa_id = ? AND r.tipo IN {$tiposAval} AND {$vigente}
            GROUP BY r.persona_relacionada_id HAVING count(DISTINCT r.persona_id) >= 3", [$empresa]);
        foreach ($multiAval as $f) {
            $nuevas += $this->registrar(TipoAlertaRiesgo::GarantiaCruzada, SeveridadAlerta::Media, (int) $f->p, 'multiaval:'.$f->p,
                "La persona es aval de {$f->n} titulares.", ['regla' => 'aval_multiple', 'titulares' => (int) $f->n]);
        }

        $multiGrupo = DB::select("SELECT i.persona_id AS p, count(DISTINCT i.grupo_solidario_id) AS n FROM integrantes_grupo i
            JOIN grupos_solidarios g ON g.empresa_id = i.empresa_id AND g.id = i.grupo_solidario_id AND g.estado IN ('formacion','activo')
            WHERE i.empresa_id = ? AND i.fecha_baja IS NULL
            GROUP BY i.persona_id HAVING count(DISTINCT i.grupo_solidario_id) > 1", [$empresa]);
        foreach ($multiGrupo as $f) {
            $nuevas += $this->registrar(TipoAlertaRiesgo::GarantiaCruzada, SeveridadAlerta::Media, (int) $f->p, 'multigrupo:'.$f->p,
                "La persona es integrante (garante solidaria) de {$f->n} grupos vigentes.", ['regla' => 'multiples_grupos', 'grupos' => (int) $f->n]);
        }

        return $nuevas;
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function registrar(TipoAlertaRiesgo $tipo, SeveridadAlerta $severidad, ?int $personaId, string $sujeto, string $descripcion, array $datos): int
    {
        $huella = hash('sha256', $tipo->value.'|'.$sujeto);
        if (AlertaRiesgo::query()->where('huella', $huella)->where('estado', EstadoAlerta::Abierta->value)->exists()) {
            return 0;
        }

        return DB::transaction(function () use ($tipo, $severidad, $personaId, $huella, $descripcion, $datos) {
            $alerta = AlertaRiesgo::create([
                'tipo' => $tipo, 'severidad' => $severidad, 'persona_id' => $personaId, 'huella' => $huella,
                'descripcion' => $descripcion, 'datos' => $datos, 'estado' => EstadoAlerta::Abierta, 'detectada_en' => CarbonImmutable::now(),
            ]);
            $this->auditoria->registrar('riesgos.alerta.generada', $alerta, null, ['tipo' => $tipo->value, 'severidad' => $severidad->value]);

            return 1;
        });
    }
}
