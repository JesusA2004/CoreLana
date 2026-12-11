<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\EtiquetaSolicitud;
use App\Dominios\Originacion\Modelos\Prospecto;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\ResolutorNivelAprobacion;
use App\Dominios\Originacion\Servicios\ValidadorReferenciasSolicitud;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Captura de una solicitud de crédito.
 *
 * - Fija la versión VIGENTE del producto (version_producto_id inmutable después).
 * - Verifica: bloqueos del titular, conflictos de interés (ejecutivo/gestor/promotor/capturista
 *   no pueden ser el solicitante), rangos del producto (rechazan), elegibilidad y exposición
 *   (quedan observadas; antes de aprobar exigen excepción autorizada).
 * - prevalidar() se invoca FUERA de la transacción idempotente: si la captura se rechaza, el
 *   resultado de la verificación queda registrado (verificaciones_solicitud sin solicitud).
 */
final class CapturarSolicitud
{
    public function __construct(
        private readonly ConsultaConfiguracionProducto $productos,
        private readonly VerificadorSolicitud $verificador,
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ResolutorNivelAprobacion $niveles,
        private readonly Folios $folios,
        private readonly ValidadorReferenciasSolicitud $referencias,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Ver construir()
     */
    public function prevalidar(array $datos, User $usuario): void
    {
        [$solicitud, $version] = $this->construir($datos, $usuario);
        $verificaciones = $this->verificador->verificar($solicitud, $version, MomentoVerificacion::Captura, [$usuario]);

        foreach ($verificaciones as $v) {
            if ($v->rechaza()) {
                $this->verificador->registrar($verificaciones, null, $solicitud->cliente_id, MomentoVerificacion::Captura, $usuario->id);
                VerificadorSolicitud::exigirSinRechazos($verificaciones);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(array $datos, User $usuario): SolicitudCredito
    {
        return DB::transaction(function () use ($datos, $usuario) {
            [$solicitud, $version] = $this->construir($datos, $usuario);
            $verificaciones = $this->verificador->verificar($solicitud, $version, MomentoVerificacion::Captura, [$usuario]);
            VerificadorSolicitud::exigirSinRechazos($verificaciones);

            $nivel = $this->niveles->resolver($version, $solicitud->monto_solicitado);
            $solicitud->forceFill([
                'folio' => $this->folios->siguiente('solicitud', '', 'S', 8),
                'estado' => EstadoSolicitud::Captura,
                'estado_cambiado_en' => Carbon::now(),
                'instancia_aprobacion' => $nivel->instancia,
                'aprobaciones_requeridas' => $nivel->aprobacionesRequeridas,
            ])->save();

            foreach (array_unique((array) ($datos['etiquetas'] ?? [])) as $etiqueta) {
                EtiquetaSolicitud::create(['solicitud_credito_id' => $solicitud->id, 'etiqueta' => (string) $etiqueta, 'creado_por' => $usuario->id]);
            }

            $this->verificador->registrar($verificaciones, $solicitud->id, $solicitud->cliente_id, MomentoVerificacion::Captura, $usuario->id);
            $this->maquina->registrarInicio($solicitud, $usuario);

            return $solicitud;
        });
    }

    /**
     * @param  array<string, mixed>  $d  cliente_id, producto (ProductoCrediticio), sucursal_id, nodo_id?, ejecutivo_usuario_id?,
     *                                   gestor_usuario_id?, promotor_usuario_id?, coordinador_usuario_id?, origen_credito?, fuente_fondeo_id?,
     *                                   grupo_id?, ruta_id? (ids internos ya resueltos desde uuid en la empresa), medio_divulgacion?, subestatus?, prospecto_id?, monto (string), plazo, frecuencia,
     *                                   periodos_gracia?, destino, destino_detalle?, canal, fecha_solicitud?, fecha_desembolso_estimada,
     *                                   fecha_primer_pago_estimada?
     * @return array{0: SolicitudCredito, 1: VersionProducto}
     */
    private function construir(array $d, User $usuario): array
    {
        /** @var ProductoCrediticio $producto */
        $producto = $d['producto'];
        $version = $this->productos->versionVigente($producto);

        /** @var Cliente $cliente */
        $cliente = Cliente::query()->findOrFail((int) $d['cliente_id']);

        if (! empty($d['prospecto_id'])) {
            $prospecto = Prospecto::query()->findOrFail((int) $d['prospecto_id']);
            if ($prospecto->cliente_id !== $cliente->id) {
                throw ErrorOriginacion::validacion(['prospecto' => ['El prospecto no corresponde al cliente.']]);
            }
        }

        $fechaSolicitud = isset($d['fecha_solicitud']) ? Carbon::parse((string) $d['fecha_solicitud']) : Carbon::today();
        $ejecutivo = (int) ($d['ejecutivo_usuario_id'] ?? $usuario->id);

        $solicitud = new SolicitudCredito([
            'cliente_id' => $cliente->id,
            'persona_id' => $cliente->persona_id,
            'prospecto_id' => $d['prospecto_id'] ?? null,
            'producto_crediticio_id' => $producto->id,
            'version_producto_id' => $version->id,
            'sucursal_id' => (int) $d['sucursal_id'],
            'nodo_id' => $d['nodo_id'] ?? null,
            'ejecutivo_usuario_id' => $ejecutivo,
            'gestor_usuario_id' => $d['gestor_usuario_id'] ?? null,
            'capturado_por' => $usuario->id,
            'promotor_usuario_id' => (int) ($d['promotor_usuario_id'] ?? $ejecutivo),
            'coordinador_usuario_id' => $d['coordinador_usuario_id'] ?? null,
            'origen_credito' => $d['origen_credito'] ?? 'nuevo',
            'fuente_fondeo_id' => $d['fuente_fondeo_id'] ?? null,
            'grupo_id' => $d['grupo_id'] ?? null,
            'ruta_id' => $d['ruta_id'] ?? null,
            'medio_divulgacion' => $d['medio_divulgacion'] ?? null,
            'subestatus' => $d['subestatus'] ?? null,
            'monto_solicitado' => Decimal::desdeEntrada($d['monto']),
            'plazo' => (int) $d['plazo'],
            'frecuencia' => Frecuencia::from((string) $d['frecuencia']),
            'periodos_gracia' => (int) ($d['periodos_gracia'] ?? 0),
            'destino' => $d['destino'],
            'destino_detalle' => $d['destino_detalle'] ?? null,
            'canal' => $d['canal'],
            'fecha_solicitud' => $fechaSolicitud->toDateString(),
            'fecha_desembolso_estimada' => (string) $d['fecha_desembolso_estimada'],
            'fecha_primer_pago_estimada' => $d['fecha_primer_pago_estimada'] ?? null,
        ]);
        $this->referencias->validar($solicitud);

        return [$solicitud, $version];
    }
}
