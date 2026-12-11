<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Riesgos\Contratos\EvaluacionRiesgoCredito;
use App\Dominios\Riesgos\Datos\MotivoRiesgo;
use App\Dominios\Riesgos\Datos\ResultadoEvaluacionRiesgo;
use App\Dominios\Riesgos\Enums\EstadoCoincidencia;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\EstadoPolitica;
use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Dominios\Riesgos\Enums\VariableRiesgo;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\CoincidenciaLista;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Modelos\EvaluacionRiesgo;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use App\Nucleo\Auditoria\Auditoria;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Motor de políticas de riesgo.
 *
 * Política aplicable: la publicada del producto; si no hay, la general (producto NULL). Sin ninguna:
 * falla cerrado (riesgos.sin_politica_publicada).
 * Cada regla expresa la condición que debe cumplirse; si no se cumple se agrega un motivo con su
 * resultado (revisar/rechazar) y explicación. Si falta el dato, aplica resultado_dato_faltante.
 * Resultado = el más severo de los motivos; sin motivos = aprobar. Toda evaluación se persiste
 * (evaluaciones_riesgo, inmutable) y se audita.
 */
final class EvaluadorRiesgo implements EvaluacionRiesgoCredito
{
    /** Antigüedad máxima de la consulta de buró usada para evaluar. */
    public const ANTIGUEDAD_MAXIMA_CONSULTA_DIAS = 90;

    public function __construct(private readonly Auditoria $auditoria) {}

    public function evaluar(int $personaId, ?int $productoCrediticioId, array $variablesSolicitud = [], ?int $solicitudCreditoId = null, ?int $usuarioId = null): ResultadoEvaluacionRiesgo
    {
        $politica = $this->politicaAplicable($productoCrediticioId);
        $consulta = $this->consultaVigente($personaId);
        $variables = $this->variablesPropias($personaId, $consulta) + $this->variablesSolicitud($variablesSolicitud);

        $resultado = ResultadoRiesgo::Aprobar;
        $motivos = [];
        foreach ($politica->reglas as $regla) {
            $observado = $variables[$regla->variable->value] ?? null;
            $umbral = self::texto($regla->valor);
            if ($observado === null) {
                $motivo = new MotivoRiesgo($regla->clave, $regla->variable->value, $regla->operador->value, $umbral, null,
                    $politica->resultado_dato_faltante, 'Dato no disponible ('.$regla->variable->value.'): '.$regla->explicacion);
            } elseif (! $regla->operador->cumple($observado, $regla->valor)) {
                $motivo = new MotivoRiesgo($regla->clave, $regla->variable->value, $regla->operador->value, $umbral, self::texto($observado),
                    $regla->resultado_incumplimiento, $regla->explicacion);
            } else {
                continue;
            }
            $motivos[] = $motivo;
            $resultado = $resultado->peor($motivo->resultado);
        }

        $variablesTexto = array_map(fn (?BigDecimal $v) => $v === null ? null : self::texto($v), $variables);
        ksort($variablesTexto);

        return DB::transaction(function () use ($personaId, $solicitudCreditoId, $politica, $consulta, $resultado, $motivos, $variablesTexto, $usuarioId) {
            $evaluacion = EvaluacionRiesgo::create([
                'persona_id' => $personaId,
                'solicitud_credito_id' => $solicitudCreditoId,
                'politica_riesgo_id' => $politica->id,
                'consulta_buro_id' => $consulta?->id,
                'resultado' => $resultado,
                'motivos' => array_map(fn (MotivoRiesgo $m) => $m->aArreglo(), $motivos),
                'variables' => $variablesTexto,
                'evaluado_por' => $usuarioId,
                'evaluado_en' => CarbonImmutable::now(),
            ]);
            $this->auditoria->registrar('riesgos.evaluacion.ejecutada', $evaluacion, null, [
                'politica' => $politica->clave, 'version' => $politica->version, 'resultado' => $resultado->value,
                'motivos' => array_map(fn (MotivoRiesgo $m) => $m->clave, $motivos),
            ]);

            return new ResultadoEvaluacionRiesgo($resultado, $motivos, $variablesTexto, $politica->id, $politica->uuid, $politica->clave,
                $politica->version, $consulta?->id, $evaluacion->id, $evaluacion->uuid);
        });
    }

