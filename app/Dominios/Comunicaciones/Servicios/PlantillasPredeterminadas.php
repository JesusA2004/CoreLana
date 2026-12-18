<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;

/**
 * Plantillas de sistema usadas cuando la empresa no definió la suya (misma clave).
 * Solo usan marcadores de CatalogoMarcadores (lo verifica una prueba).
 */
final class PlantillasPredeterminadas
{
    public const BIENVENIDA = 'bienvenida_app';

    public const RECIBO_PAGO = 'recibo_pago';

    public const ALERTA_RUTA_GESTOR = 'alerta_fuera_de_ruta_gestor';

    public const ALERTA_RUTA_RESPONSABLE = 'alerta_fuera_de_ruta_responsable';

    public const ALERTA_CERRADA = 'alerta_ruta_cerrada';

    public const RECORDATORIO_PAGO = 'recordatorio_pago';

    // Avisos operativos a la app del GESTOR (NotificarOperacionGestor).
    public const RUTA_ASIGNADA = 'gestor_ruta_asignada';

    public const COBERTURA_ASIGNADA = 'gestor_cobertura_asignada';

    public const CARTERA_TRASPASADA = 'gestor_cartera_traspasada';

    public const PROMESA_VENCE_HOY = 'gestor_promesa_vence_hoy';

    public const REVISION_RESUELTA = 'gestor_revision_resuelta';

    public const ENTREGA_CAJA_PENDIENTE = 'gestor_entrega_caja_pendiente';

