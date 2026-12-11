<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

use App\Dominios\Riesgos\Contratos\ProveedorBuro;
use App\Dominios\Riesgos\Datos\RespuestaBuro;
use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use Brick\Math\BigDecimal;

/**
 * Simulador sandbox determinista (nunca datos reales). El resultado depende SOLO del SHA-256 de
 * "corelana-simulador-buro|" + llave (CURP, si no RFC, si no nombre|fecha). Con bytes b0..b8:
 *
 *   b0 < 13                     → sin_hit (≈5 %)
 *   score  = 450 + ((b1·256 + b2) mod 401)          (450..850)
 *   MOP    = score ≥ 700: b3 < 200 ? 01 : 02
 *            600–699: [01,02,03][b3 mod 3];  520–599: [02,03,04,05][b3 mod 4]
 *            < 520:   [04,05,06,07,96,97][b3 mod 6]
 *   peor atraso (días) por MOP: 01→0, 02→29, 03→59, 04→89, 05→119, 06→149, 07/96/97→365
 *   cuentas abiertas = 1 + (b4 mod 8)
 *   saldo total = cuentas × (5000 + ((b5·256 + b6) mod 45001)) .00
 *   consultas 6m = b7 mod 10
 *   hit PLD = (b8 = 255)
 *   alertas: consultas_excesivas (≥6), cartera_vencida (MOP ≥ 05), sobreendeudamiento (≥7 cuentas),
 *            coincidencia_pld (hit PLD)
 * El tipo `score` solo devuelve el score. docs/riesgos.md documenta la misma regla.
 */
final class ProveedorBuroSimulador implements ProveedorBuro
{
    private const ATRASO_POR_MOP = ['01' => 0, '02' => 29, '03' => 59, '04' => 89, '05' => 119, '06' => 149, '07' => 365, '96' => 365, '97' => 365];

    public function consultar(SolicitudConsultaBuro $solicitud): RespuestaBuro
    {
        $h = hash('sha256', 'corelana-simulador-buro|'.$solicitud->llaveDeterminista(), true);
        $b = static fn (int $i): int => ord($h[$i]);
        $folio = 'SIM-'.strtoupper(substr(bin2hex($h), 0, 12));

        if ($b(0) < 13) {
            return new RespuestaBuro(EstadoConsultaBuro::SinHit, folioProveedor: $folio, cuerpoCrudo: $this->json([
                'simulado' => true, 'folio' => $folio, 'resultado' => 'SIN_HIT', 'mensaje' => 'Persona no encontrada en la base simulada',
            ]));
        }

        $score = 450 + ((($b(1) << 8) | $b(2)) % 401);
        $mop = match (true) {
            $score >= 700 => $b(3) < 200 ? '01' : '02',
            $score >= 600 => ['01', '02', '03'][$b(3) % 3],
            $score >= 520 => ['02', '03', '04', '05'][$b(3) % 4],
            default => ['04', '05', '06', '07', '96', '97'][$b(3) % 6],
        };

        if ($solicitud->tipo === TipoConsultaBuro::Score) {
            return new RespuestaBuro(EstadoConsultaBuro::Exitosa, score: $score, folioProveedor: $folio, cuerpoCrudo: $this->json([
                'simulado' => true, 'folio' => $folio, 'producto' => 'score', 'score' => ['valor' => $score, 'modelo' => 'SIMULADO-1'],
            ]));
        }

        $cuentas = 1 + ($b(4) % 8);
        $saldoPorCuenta = 5000 + ((($b(5) << 8) | $b(6)) % 45001);
        $saldo = BigDecimal::of($cuentas * $saldoPorCuenta)->toScale(2);
        $consultas = $b(7) % 10;
        $hitPld = $b(8) === 255;
        $alertas = array_values(array_filter([
            $consultas >= 6 ? 'consultas_excesivas' : null,
            (int) $mop >= 5 ? 'cartera_vencida' : null,
            $cuentas >= 7 ? 'sobreendeudamiento' : null,
            $hitPld ? 'coincidencia_pld' : null,
        ]));

        $lineas = [];
        for ($i = 1; $i <= $cuentas; $i++) {
            $lineas[] = [
                'otorgante' => 'OTORGANTE SIMULADO '.$i,
                'tipo_credito' => ['PL', 'TC', 'CC', 'AU'][($b(9) + $i) % 4],
                'saldo_actual' => (string) BigDecimal::of($saldoPorCuenta)->toScale(2),
                'mop' => $i === 1 ? $mop : '01',
            ];
        }

        return new RespuestaBuro(
            estado: EstadoConsultaBuro::Exitosa,
            score: $score,
            numCuentasAbiertas: $cuentas,
            saldoTotal: $saldo,
            peorAtrasoDias: self::ATRASO_POR_MOP[$mop],
            mopMaximo: $mop,
            consultas6m: $consultas,
            alertas: $alertas,
            hitPld: $hitPld,
            folioProveedor: $folio,
            cuerpoCrudo: $this->json([
                'simulado' => true,
                'folio' => $folio,
                'producto' => $solicitud->tipo->value,
                'score' => ['valor' => $score, 'modelo' => 'SIMULADO-1'],
                'resumen' => ['cuentas_abiertas' => $cuentas, 'saldo_total' => (string) $saldo, 'mop_maximo' => $mop, 'consultas_6m' => $consultas],
                'cuentas' => $lineas,
                'alertas' => $alertas,
            ]),
        );
    }

    /** @param  array<string, mixed>  $datos */
    private function json(array $datos): string
    {
        return json_encode($datos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
