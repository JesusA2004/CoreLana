<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

use App\Dominios\Riesgos\Contratos\ProveedorBuro;
use App\Dominios\Riesgos\Datos\RespuestaBuro;
use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Servicios\ParametrosRiesgos;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Base de los adaptadores HTTP: endpoint validado contra la allowlist antes de cada llamada,
 * timeouts, reintentos (conexión, 429 y 5xx) y mTLS opcional con certificados dentro del
 * directorio de secretos. Nunca escribe en logs solicitud ni respuesta. En pruebas solo se
 * ejercita con Http::fake (nunca contra el proveedor real).
 */
abstract class ProveedorBuroHttp implements ProveedorBuro
{
    public function __construct(
        protected readonly ConfiguracionBuroEmpresa $configuracion,
        protected readonly ValidadorEndpointBuro $validador,
    ) {}

    /** Ruta relativa al endpoint base según el producto consultado. */
    abstract protected function ruta(SolicitudConsultaBuro $solicitud): string;

    /** @return array<string, mixed> */
    abstract protected function cuerpo(SolicitudConsultaBuro $solicitud): array;

    /** @return array<string, string> */
    abstract protected function encabezados(string $cuerpoJson): array;

    abstract protected function mapear(Response $respuesta, SolicitudConsultaBuro $solicitud): RespuestaBuro;

    /** El proveedor respondió "persona no encontrada". */
    abstract protected function esSinHit(Response $respuesta): bool;

    public function consultar(SolicitudConsultaBuro $solicitud): RespuestaBuro
    {
        try {
            $proveedor = $this->configuracion->proveedor;
            $base = $this->validador->validar($proveedor, $this->configuracion->ambiente->value, (string) $this->configuracion->endpoint_base);
            $json = json_encode($this->cuerpo($solicitud), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $respuesta = $this->cliente($base)
                ->withHeaders($this->encabezados($json))
                ->withBody($json, 'application/json')
                ->post($this->ruta($solicitud));
        } catch (ErrorRiesgos $e) {
            return RespuestaBuro::fallida('configuracion_invalida', $e->getMessage());
        } catch (ConnectionException) {
            return RespuestaBuro::fallida('timeout', 'El proveedor no respondió dentro del tiempo límite.');
        } catch (RequestException $e) {
            $respuesta = $e->response;
        } catch (Throwable $e) {
            return RespuestaBuro::fallida('error_cliente', 'Error al preparar o enviar la consulta ('.class_basename($e).').');
        }

        if ($this->esSinHit($respuesta)) {
            return new RespuestaBuro(EstadoConsultaBuro::SinHit, cuerpoCrudo: $respuesta->body(), tipoContenido: $this->tipoContenido($respuesta));
        }
        if (! $respuesta->successful()) {
            return RespuestaBuro::fallida('http_'.$respuesta->status(), 'El proveedor respondió con estado HTTP '.$respuesta->status().'.', $respuesta->body());
        }

        try {
            return $this->mapear($respuesta, $solicitud);
        } catch (Throwable) {
            return RespuestaBuro::fallida('respuesta_invalida', 'La respuesta del proveedor no tiene el formato esperado.', $respuesta->body());
        }
    }

    protected function cliente(string $base): PendingRequest
    {
        $opciones = [];
        $cert = $this->configuracion->credencial('ruta_certificado');
        $llave = $this->configuracion->credencial('ruta_llave_privada');
        if ($cert !== null) {
            $opciones['cert'] = $this->validador->rutaSecreto($cert);
        }
        if ($llave !== null) {
            $opciones['ssl_key'] = $this->validador->rutaSecreto($llave);
        }

        return Http::baseUrl($base)
            ->acceptJson()
            ->timeout(ParametrosRiesgos::timeoutSegundos())
            ->connectTimeout(ParametrosRiesgos::timeoutConexionSegundos())
            ->withOptions($opciones + ['allow_redirects' => false])
            ->retry(
                max(1, ParametrosRiesgos::reintentos() + 1),
                ParametrosRiesgos::esperaReintentoMs(),
                fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                throw: false,
            );
    }

    protected function requerida(string $llave): string
    {
        return $this->configuracion->credencial($llave)
            ?? throw new ErrorRiesgos('credenciales_incompletas', 'Falta la credencial '.$llave.' del proveedor.');
    }

    private function tipoContenido(Response $respuesta): string
    {
        return mb_substr((string) ($respuesta->header('Content-Type') ?: 'application/json'), 0, 60);
    }

    /**
     * @param  array<mixed>  $datos
     */
    protected static function entero(array $datos, string $ruta): ?int
    {
        $v = data_get($datos, $ruta);

        return is_numeric($v) ? (int) $v : null;
    }
}