    public function ultimaConsultaValida(int $personaId): ?int
    {
        return $this->consultaVigente($personaId)?->id;
    }

    public function politicaAplicable(?int $productoCrediticioId): PoliticaRiesgo
    {
        $base = fn () => PoliticaRiesgo::query()->with('reglas')->where('estado', EstadoPolitica::Publicada->value)->orderByDesc('publicada_en')->orderByDesc('id');

        /** @var PoliticaRiesgo|null $politica */
        $politica = $productoCrediticioId !== null ? $base()->where('producto_crediticio_id', $productoCrediticioId)->first() : null;
        $politica ??= $base()->whereNull('producto_crediticio_id')->first();

        return $politica ?? throw ErrorRiesgos::conflicto('sin_politica_publicada', 'No hay una política de riesgo publicada aplicable.');
    }

    private function consultaVigente(int $personaId): ?ConsultaBuro
    {
        /** @var ConsultaBuro|null */
        return ConsultaBuro::query()
            ->where('persona_id', $personaId)
            ->whereIn('estado', [EstadoConsultaBuro::Exitosa->value, EstadoConsultaBuro::SinHit->value])
            ->where('respondida_en', '>=', CarbonImmutable::now()->subDays(self::ANTIGUEDAD_MAXIMA_CONSULTA_DIAS))
            ->orderByDesc('respondida_en')->orderByDesc('id')
            ->first();
    }

    /**
     * @return array<string, BigDecimal|null>
     */
    private function variablesPropias(int $personaId, ?ConsultaBuro $c): array
    {
        $ent = static fn (?int $v): ?BigDecimal => $v === null ? null : BigDecimal::of($v);
        $sinHit = $c?->estado === EstadoConsultaBuro::SinHit;

        $confirmadas = CoincidenciaLista::query()->where('persona_id', $personaId)->where('estado', EstadoCoincidencia::Confirmada->value)->exists();
        $bloqueoPld = BloqueoPersona::query()->vigentes()->where('persona_id', $personaId)->where('tipo', TipoBloqueo::Pld->value)->exists();
        $pendientes = CoincidenciaLista::query()->where('persona_id', $personaId)->where('estado', EstadoCoincidencia::Pendiente->value)->count();

        return [
            VariableRiesgo::Score->value => $ent($c?->score),
            VariableRiesgo::PeorAtrasoDias->value => $ent($c?->peor_atraso_dias),
            VariableRiesgo::MopMaximo->value => $c?->mop_maximo !== null ? BigDecimal::of((int) $c->mop_maximo) : null,
            VariableRiesgo::Consultas6m->value => $ent($c?->consultas_6m),
            VariableRiesgo::CuentasAbiertas->value => $ent($c?->num_cuentas_abiertas),
            VariableRiesgo::SaldoTotalBuro->value => $c?->saldo_total,
            VariableRiesgo::SinHitBuro->value => $c === null ? null : BigDecimal::of($sinHit ? 1 : 0),
            VariableRiesgo::HitPld->value => $c === null ? null : BigDecimal::of($c->hit_pld ? 1 : 0),
            VariableRiesgo::EnListaControl->value => BigDecimal::of($confirmadas || $bloqueoPld ? 1 : 0),
            VariableRiesgo::CoincidenciasPendientes->value => BigDecimal::of($pendientes),
        ];
    }

    /**
     * Solo variables que no son propias de Riesgos; las desconocidas se ignoran.
     *
     * @param  array<string, BigDecimal|int|string|bool|null>  $entrada
     * @return array<string, BigDecimal|null>
     */
    private function variablesSolicitud(array $entrada): array
    {
        $r = [];
        foreach ($entrada as $llave => $valor) {
            $variable = VariableRiesgo::tryFrom($llave);
            if ($variable === null || $variable->esPropia()) {
                continue;
            }
            $r[$llave] = match (true) {
                $valor === null => null,
                is_bool($valor) => BigDecimal::of($valor ? 1 : 0),
                $valor instanceof BigDecimal => $valor,
                default => BigDecimal::of((string) $valor),
            };
        }

        return $r;
    }

    private static function texto(BigDecimal $v): string
    {
        return (string) $v->strippedOfTrailingZeros();
    }
}
