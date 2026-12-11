<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Dominios\Riesgos\Enums\ClaveProveedorBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Servicios\Proveedores\FabricaProveedoresBuro;
use App\Dominios\Riesgos\Servicios\Proveedores\ValidadorEndpointBuro;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Alta y cambio de configuraciones de buró por empresa. Las credenciales nunca se devuelven ni se
 * auditan: la bitácora solo registra QUÉ llaves cambiaron.
 */
final class ServicioConfiguracionBuro
{
    public function __construct(
        private readonly ValidadorEndpointBuro $validador,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  proveedor, ambiente, endpoint_base?, credenciales?, activo?, limite_consultas_dia?, costo_consulta?, ventana_reutilizacion_dias?
     */
    public function crear(array $datos, int $usuarioId): ConfiguracionBuroEmpresa
    {
        /** @var CatalogoProveedorBuro $proveedor */
        $proveedor = CatalogoProveedorBuro::query()->where('clave', $datos['proveedor'])->where('activo', true)->first()
            ?? throw new ErrorRiesgos('proveedor_no_encontrado', 'Proveedor de buró no disponible.', null, 404);
        $ambiente = AmbienteBuro::from((string) $datos['ambiente']);

        return DB::transaction(function () use ($datos, $proveedor, $ambiente, $usuarioId) {
            if (ConfiguracionBuroEmpresa::query()->where('proveedor_buro_id', $proveedor->id)->where('ambiente', $ambiente->value)->exists()) {
                throw ErrorRiesgos::conflicto('configuracion_duplicada', 'Ya existe una configuración para ese proveedor y ambiente; edítela.');
            }

            $config = new ConfiguracionBuroEmpresa([
                'proveedor_buro_id' => $proveedor->id,
                'ambiente' => $ambiente,
                'activo' => (bool) ($datos['activo'] ?? true),
                'limite_consultas_dia' => (int) ($datos['limite_consultas_dia'] ?? 100),
                'costo_consulta' => Decimal::monto((string) ($datos['costo_consulta'] ?? '0')),
                'ventana_reutilizacion_dias' => (int) ($datos['ventana_reutilizacion_dias'] ?? 30),
                'creado_por' => $usuarioId,
            ]);
            $config->setRelation('proveedor', $proveedor);
            $llaves = $this->aplicarSensibles($config, $datos);
            $config->save();

            $this->auditoria->registrar('riesgos.configuracion_buro.creada', $config, null, [
                'proveedor' => $proveedor->clave->value, 'ambiente' => $ambiente->value, 'endpoint_base' => $config->endpoint_base,
                'credenciales_capturadas' => $llaves, 'limite_consultas_dia' => $config->limite_consultas_dia,
            ]);

            return $config;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  endpoint_base?, credenciales?, activo?, limite_consultas_dia?, costo_consulta?, ventana_reutilizacion_dias?
     */
    public function actualizar(ConfiguracionBuroEmpresa $config, array $datos, int $usuarioId): ConfiguracionBuroEmpresa
    {
        return DB::transaction(function () use ($config, $datos, $usuarioId) {
            /** @var ConfiguracionBuroEmpresa $fila */
            $fila = ConfiguracionBuroEmpresa::query()->with('proveedor')->whereKey($config->id)->lockForUpdate()->firstOrFail();
            $antes = ['endpoint_base' => $fila->endpoint_base, 'activo' => $fila->activo, 'limite_consultas_dia' => $fila->limite_consultas_dia,
                'costo_consulta' => (string) $fila->costo_consulta, 'ventana_reutilizacion_dias' => $fila->ventana_reutilizacion_dias];

            if (array_key_exists('activo', $datos)) {
                $fila->activo = (bool) $datos['activo'];
            }
            if (array_key_exists('limite_consultas_dia', $datos)) {
                $fila->limite_consultas_dia = (int) $datos['limite_consultas_dia'];
            }
            if (array_key_exists('ventana_reutilizacion_dias', $datos)) {
                $fila->ventana_reutilizacion_dias = (int) $datos['ventana_reutilizacion_dias'];
            }
            if (array_key_exists('costo_consulta', $datos)) {
                $fila->costo_consulta = Decimal::monto((string) $datos['costo_consulta']);
            }
            $llaves = $this->aplicarSensibles($fila, $datos + ['endpoint_base' => $fila->endpoint_base]);
            $fila->actualizado_por = $usuarioId;
            $fila->save();

            $this->auditoria->registrar('riesgos.configuracion_buro.actualizada', $fila, $antes, [
                'endpoint_base' => $fila->endpoint_base, 'activo' => $fila->activo, 'limite_consultas_dia' => $fila->limite_consultas_dia,
                'costo_consulta' => (string) $fila->costo_consulta, 'ventana_reutilizacion_dias' => $fila->ventana_reutilizacion_dias,
                'credenciales_modificadas' => array_key_exists('credenciales', $datos) ? $llaves : [],
            ]);

            return $fila;
        });
    }

    /**
     * Valida endpoint (allowlist) y credenciales; devuelve las llaves de credenciales capturadas.
     *
     * @param  array<string, mixed>  $datos
     * @return list<string>
     */
    private function aplicarSensibles(ConfiguracionBuroEmpresa $config, array $datos): array
    {
        $proveedor = $config->proveedor;
        $esSimulador = $proveedor->clave === ClaveProveedorBuro::Simulador;
        if ($esSimulador && ! FabricaProveedoresBuro::simuladorPermitido()) {
            throw new ErrorRiesgos('simulador_no_permitido', 'El simulador de buró no se puede configurar en producción.');
        }

        if ($esSimulador) {
            $config->endpoint_base = null;
        } else {
            $endpoint = $datos['endpoint_base'] ?? null;
            if (! is_string($endpoint) || $endpoint === '') {
                throw new ErrorRiesgos('endpoint_requerido', 'El endpoint del proveedor es obligatorio.');
            }
            $config->endpoint_base = $this->validador->validar($proveedor, $config->ambiente->value, $endpoint);
        }

        if (array_key_exists('credenciales', $datos) && is_array($datos['credenciales'])) {
            $actuales = $config->credenciales_cifradas ?? [];
            foreach ($datos['credenciales'] as $llave => $valor) {
                if (! in_array($llave, ConfiguracionBuroEmpresa::LLAVES_CREDENCIALES, true)) {
                    throw new ErrorRiesgos('credencial_no_soportada', 'Llave de credencial no soportada: '.$llave);
                }
                if (str_starts_with((string) $llave, 'ruta_') && is_string($valor) && $valor !== '') {
                    $this->validador->rutaSecreto($valor);
                }
                $actuales[$llave] = $valor === '' ? null : $valor;
            }
            $config->credenciales_cifradas = array_filter($actuales, fn ($v) => $v !== null);
        }

        if (! $esSimulador && $proveedor->requiere_credenciales && $config->credencial('api_key') === null) {
            throw new ErrorRiesgos('credenciales_incompletas', 'El proveedor requiere al menos la api_key.');
        }

        return array_keys(array_filter($config->credencialesCapturadas()));
    }
}
