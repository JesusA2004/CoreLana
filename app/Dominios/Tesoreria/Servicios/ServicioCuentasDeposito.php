<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Tesoreria\Enums\AlcanceCuentaDeposito;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\CuentaDepositoCliente;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Configuración versionada de la cuenta de depósito para clientes.
 * Nunca sobrescribe: cada cambio crea una versión nueva que cierra la abierta del mismo ámbito
 * en el instante de inicio de la nueva. No hay caché que invalidar: ResolutorCuentaDeposito lee en vivo.
 */
final class ServicioCuentasDeposito
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  (validado por la API)
     */
    public function configurar(array $datos, ?int $usuarioId = null): CuentaDepositoCliente
    {
        return DB::transaction(function () use ($datos, $usuarioId) {
            $cuenta = CuentaBancaria::query()->where('uuid', $datos['cuenta_bancaria'])->first()
                ?? throw new ErrorTesoreria('La cuenta bancaria no existe en la empresa.', 'tesoreria.cuenta_inexistente');
            if (! $cuenta->estaActiva()) {
                throw new ErrorTesoreria('La cuenta bancaria está inactiva.', 'tesoreria.cuenta_inactiva');
            }

            $regionId = $this->idPorUuid(Region::class, $datos['region'] ?? null, 'región');
            $sucursalId = $this->idPorUuid(Sucursal::class, $datos['sucursal'] ?? null, 'sucursal');
            $productoId = $this->idPorUuid(ProductoCrediticio::class, $datos['producto'] ?? null, 'producto');
            if ($regionId !== null && ($sucursalId !== null || $productoId !== null)) {
                throw new ErrorTesoreria('El ámbito región no se combina con sucursal o producto.', 'tesoreria.alcance_invalido');
            }

            $alcance = AlcanceCuentaDeposito::deducir($regionId, $sucursalId, $productoId);
            $clave = $alcance->clave($regionId, $sucursalId, $productoId);
            $ahora = CarbonImmutable::now();
            $desde = isset($datos['vigente_desde']) ? CarbonImmutable::parse((string) $datos['vigente_desde']) : $ahora;
            if ($desde->lessThan($ahora->subMinute())) {
                throw new ErrorTesoreria('La vigencia no puede iniciar en el pasado.', 'tesoreria.vigencia_pasada');
            }

            // Serializa cambios del mismo ámbito.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['tesoreria|cuenta_deposito|'.$cuenta->empresa_id.'|'.$clave]);

            /** @var CuentaDepositoCliente|null $abierta */
            $abierta = CuentaDepositoCliente::query()->where('clave_alcance', $clave)->whereNull('vigente_hasta')->lockForUpdate()->first();
            if ($abierta !== null && $abierta->vigente_desde->greaterThanOrEqualTo($desde)) {
                throw new ErrorTesoreria('Ya existe una versión que inicia en o después de esa fecha para este ámbito; ciérrela primero.', 'tesoreria.vigencia_traslapada', 409);
            }

            if ($abierta !== null) {
                $abierta->vigente_hasta = $desde;
                $abierta->cerrada_por = $usuarioId;
                $abierta->motivo_cierre = 'Reemplazada por nueva versión';
                $abierta->save();
            }

            $nueva = CuentaDepositoCliente::query()->create([
                'cuenta_bancaria_id' => $cuenta->id,
                'alcance' => $alcance,
                'region_id' => $regionId,
                'sucursal_id' => $sucursalId,
                'producto_id' => $productoId,
                'clave_alcance' => $clave,
                'vigente_desde' => $desde,
                'beneficiario' => $datos['beneficiario'] ?? $cuenta->titular,
                'instrucciones' => $datos['instrucciones'] ?? null,
                'convenio' => $datos['convenio'] ?? null,
                'creado_por' => $usuarioId,
            ]);

            if ($abierta !== null) {
                $abierta->reemplazada_por_id = $nueva->id;
                $abierta->save();
            }

            $this->auditoria->registrar('tesoreria.cuenta_deposito.configurada', $nueva, $abierta !== null ? ['configuracion_uuid' => $abierta->uuid, 'cuenta_bancaria_id' => $abierta->cuenta_bancaria_id] : null, [
                'alcance' => $alcance->value, 'clave_alcance' => $clave, 'cuenta_bancaria_uuid' => $cuenta->uuid, 'vigente_desde' => $desde->toIso8601String(),
            ]);
            $this->outbox->registrar('tesoreria.cuenta_deposito_cambiada', 'cuenta_deposito_cliente', $nueva->id, [
                'configuracion_uuid' => $nueva->uuid,
                'anterior_uuid' => $abierta?->uuid,
                'alcance' => $alcance->value,
                'clave_alcance' => $clave,
                'cuenta_bancaria_uuid' => $cuenta->uuid,
                'vigente_desde' => $desde->toIso8601String(),
            ]);

            return $nueva;
        });
    }

    public function cerrar(CuentaDepositoCliente $config, string $motivo, ?int $usuarioId = null, ?CarbonImmutable $en = null): CuentaDepositoCliente
    {
        return DB::transaction(function () use ($config, $motivo, $usuarioId, $en) {
            /** @var CuentaDepositoCliente $config */
            $config = CuentaDepositoCliente::query()->lockForUpdate()->findOrFail($config->id);
            if ($config->vigente_hasta !== null) {
                throw new ErrorTesoreria('La configuración ya está cerrada.', 'tesoreria.configuracion_cerrada', 409);
            }
            $hasta = $en ?? CarbonImmutable::now();
            if ($hasta->lessThan($config->vigente_desde)) {
                $hasta = $config->vigente_desde;
            }

            $config->vigente_hasta = $hasta;
            $config->cerrada_por = $usuarioId;
            $config->motivo_cierre = $motivo;
            $config->save();

            $this->auditoria->registrar('tesoreria.cuenta_deposito.cerrada', $config, null, ['motivo' => $motivo, 'vigente_hasta' => $hasta->toIso8601String()]);
            $this->outbox->registrar('tesoreria.cuenta_deposito_cambiada', 'cuenta_deposito_cliente', $config->id, [
                'configuracion_uuid' => null, 'anterior_uuid' => $config->uuid, 'alcance' => $config->alcance->value, 'clave_alcance' => $config->clave_alcance,
                'cuenta_bancaria_uuid' => null, 'vigente_desde' => $hasta->toIso8601String(),
            ]);

            return $config;
        });
    }

    /**
     * @param  class-string<Model>  $modelo
     */
    private function idPorUuid(string $modelo, ?string $uuid, string $nombre): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $id = $modelo::query()->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorTesoreria("La {$nombre} no existe en la empresa.", 'tesoreria.ambito_inexistente');
    }
}
