<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\ConfiguracionMotorCredito;
use App\Dominios\Personas\Datos\BloqueoAplicable;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\RegistroReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Riesgos\Contratos\EvaluacionRiesgoCredito;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Evaluación de una solicitud (se guarda en solicitudes_reestructura.evaluacion al simular):
 *
 *  - bloqueos: personas bloqueadas para la operación (VerificadorBloqueos) → NO APTA (control de proceso:
 *    también se verifican al enviar a autorización y al aplicar).
 *  - política del producto: reestructura_permitida / reestructura_maximo; renovación permitida y su
 *    avance mínimo (porcentaje de capital pagado o cuotas pagadas); castigo: cartera vencida y días mínimos.
 *  - política de la empresa: capitalización de intereses/moratorios permitida.
 *  - capacidad de pago (si se informan ingresos y egresos mensuales):
 *      disponible = ingresos − egresos;  cuota_mensual = cuota_nueva × periodos_por_año / 12;
 *      capacidad = max(0, disponible) × ratio_capacidad_pago;  cumple = cuota_mensual ≤ capacidad.
 *    Es informativa (no bloquea); la decide quien autoriza.
 *  - riesgo (renovación/refinanciamiento/unificación, si la política lo exige): EvaluacionRiesgoCredito;
 *    «rechazar» o sin política publicada (falla cerrado) → NO APTA.
 */
final class EvaluadorReestructura
{
    public function __construct(
        private readonly VerificadorBloqueos $bloqueos,
        private readonly EvaluacionRiesgoCredito $riesgos,
        private readonly ConfiguracionMotorCredito $configuracion,
    ) {}

    /**
     * @param  Collection<int, Credito>  $creditos
     * @param  array<string, mixed>  $simulacion  resultado de SimuladorReestructura::calcular
     * @param  array{ingreso_mensual?: string|null, egreso_mensual?: string|null}  $capacidad
     * @return array<string, mixed>
     */
    public function evaluar(SolicitudReestructura $s, Collection $creditos, array $simulacion, array $capacidad, ?int $usuarioId): array
    {
        $motivos = [];
        $politica = PoliticaReestructura::vigente();

        $bloqueos = $this->bloqueosVigentes($s);
        foreach ($bloqueos as $b) {
            $motivos[] = 'Persona bloqueada para '.($s->tipo->operacionBloqueo() ?? 'la operación').': '.$b['motivo'];
        }

        foreach ($creditos as $c) {
            $p = $this->configuracion->versionProducto($c)->politica;
            $saldo = SaldoCredito::query()->where('credito_id', $c->id)->first();
            switch ($s->tipo) {
                case TipoReestructura::Reestructura:
                    if ($p !== null && ! $p->reestructura_permitida) {
                        $motivos[] = "El producto del crédito {$c->numero_contrato} no permite reestructuras.";
                    }
                    $previas = RegistroReestructura::query()->where('credito_id', $c->id)->where('tipo', 'reestructura')->count();
                    if ($p !== null && $p->reestructura_maximo !== null && $previas >= $p->reestructura_maximo) {
                        $motivos[] = "El crédito {$c->numero_contrato} ya tiene {$previas} reestructura(s); la política permite {$p->reestructura_maximo}.";
                    }
                    break;
                case TipoReestructura::Renovacion:
                case TipoReestructura::Refinanciamiento:
                case TipoReestructura::Unificacion:
                    if ($p !== null && ! $p->renovacion_permitida) {
                        $motivos[] = "El producto del crédito {$c->numero_contrato} no permite renovaciones.";
                    }
                    if ($p !== null && $saldo !== null) {
                        if ($p->renovacion_cuotas_pagadas_minimas !== null && $saldo->cuotas_pagadas < $p->renovacion_cuotas_pagadas_minimas) {
                            $motivos[] = "El crédito {$c->numero_contrato} tiene {$saldo->cuotas_pagadas} cuota(s) pagada(s); se requieren {$p->renovacion_cuotas_pagadas_minimas}.";
                        }
                        if ($p->renovacion_porcentaje_pagado_minimo !== null && $c->monto->isPositive()) {
                            $pagado = Decimal::dividir($c->monto->minus($saldo->saldo_capital), $c->monto, 12);
                            if ($pagado->isLessThan($p->renovacion_porcentaje_pagado_minimo)) {
                                $motivos[] = "El crédito {$c->numero_contrato} lleva ".$pagado->multipliedBy(100)->toScale(2, RoundingMode::Down).' % de capital pagado; se requiere '.$p->renovacion_porcentaje_pagado_minimo->multipliedBy(100)->toScale(2).' %.';
                            }
                        }
                    }
                    break;
                case TipoReestructura::Castigo:
                    if ($c->estado !== EstadoCredito::Vencido) {
                        $motivos[] = "El crédito {$c->numero_contrato} no está en cartera vencida.";
                    } elseif (($dias = ApoyoSolicitudes::diasVencido($c, $s->fecha_efectiva)) < $politica->dias_minimos_castigo) {
                        $motivos[] = "El crédito {$c->numero_contrato} tiene {$dias} días de atraso; el castigo requiere {$politica->dias_minimos_castigo}.";
                    }
                    break;
                case TipoReestructura::Condonacion:
                    break;
            }
        }
        if ($s->capitalizar_intereses && ! $politica->permite_capitalizar_intereses) {
            $motivos[] = 'La política de la empresa no permite capitalizar intereses.';
        }
        if ($s->capitalizar_moratorios && ! $politica->permite_capitalizar_moratorios) {
            $motivos[] = 'La política de la empresa no permite capitalizar moratorios.';
        }

        $cap = $this->capacidad($simulacion, $capacidad, $politica->ratio_capacidad_pago);
        $riesgo = null;
        if ($s->tipo->creaCreditoNuevo() && $politica->requiere_evaluacion_riesgo) {
            $riesgo = $this->riesgo($s, $creditos, $usuarioId);
            if ($riesgo['resultado'] === 'rechazar' || $riesgo['resultado'] === 'error') {
                $motivos[] = 'Riesgos: '.($riesgo['resultado'] === 'error' ? ($riesgo['error'] ?? 'evaluación no disponible') : implode('; ', $riesgo['motivos']));
            }
        }

        return [
            'resultado' => $motivos === [] ? 'apta' : 'no_apta',
            'motivos' => $motivos,
            'bloqueos' => $bloqueos,
            'capacidad_pago' => $cap,
            'riesgo' => $riesgo,
            'evaluado_en' => now()->toIso8601String(),
        ];
    }

