<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Enums\EstadoPromesa;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Promesas de pago: registro (idempotente por uuid_cliente), cancelación y recordatorios.
 *
 *  - Una sola promesa PENDIENTE por crédito: una nueva reemplaza a la anterior (queda `cancelada` con motivo
 *    "reemplazada" y se informa como observación; nunca se rechaza una promesa capturada en campo).
 *  - fecha_registro = fecha de negocio de la captura (inicio de la ventana de pagos que cuentan).
 *  - La evaluación (cumplida/parcial/incumplida) la hace EvaluadorCumplimiento.
 */
final class ServicioPromesas
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ConfiguracionCobranza $config,
        private readonly FechaNegocio $fechas,
    ) {}

    /**
     * Registra la promesa. Debe ejecutarse con el crédito bloqueado (FOR UPDATE) o abre su propia transacción
     * y lo bloquea.
     *
     * @return array{0: PromesaPago, 1: bool, 2: list<array{codigo: string, mensaje: string}>} [promesa, repetida, observaciones]
     */
    public function registrar(User $usuario, Credito $credito, DatosPromesa $d, string $canal, ?int $gestionId = null, bool $offline = false, ?string $uuidCliente = null, ?CarbonImmutable $capturadoEn = null): array
    {
        if ($uuidCliente !== null) {
            /** @var PromesaPago|null $existente */
            $existente = PromesaPago::query()->where('uuid_cliente', $uuidCliente)->first();
            if ($existente !== null) {
                return [$existente, true, []];
            }
        }

        $zona = (string) (DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('zona_horaria') ?: config('app.timezone'));
        $fechaRegistro = $capturadoEn !== null ? FechaNegocio::de($capturadoEn->setTimezone($zona)->toDateString()) : $this->fechas->hoy();
        $compromiso = FechaNegocio::de($d->fechaCompromiso);
        if ($compromiso->lessThan($fechaRegistro)) {
            throw new ErrorCobranza('fecha_compromiso_invalida', 'La fecha de compromiso no puede ser anterior a la fecha en que se pactó la promesa.', ['fecha_compromiso' => ['Debe ser igual o posterior a '.$fechaRegistro->toDateString().'.']]);
        }

        return DB::transaction(function () use ($usuario, $credito, $d, $canal, $gestionId, $offline, $uuidCliente, $fechaRegistro, $compromiso): array {
            DB::table('creditos')->where('id', $credito->id)->lockForUpdate()->value('id');
            $observaciones = [];

            /** @var PromesaPago|null $anterior */
            $anterior = PromesaPago::query()->where('credito_id', $credito->id)->where('estado', EstadoPromesa::Pendiente->value)->lockForUpdate()->first();

            $promesa = new PromesaPago;
            $promesa->forceFill([
                'credito_id' => $credito->id,
                'persona_id' => $credito->persona_id,
                'gestion_id' => $gestionId,
                'cuota_id' => $d->cuotaId,
                'sucursal_id' => $credito->sucursal_id,
                'monto' => $d->monto,
                'fecha_registro' => $fechaRegistro->toDateString(),
                'fecha_compromiso' => $compromiso->toDateString(),
                'dias_tolerancia' => $this->config->entero('cobranza.promesas.dias_tolerancia'),
                'estado' => EstadoPromesa::Pendiente,
                'monto_pagado' => '0.00',
                'canal' => $canal,
                'comentario' => $d->comentario !== null ? mb_substr($d->comentario, 0, 1000) : null,
                'registrada_por' => $usuario->id,
                'offline' => $offline,
                'uuid_cliente' => $uuidCliente,
            ]);

            if ($anterior !== null) {
                $promesa->setAttribute('uuid', (string) Str::uuid7());
                $anterior->forceFill(['estado' => EstadoPromesa::Cancelada, 'cancelada_por' => $usuario->id, 'motivo_cancelacion' => 'Reemplazada por la promesa '.$promesa->uuid])->save();
                self::historial($anterior, EstadoPromesa::Pendiente, EstadoPromesa::Cancelada, $usuario->id, 'Reemplazada por una promesa nueva');
                $observaciones[] = ['codigo' => 'promesa_reemplazada', 'mensaje' => 'Había una promesa pendiente; quedó cancelada y la reemplaza la nueva.'];
            }

            $promesa->save();
            self::historial($promesa, null, EstadoPromesa::Pendiente, $usuario->id, 'Registro');
            $this->auditoria->registrar('cobranza.promesa.registrada', $promesa, null, [
                'monto' => (string) $promesa->monto, 'fecha_compromiso' => $promesa->fecha_compromiso->toDateString(), 'offline' => $offline,
            ], ['credito_uuid' => $credito->uuid, 'reemplaza' => $anterior?->uuid]);
            $this->outbox->registrar('cobranza.promesa_registrada', 'promesa_pago', $promesa->id, [
                'version' => 1, 'promesa_uuid' => $promesa->uuid, 'credito_uuid' => $credito->uuid, 'monto' => (string) $promesa->monto,
                'fecha_compromiso' => $promesa->fecha_compromiso->toDateString(), 'registrada_por_uuid' => $usuario->uuid, 'offline' => $offline,
            ]);

            return [$promesa, false, $observaciones];
        });
    }

    public function cancelar(PromesaPago $promesa, User $usuario, string $motivo): PromesaPago
    {
        return DB::transaction(function () use ($promesa, $usuario, $motivo): PromesaPago {
            /** @var PromesaPago $p */
            $p = PromesaPago::query()->whereKey($promesa->id)->lockForUpdate()->firstOrFail();
            if ($p->estado !== EstadoPromesa::Pendiente) {
                throw ErrorCobranza::estadoInvalido('La promesa', $p->estado->value, 'cancelación');
            }
            $p->forceFill(['estado' => EstadoPromesa::Cancelada, 'cancelada_por' => $usuario->id, 'motivo_cancelacion' => mb_substr($motivo, 0, 500)])->save();
            self::historial($p, EstadoPromesa::Pendiente, EstadoPromesa::Cancelada, $usuario->id, $motivo);
            $this->auditoria->registrar('cobranza.promesa.cancelada', $p, ['estado' => 'pendiente'], ['estado' => 'cancelada'], ['motivo' => $motivo]);
            $this->outbox->registrar('cobranza.promesa_cancelada', 'promesa_pago', $p->id, ['version' => 1, 'promesa_uuid' => $p->uuid, 'motivo' => $motivo]);

            return $p;
        });
    }

    /**
     * Recordatorio al cliente de las promesas que vencen en `cobranza.promesas.dias_recordatorio` días (0 = hoy).
     * Una sola vez por promesa (recordatorio_enviado_en); la entrega la hace Comunicaciones vía outbox.
     */
    public function programarRecordatorios(?CarbonImmutable $hoy = null): int
    {
        $hoy ??= $this->fechas->hoy();
        $objetivo = $hoy->addDays($this->config->entero('cobranza.promesas.dias_recordatorio'));
        $total = 0;
        $ids = PromesaPago::query()->where('estado', EstadoPromesa::Pendiente->value)->whereNull('recordatorio_enviado_en')
            ->whereBetween('fecha_compromiso', [$hoy->toDateString(), $objetivo->toDateString()])->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$total): void {
                /** @var PromesaPago|null $p */
                $p = PromesaPago::query()->whereKey($id)->whereNull('recordatorio_enviado_en')->lockForUpdate()->first();
                if ($p === null || $p->estado !== EstadoPromesa::Pendiente) {
                    return;
                }
                $p->forceFill(['recordatorio_enviado_en' => Carbon::now()])->save();
                $this->outbox->registrar('cobranza.recordatorio_promesa', 'promesa_pago', $p->id, [
                    'version' => 1, 'promesa_uuid' => $p->uuid, 'persona_id' => $p->persona_id,
                    'credito_uuid' => (string) DB::table('creditos')->where('id', $p->credito_id)->value('uuid'),
                    'monto' => (string) $p->monto, 'fecha_compromiso' => $p->fecha_compromiso->toDateString(),
                ]);
                $total++;
            });
        }

        return $total;
    }

    public static function historial(PromesaPago $p, ?EstadoPromesa $anterior, EstadoPromesa $nuevo, ?int $usuarioId, ?string $motivo): void
    {
        DB::table('historial_promesas_pago')->insert([
            'empresa_id' => $p->empresa_id,
            'promesa_id' => $p->id,
            'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $nuevo->value,
            'monto_pagado' => (string) $p->monto_pagado,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'usuario_id' => $usuarioId,
            'created_at' => Carbon::now(),
        ]);
    }
}
