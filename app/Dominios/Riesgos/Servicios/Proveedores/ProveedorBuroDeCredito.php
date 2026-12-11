<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

use App\Dominios\Riesgos\Datos\RespuestaBuro;
use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Http\Client\Response;

/**
 * Adaptador Buró de Crédito (API Gateway REST, formato JSON "Reporte de Crédito").
 *
 * TODO-verificar con la documentación del proveedor (contrato de otorgante): rutas exactas por
 * producto, nombres de campos, formato de fecha de nacimiento, códigos de producto y encabezados
 * de autenticación. Mapeo actual basado en la forma pública conocida:
 *   POST {base}/v1/{reporte-de-credito|prospector|score}
 *   Encabezados: x-api-key, username, password
 *   Cuerpo: consulta.persona.{encabezado, nombre, domicilios[]}
 *   Respuesta: respuesta.persona.{scoreBuroCredito[].valorScore, cuentas[].{formaPagoActual,
 *   saldoActual, fechaCierreCuenta}, resumenReporte[].numeroSolicitudesUltimos6Meses, hawkAlertConsulta[]}
 */
final class ProveedorBuroDeCredito extends ProveedorBuroHttp
{
    protected function ruta(SolicitudConsultaBuro $solicitud): string
    {
        return match ($solicitud->tipo) {
            TipoConsultaBuro::InformeCompleto => '/v1/reporte-de-credito',
            TipoConsultaBuro::Prospector => '/v1/prospector',
            TipoConsultaBuro::Score => '/v1/score',
        };
    }

    protected function cuerpo(SolicitudConsultaBuro $solicitud): array
    {
        $fecha = $solicitud->fechaNacimiento !== null ? date('dmY', (int) strtotime($solicitud->fechaNacimiento)) : null;
        $dom = $solicitud->domicilio ?? [];

        return ['consulta' => ['persona' => [
            'encabezado' => [
                'claveOtorgante' => $this->configuracion->credencial('clave_otorgante'),
                'numeroReferenciaOperador' => $solicitud->folioInterno,
                'productoRequerido' => $solicitud->tipo->value, // TODO-verificar: código numérico de producto
                'claveUnidadMonetaria' => 'MX',
                'idioma' => 'SP',
                'tipoConsulta' => 'I',
            ],
            'nombre' => array_filter([
                'apellidoPaterno' => $solicitud->primerApellido,
                'apellidoMaterno' => $solicitud->segundoApellido,
                'primerNombre' => $solicitud->nombres,
                'fechaNacimiento' => $fecha,
                'rfc' => $solicitud->rfc,
                'curp' => $solicitud->curp,
            ], fn ($v) => $v !== null),
            'domicilios' => $dom === [] ? [] : [array_filter([
                'direccion1' => trim(($dom['calle'] ?? '').' '.($dom['numero_exterior'] ?? '')),
                'coloniaPoblacion' => $dom['colonia'] ?? null,
                'delegacionMunicipio' => $dom['municipio'] ?? null,
                'estado' => $dom['estado'] ?? null,
                'cp' => $dom['codigo_postal'] ?? null,
            ], fn ($v) => $v !== null && $v !== '')],
        ]]];
    }

    protected function encabezados(string $cuerpoJson): array
    {
        return [
            'x-api-key' => $this->requerida('api_key'),
            'username' => $this->requerida('usuario'),
            'password' => $this->requerida('contrasena'),
        ];
    }

    protected function esSinHit(Response $respuesta): bool
    {
        // TODO-verificar: Buró responde 404 o un código de error "persona no encontrada".
        return $respuesta->status() === 404
            || data_get($respuesta->json() ?? [], 'respuesta.persona.encabezado.clavePersonaNoEncontrada') !== null;
    }

    protected function mapear(Response $respuesta, SolicitudConsultaBuro $solicitud): RespuestaBuro
    {
        /** @var array<string, mixed> $json */
        $json = $respuesta->json() ?? throw new \UnexpectedValueException('JSON vacío');
        $persona = (array) data_get($json, 'respuesta.persona', []);
        $cuentas = array_values(array_filter((array) ($persona['cuentas'] ?? []), 'is_array'));

        $abiertas = array_filter($cuentas, fn (array $c) => empty($c['fechaCierreCuenta']));
        $saldo = Decimal::sumar(array_map(fn (array $c) => BigDecimal::of(is_numeric($c['saldoActual'] ?? null) ? (string) $c['saldoActual'] : '0'), $abiertas));
        $mops = array_map(fn (array $c) => str_pad((string) preg_replace('/\D/', '', (string) ($c['formaPagoActual'] ?? '01')), 2, '0', STR_PAD_LEFT), $cuentas);
        $mopMax = $mops === [] ? null : max($mops);

        return new RespuestaBuro(
            estado: EstadoConsultaBuro::Exitosa,
            score: self::entero($persona, 'scoreBuroCredito.0.valorScore'),
            numCuentasAbiertas: $solicitud->tipo === TipoConsultaBuro::Score ? null : count($abiertas),
            saldoTotal: $solicitud->tipo === TipoConsultaBuro::Score ? null : Decimal::monto($saldo),
            peorAtrasoDias: $mopMax === null ? null : MapaMop::diasAtraso($mopMax),
            mopMaximo: $mopMax,
            consultas6m: self::entero($persona, 'resumenReporte.0.numeroSolicitudesUltimos6Meses'),
            alertas: array_values(array_map(fn ($a) => 'buro_'.mb_substr(strtolower((string) (is_array($a) ? ($a['codigoClave'] ?? 'hawk') : $a)), 0, 30), (array) ($persona['hawkAlertConsulta'] ?? []))),
            hitPld: false,
            folioProveedor: is_scalar($f = data_get($persona, 'encabezado.numeroControlConsulta')) ? mb_substr((string) $f, 0, 80) : null,
            cuerpoCrudo: $respuesta->body(),
        );
    }
}