    /** @return list<array{tipo: string, origen: string, motivo: string, vigente_hasta: string|null}> */
    public function bloqueosVigentes(SolicitudReestructura $s): array
    {
        $operacion = $s->tipo->operacionBloqueo();
        if ($operacion === null) {
            return [];
        }

        return array_map(fn (BloqueoAplicable $b) => [
            'tipo' => $b->tipo,
            'origen' => $b->deOtraEmpresa ? 'corporativo' : 'empresa',
            'motivo' => $b->deOtraEmpresa ? 'Bloqueo de otra empresa del corporativo ('.$b->tipo.')' : (string) ($b->motivo ?? $b->tipo),
            'vigente_hasta' => $b->vigenteHasta,
        ], $this->bloqueos->verificar($s->persona_id, $operacion));
    }

    /**
     * @param  array<string, mixed>  $simulacion
     * @param  array{ingreso_mensual?: string|null, egreso_mensual?: string|null}  $d
     * @return array<string, mixed>|null
     */
    private function capacidad(array $simulacion, array $d, BigDecimal $ratio): ?array
    {
        if (! isset($d['ingreso_mensual']) || $simulacion['cuota_nueva'] === null || $simulacion['periodos_por_anio'] === null) {
            return null;
        }
        $ingreso = Decimal::monto($d['ingreso_mensual']);
        $egreso = Decimal::monto($d['egreso_mensual'] ?? '0');
        $disponible = $ingreso->minus($egreso);
        $cuotaMensual = Decimal::monto(Decimal::dividir(BigDecimal::of((string) $simulacion['cuota_nueva'])->multipliedBy((int) $simulacion['periodos_por_anio']), 12));
        $capacidad = Decimal::monto(Decimal::max($disponible, Decimal::monto(0))->multipliedBy($ratio));

        return [
            'ingreso_mensual' => Decimal::texto($ingreso),
            'egreso_mensual' => Decimal::texto($egreso),
            'disponible' => Decimal::texto($disponible),
            'cuota_mensual_equivalente' => Decimal::texto($cuotaMensual),
            'capacidad' => Decimal::texto($capacidad),
            'ratio' => (string) $ratio,
            'cumple' => $disponible->isPositive() && ! $cuotaMensual->isGreaterThan($capacidad),
        ];
    }

    /**
     * @param  Collection<int, Credito>  $creditos
     * @return array{resultado: string, motivos: list<string>, evaluacion_uuid?: string|null, error?: string}
     */
    private function riesgo(SolicitudReestructura $s, Collection $creditos, ?int $usuarioId): array
    {
        try {
            $r = $this->riesgos->evaluar($s->persona_id, $creditos->first()?->producto_crediticio_id, [], null, $usuarioId);

            return ['resultado' => $r->resultado->value, 'motivos' => $r->explicaciones(), 'evaluacion_uuid' => $r->evaluacionUuid];
        } catch (ExcepcionApi $e) {
            return ['resultado' => 'error', 'motivos' => [], 'error' => $e->getMessage()];
        }
    }
}
