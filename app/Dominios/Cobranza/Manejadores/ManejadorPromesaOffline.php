<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Manejadores;

use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioPromesas;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Tipo "promesa_pago": promesa capturada en campo sin gestión asociada. Idempotente por uuid_cliente.
 * Reemplazo de una promesa pendiente ⇒ aplicada_con_observacion; monto/fecha inválidos, crédito inexistente
 * o sin permiso ⇒ en_revision (se conserva la operación para el supervisor).
 */
final class ManejadorPromesaOffline implements ManejadorOperacionOffline
{
    public function __construct(
        private readonly ServicioPromesas $promesas,
        private readonly Autorizador $autorizador,
    ) {}

    public function tipo(): string
    {
        return 'promesa_pago';
    }

    public function reglas(): array
    {
        return [
            'credito_uuid' => ['required', 'uuid'],
            'monto' => ['required', 'string'],
            'fecha_compromiso' => ['required', 'date_format:Y-m-d'],
            'canal' => ['nullable', Rule::in(['visita', 'llamada', 'whatsapp_manual', 'sms', 'correo', 'oficina', 'app'])],
            'comentario' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        $usuario = $operacion->usuario;
        if (! $this->autorizador->puede($usuario, Permisos::PROMESA_REGISTRAR)) {
            return ResultadoAplicacionOffline::enRevision('sin_permiso', 'El usuario no tiene permiso para registrar promesas.');
        }
        $c = $operacion->carga;
        /** @var Credito|null $credito */
        $credito = Credito::query()->where('uuid', $c['credito_uuid'])->first();
        if ($credito === null) {
            return ResultadoAplicacionOffline::enRevision('referencia_inexistente', 'Crédito inexistente.');
        }
        try {
            $datos = new DatosPromesa((string) $c['monto'], (string) $c['fecha_compromiso'], null, $c['comentario'] ?? null);
            [$promesa, $repetida, $obs] = $this->promesas->registrar($usuario, $credito, $datos, (string) ($c['canal'] ?? 'visita'), null, true, $operacion->uuid_cliente, $operacion->capturadoEnCorregido());
        } catch (InvalidArgumentException $e) {
            return ResultadoAplicacionOffline::enRevision('monto_invalido', $e->getMessage());
        } catch (ErrorCobranza $e) {
            return ResultadoAplicacionOffline::enRevision($e->codigo, $e->getMessage());
        }

        $ref = ['promesa_uuid' => $promesa->uuid];
        if ($repetida) {
            return ResultadoAplicacionOffline::conObservacion('promesa_ya_registrada', 'La promesa ya estaba registrada; se conserva la original.', $ref);
        }

        return $obs !== [] ? ResultadoAplicacionOffline::conObservacion($obs[0]['codigo'], $obs[0]['mensaje'], $ref) : ResultadoAplicacionOffline::aplicada($ref);
    }
}