    /**
     * @return array<string, array{categoria: CategoriaNotificacion, canales: array<string, array{asunto: string|null, cuerpo: string}>}>
     */
    public static function todas(): array
    {
        return [
            self::BIENVENIDA => [
                'categoria' => CategoriaNotificacion::Cuenta,
                'canales' => [
                    'push' => ['asunto' => 'Bienvenido a {{empresa.nombre}}', 'cuerpo' => 'Hola {{cliente.nombre}}, ya puedes consultar tu crédito desde la app.'],
                    'in_app' => ['asunto' => 'Bienvenido a {{empresa.nombre}}', 'cuerpo' => 'Hola {{cliente.nombre}}, desde aquí puedes consultar tu estado de cuenta, tu calendario de pagos y tus recibos.'],
                    'email' => ['asunto' => 'Bienvenido a {{empresa.nombre}}', 'cuerpo' => "Hola {{cliente.nombre}}:\n\nTu registro en la app de {{empresa.nombre}} quedó completo. Desde la app puedes consultar tu estado de cuenta, tu calendario de pagos, tus recibos y la cuenta de depósito vigente.\n\nSi no realizaste este registro, comunícate de inmediato con tu sucursal."],
                ],
            ],
            self::RECIBO_PAGO => [
                'categoria' => CategoriaNotificacion::Transaccional,
                'canales' => [
                    'push' => ['asunto' => 'Pago recibido', 'cuerpo' => 'Recibimos tu pago de {{pago.monto}} al crédito {{credito.folio}}.'],
                    'in_app' => ['asunto' => 'Pago recibido', 'cuerpo' => 'Recibimos tu pago de {{pago.monto}} del {{pago.fecha}} al crédito {{credito.folio}}. Recibo: {{pago.folio_recibo}}.'],
                    'email' => ['asunto' => 'Recibimos tu pago — {{empresa.nombre}}', 'cuerpo' => "Hola {{cliente.nombre}}:\n\nConfirmamos la recepción de tu pago de {{pago.monto}} el {{pago.fecha}}, aplicado al crédito {{credito.folio}}.\n\nFolio de recibo: {{pago.folio_recibo}}\n\nPuedes descargar tu recibo desde la app. Gracias por tu pago puntual."],
                ],
            ],
            self::ALERTA_RUTA_GESTOR => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Estás fuera de tu ruta', 'cuerpo' => 'Se detectó que saliste de tu ruta o geocerca asignada ({{alerta.hora}}). Tu responsable fue notificado.'],
                    'in_app' => ['asunto' => 'Estás fuera de tu ruta', 'cuerpo' => '{{alerta.descripcion}} — {{alerta.hora}}. Tu responsable fue notificado.'],
                ],
            ],
            self::ALERTA_RUTA_RESPONSABLE => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Gestor fuera de ruta', 'cuerpo' => '{{alerta.gestor}} salió de su ruta o geocerca asignada ({{alerta.hora}}).'],
                    'in_app' => ['asunto' => 'Gestor fuera de ruta', 'cuerpo' => '{{alerta.gestor}}: {{alerta.descripcion}} — {{alerta.hora}}.'],
                ],
            ],
            self::ALERTA_CERRADA => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Alerta de ruta cerrada', 'cuerpo' => 'La alerta de ruta de {{alerta.gestor}} fue cerrada.'],
                    'in_app' => ['asunto' => 'Alerta de ruta cerrada', 'cuerpo' => 'La alerta de ruta de {{alerta.gestor}} fue cerrada ({{alerta.hora}}).'],
                ],
            ],
            self::RECORDATORIO_PAGO => [
                'categoria' => CategoriaNotificacion::RecordatorioPago,
                'canales' => [
                    'push' => ['asunto' => 'Recordatorio de pago', 'cuerpo' => 'Tu cuota de {{cuota.monto}} del crédito {{credito.folio}} vence el {{cuota.fecha}}.'],
                    'in_app' => ['asunto' => 'Recordatorio de pago', 'cuerpo' => 'Tu cuota {{cuota.numero}} de {{cuota.monto}} del crédito {{credito.folio}} vence el {{cuota.fecha}}. Referencia: {{referencia_pago}}.'],
                    'sms' => ['asunto' => null, 'cuerpo' => '{{empresa.nombre}}: tu cuota de {{cuota.monto}} vence el {{cuota.fecha}}. Ref {{referencia_pago}}.'],
                    'email' => ['asunto' => 'Recordatorio de pago — crédito {{credito.folio}}', 'cuerpo' => "Hola {{cliente.nombre}}:\n\nTe recordamos que tu cuota {{cuota.numero}} por {{cuota.monto}} del crédito {{credito.folio}} vence el {{cuota.fecha}}.\n\nPuedes depositar en {{cuenta_deposito.banco}}, CLABE {{cuenta_deposito.clabe_enmascarada}}, con la referencia {{referencia_pago}}.\n\nSi ya realizaste tu pago, por favor ignora este mensaje."],
                ],
            ],
            self::RUTA_ASIGNADA => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Nueva ruta asignada', 'cuerpo' => 'Te asignaron la ruta {{ruta.clave}} como {{ruta.rol}}. Descarga tu ruta antes de salir.'],
                    'in_app' => ['asunto' => 'Nueva ruta asignada', 'cuerpo' => 'Te asignaron la ruta {{ruta.clave}} como {{ruta.rol}}. Sincroniza la app para descargar su cartera.'],
                ],
            ],
            self::COBERTURA_ASIGNADA => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Cobertura de ruta autorizada', 'cuerpo' => 'Cubrirás la ruta {{ruta.clave}} desde {{cobertura.desde}}.'],
                    'in_app' => ['asunto' => 'Cobertura de ruta autorizada', 'cuerpo' => 'Cubrirás la ruta {{ruta.clave}} del {{cobertura.desde}} al {{cobertura.hasta}}. Lo que cobres entra a tu caja.'],
                ],
            ],
            self::CARTERA_TRASPASADA => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Cartera traspasada', 'cuerpo' => 'Se agregaron {{cartera.creditos}} créditos a tu cartera. Sincroniza la app.'],
                    'in_app' => ['asunto' => 'Cartera traspasada', 'cuerpo' => 'Se agregaron {{cartera.creditos}} créditos a tu cartera (traspaso {{cartera.folio}}). Sincroniza la app para verlos.'],
                ],
            ],
            self::PROMESA_VENCE_HOY => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Promesa de pago vence hoy', 'cuerpo' => 'Hoy vence una promesa de {{promesa.monto}} del crédito {{credito.folio}}.'],
                    'in_app' => ['asunto' => 'Promesa de pago vence hoy', 'cuerpo' => 'La promesa de pago de {{promesa.monto}} del crédito {{credito.folio}} vence hoy ({{promesa.fecha}}).'],
                ],
            ],
            self::REVISION_RESUELTA => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Operación revisada', 'cuerpo' => 'Tu supervisor resolvió la revisión de una operación de {{revision.tipo}}.'],
                    'in_app' => ['asunto' => 'Operación revisada', 'cuerpo' => 'Tu supervisor resolvió la revisión de una operación de {{revision.tipo}} capturada en campo. Consulta el detalle.'],
                ],
            ],
            self::ENTREGA_CAJA_PENDIENTE => [
                'categoria' => CategoriaNotificacion::AlertaOperativa,
                'canales' => [
                    'push' => ['asunto' => 'Entrega de efectivo pendiente', 'cuerpo' => 'Una entrega de {{caja.monto}} lleva {{caja.minutos}} min sin recibirse.'],
                    'in_app' => ['asunto' => 'Entrega de efectivo pendiente', 'cuerpo' => 'La entrega de efectivo de {{caja.monto}} lleva {{caja.minutos}} minutos sin recibirse. Confirma la recepción con tu coordinadora.'],
                ],
            ],
        ];
    }

    /**
     * @return array{categoria: CategoriaNotificacion, asunto: string|null, cuerpo: string}|null
     */
    public static function para(string $clave, CanalNotificacion $canal): ?array
    {
        $def = self::todas()[$clave] ?? null;
        if ($def === null) {
            return null;
        }

        $contenido = $def['canales'][$canal->value] ?? null;
        if ($contenido === null) {
            foreach (['in_app', 'push', 'email', 'sms'] as $alterno) {
                if (isset($def['canales'][$alterno])) {
                    $contenido = $def['canales'][$alterno];
                    break;
                }
            }
        }

        return $contenido === null ? null : ['categoria' => $def['categoria']] + $contenido;
    }
}
