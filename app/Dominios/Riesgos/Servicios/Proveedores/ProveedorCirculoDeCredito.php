<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

use App\Dominios\Riesgos\Datos\RespuestaBuro;
use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Http\Client\Response;

/**
 * Adaptador Círculo de Crédito (API Hub, Reporte de Crédito Consolidado).
 *
 * TODO-verificar con la documentación del proveedor: rutas por producto y versión, campos y
 * algoritmo exacto de firma. Mapeo actual basado en la forma pública conocida:
 *   POST {base}/v2/{rcc|rccficoscore|ficoscore}
 *   Encabezados: x-api-key y x-signature (ECDSA-SHA256 del cuerpo, hex) con la llave privada
 *   registrada ante Círculo (obligatoria en producción).
 *   Cuerpo: apellidoPaterno, apellidoMaterno, primerNombre, fechaNacimiento (AAAA-MM-DD), RFC, CURP,
 *   nacionalidad, domicilio{direccion, coloniaPoblacion, delegacionMunicipio, estado, CP}.
 *   Respuesta: folioConsulta, scores[].valor, creditos[].{saldoActual, peorAtraso, pagoActual,
 *   fechaCierreCuenta}, consultas[].fechaConsulta; 404 = persona no encontrada.
 */
final class ProveedorCirculoDeCredito extends ProveedorBuroHttp
{
    protected function ruta(SolicitudConsultaBuro $solicitud): string
    {
        return match ($solicitud->tipo) {
            TipoConsultaBuro::InformeCompleto => '/v2/rcc',
            TipoConsultaBuro::Prospector => '/v2/rccficoscore',
            TipoConsultaBuro::Score => '/v2/ficoscore',
        };
    }

    protected function cuerpo(SolicitudConsultaBuro $solicitud): array
    {
        $dom = $solicitud->domicilio ?? [];

        return array_filter([
            'folioOtorgante' => $solicitud->folioInterno,
            'apellidoPaterno' => $solicitud->primerApellido,
            'apellidoMaterno' => $solicitud->segundoApellido ?? 'NO PROPORCIONADO',
            'primerNombre' => $solicitud->nombres,
            'fechaNacimiento' => $solicitud->fechaNacimiento,
            'RFC' => $solicitud->rfc,
            'CURP' => $solicitud->curp,
            'nacionalidad' => 'MX',
            'domicilio' => $dom === [] ? null : array_filter([
                'direccion' => trim(($dom['calle'] ?? '').' '.($dom['numero_exterior'] ?? '')),
                'coloniaPoblacion' => $dom['colonia'] ?? null,
                'delegacionMunicipio' => $dom['municipio'] ?? null,
                'estado' => $dom['estado'] ?? null,
                'CP' => $dom['codigo_postal'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''),
        ], fn ($v) => $v !== null);
    }

    protected function encabezados(string $cuerpoJson): array
    {
        $encabezados = ['x-api-key' => $this->requerida('api_key')];
        $rutaLlave = $this->configuracion->credencial('ruta_llave_firma');
        if ($rutaLlave === null) {
            if ($this->configuracion->ambiente === AmbienteBuro::Produccion) {
                throw new ErrorRiesgos('credenciales_incompletas', 'Círculo de Crédito en producción requiere la llave de firma.');
            }

            return $encabezados;
        }

        $pem = (string) file_get_contents($this->validador->rutaSecreto($rutaLlave));
        $llave = openssl_pkey_get_private($pem);
        if ($llave === false || ! openssl_sign($cuerpoJson, $firma, $llave, OPENSSL_ALGO_SHA256)) {
            throw new ErrorRiesgos('firma_invalida', 'No fue posible firmar la solicitud con la llave configurada.');
        }

        return $encabezados + ['x-signature' => bin2hex($firma)];
    }

    protected function esSinHit(Response $respuesta): bool
    {
        return $respuesta->status() === 404;
    }

    protected function mapear(Response $respuesta, SolicitudConsultaBuro $solicitud): RespuestaBuro
    {
        /** @var array<string, mixed> $json */
        $json = $respuesta->json() ?? throw new \UnexpectedValueException('JSON vacío');
        $creditos = array_values(array_filter((array) ($json['creditos'] ?? []), 'is_array'));
        $abiertos = array_filter($creditos, fn (array $c) => empty($c['fechaCierreCuenta']));
        $saldo = Decimal::sumar(array_map(fn (array $c) => BigDecimal::of(is_numeric($c['saldoActual'] ?? null) ? (string) $c['saldoActual'] : '0'), $abiertos));
        $peorAtraso = array_reduce($creditos, fn (int $max, array $c) => max($max, is_numeric($c['peorAtraso'] ?? null) ? (int) $c['peorAtraso'] : 0), 0);
        $mops = array_values(array_filter(array_map(fn (array $c) => preg_match('/^\d{1,2}$/', (string) ($c['pagoActual'] ?? '')) ? str_pad((string) $c['pagoActual'], 2, '0', STR_PAD_LEFT) : null, $creditos)));
        $limite = now()->subMonths(6)->toDateString();
        $consultas = count(array_filter((array) ($json['consultas'] ?? []), fn ($c) => is_array($c) && (string) ($c['fechaConsulta'] ?? '') >= $limite));
        $esScore = $solicitud->tipo === TipoConsultaBuro::Score;

        return new RespuestaBuro(
            estado: EstadoConsultaBuro::Exitosa,
            score: self::entero($json, 'scores.0.valor'),
            numCuentasAbiertas: $esScore ? null : count($abiertos),
            saldoTotal: $esScore ? null : Decimal::monto($saldo),
            peorAtrasoDias: $esScore ? null : $peorAtraso,
            mopMaximo: $mops === [] ? null : max($mops),
            consultas6m: $esScore ? null : $consultas,
            alertas: [],
            hitPld: false,
            folioProveedor: is_scalar($json['folioConsulta'] ?? null) ? mb_substr((string) $json['folioConsulta'], 0, 80) : null,
            cuerpoCrudo: $respuesta->body(),
        );
    }
}
