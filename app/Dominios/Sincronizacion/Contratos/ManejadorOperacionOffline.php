<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Contratos;

use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;

/**
 * Aplica una operación capturada offline de un tipo (pago, desembolso_efectivo, visita, promesa_pago, gestion,
 * evidencia, impresion_ticket…).
 *
 * Registro: el dominio dueño del efecto lo etiqueta en su proveedor de servicios:
 *   $this->app->tag([ManejadorPagoOffline::class], ManejadorOperacionOffline::ETIQUETA);
 * Sincronización ya incluye visita e impresion_ticket. Un tipo sin manejador queda en_revision (nunca se descarta).
 *
 * Contrato (ADR 0006):
 *  - La operación YA está persistida en operaciones_offline; el aplicador llama aplicar() dentro de una
 *    transacción con la fila de la operación bloqueada, con la empresa en contexto, y solo si sigue `recibida`
 *    (una sola aplicación exitosa por operación aunque llegue N veces).
 *  - Las reglas de NEGOCIO nunca rechazan: devolver aplicada_con_observacion o en_revision. Caja cerrada ⇒
 *    efectivo por aplicar/sesión de continuidad; crédito liquidado o monto mayor ⇒ saldo a favor; crédito
 *    reestructurado ⇒ versión vigente con observación.
 *  - Una excepción no se pierde: el aplicador revierte el efecto parcial (savepoint) y deja la operación
 *    en_revision con el error y alerta al supervisor.
 *  - Usar $operacion->uuid como llave de idempotencia de los registros que cree (p. ej. pagos.uuid_origen).
 *  - Orden: $operacion->agrupador / secuencia / capturado_en; predecesorasSinAplicar() indica si hay operaciones
 *    anteriores del mismo agrupador aún no aplicadas (el manejador decide si espera, aplica u observa).
 *  - Nada de llamadas a proveedores externos dentro de aplicar() (transacción con filas bloqueadas).
 */
interface ManejadorOperacionOffline
{
    public const ETIQUETA = 'sincronizacion.manejadores_operacion';

    /** Tipo de operación: [a-z][a-z0-9_]* (único entre manejadores). */
    public function tipo(): string;

    /**
     * Reglas de validación (Laravel) de la carga. Si la carga no cumple, la operación queda en_revision.
     *
     * @return array<string, mixed>
     */
    public function reglas(): array;

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline;
}
