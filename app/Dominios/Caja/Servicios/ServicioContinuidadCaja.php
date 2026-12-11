<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\ModalidadCaja;
use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\AsignacionCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\HistorialSesionCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Operación continua (ADR 0006): un cobro (ingreso_pago) o desembolso en campo (desembolso_efectivo)
 * NUNCA se rechaza por el estado de la caja. Si el operador no tiene sesión abierta (caja cerrada,
 * en corte, pendiente de entrega o de otra fecha operativa) el movimiento entra a una SESIÓN DE
 * CONTINUIDAD de su caja: sesión real (`es_continuidad = true`, sin número de ciclo, ligada a la
 * sesión normal pendiente) que se cuenta, se entrega a la coordinadora y se cierra con el mismo
 * flujo que cualquier sesión. Si el usuario no tiene caja, se le crea una CAJA PROVISIONAL marcada
 * para revisión del supervisor. Cada registro en continuidad emite `caja.cobro_en_continuidad`.
 *
 * Orden de candados: sesión (si la hay) → caja. Igual que el cierre.
 */
final class ServicioContinuidadCaja
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ServicioAsignacionesCaja $asignaciones,
    ) {}

    /**
     * Sesión donde registrar HOY un cobro/desembolso del usuario: su sesión normal abierta del día o,
     * si no la hay, la de continuidad de su caja (creándola, y creando una caja provisional si el
     * usuario no tiene caja). Requiere caja.efectivo.operar (rechazo de SEGURIDAD, no operativo).
     */
    public function sesionParaOperar(User $usuario, ?string $cajaUuid = null, ?int $sucursalId = null): SesionCaja
    {
        ServicioCaja::exigirTransaccion();

        $caja = $cajaUuid !== null
            ? (Caja::query()->where('uuid', $cajaUuid)->first() ?? throw new ErrorCaja('caja_no_encontrada', 'Caja no encontrada.', null, 404))
            : ($this->asignaciones->cajaOperativaDe($usuario) ?? $this->cajaProvisional($usuario, $sucursalId));
        $this->autorizador->verificar($usuario, Permisos::EFECTIVO_OPERAR, $caja->ambito());

        $normal = SesionCaja::query()->where('caja_id', $caja->id)->where('usuario_id', $usuario->id)
            ->where('es_continuidad', false)->where('estado', EstadoSesionCaja::Abierta->value)->first();
        if ($normal !== null && ! self::vencida($normal, $caja)) {
            return $normal;
        }

        $vigente = $caja->sesion_vigente_id !== null ? SesionCaja::query()->find($caja->sesion_vigente_id) : null;

        return $this->sesionDeContinuidad($caja, $usuario, $vigente, $vigente === null ? 'caja_sin_sesion' : 'sesion_'.$vigente->estado->value);
    }

    /**
     * Sesión de continuidad ABIERTA de la caja para el usuario (una abierta por caja; índice único).
     * Con la sesión de origen ya bloqueada por el llamador si existe.
     */
    public function sesionDeContinuidad(Caja $caja, User $usuario, ?SesionCaja $origen, string $motivo): SesionCaja
    {
        ServicioCaja::exigirTransaccion();
        $caja = Caja::query()->whereKey($caja->id)->lockForUpdate()->firstOrFail();

        $abierta = SesionCaja::query()->where('caja_id', $caja->id)->where('es_continuidad', true)
            ->where('estado', EstadoSesionCaja::Abierta->value)->lockForUpdate()->first();
        if ($abierta !== null && ! self::vencida($abierta, $caja)) {
            return $abierta;
        }
        if ($abierta !== null) {
            // Continuidad de un día anterior aún abierta: se conserva (alerta) y se usa igualmente;
            // nada se rechaza por fecha operativa.
            return $abierta;
        }

        $sesion = SesionCaja::query()->create([
            'caja_id' => $caja->id,
            'numero_ciclo' => null,
            'es_continuidad' => true,
            'sesion_origen_id' => $origen !== null && ! $origen->es_continuidad ? $origen->id : null,
            'folio' => $this->folios->siguiente('sesion_caja', 'caja-'.$caja->id, $caja->codigo.'-C', 6),
            'usuario_id' => $usuario->id,
            'estado' => EstadoSesionCaja::Abierta,
            'exclusiva_usuario' => false,
            'fecha_operativa' => ServicioSesionesCaja::fechaOperativa($caja),
            'moneda' => $caja->moneda,
            'fondo_esperado' => '0.00',
            'fondo_contado' => '0.00',
            'abierta_en' => Carbon::now(),
            'observaciones' => 'Sesión de continuidad ('.$motivo.')',
        ]);
        HistorialSesionCaja::query()->create([
            'sesion_id' => $sesion->id,
            'estado_anterior' => null,
            'estado_nuevo' => EstadoSesionCaja::Abierta,
            'usuario_id' => $usuario->id,
            'motivo' => 'Continuidad: '.$motivo,
            'ocurrido_en' => Carbon::now(),
        ]);
        $this->auditoria->registrar('caja.sesion.continuidad', $sesion, null, [
            'caja' => $caja->codigo, 'origen' => $origen?->uuid, 'motivo' => $motivo,
        ]);
        $this->outbox->registrar('caja.sesion_continuidad_abierta', 'sesion_caja', $sesion->id, [
            'sesion' => $sesion->uuid, 'caja' => $caja->uuid, 'origen' => $origen?->uuid, 'motivo' => $motivo,
            'destinatarios' => $this->destinatarios($caja, $usuario),
        ]);

        return $sesion;
    }

    /**
     * Caja provisional del usuario sin caja asignada que cobra/desembolsa: se crea una sola vez
     * (marcada es_provisional, encargado el propio usuario) y se alerta al supervisor para que la
     * regularice (asignar caja definitiva y entregar el efectivo).
     */
    public function cajaProvisional(User $usuario, ?int $sucursalId = null): Caja
    {
        ServicioCaja::exigirTransaccion();

        $existente = AsignacionCaja::query()->where('usuario_id', $usuario->id)->whereNull('vigente_hasta')
            ->whereIn('caja_id', Caja::query()->where('es_provisional', true)->where('estado', EstadoCaja::Activa->value)->select('id'))->first();
        if ($existente !== null) {
            return Caja::query()->findOrFail($existente->caja_id);
        }

        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        $sucursalId ??= self::sucursalDe($usuario, $empresaId);
        if ($sucursalId === null) {
            throw new ErrorCaja('sin_sucursal', 'El usuario no tiene sucursal asignada para crear su caja provisional.', null, 409);
        }
        $this->autorizador->verificar($usuario, Permisos::EFECTIVO_OPERAR, new AmbitoOperacion($empresaId, sucursalId: $sucursalId));

        $caja = Caja::query()->create([
            'codigo' => 'PROV-'.strtoupper(substr(str_replace('-', '', $usuario->uuid), -10)),
            'nombre' => 'Caja provisional de '.mb_substr((string) $usuario->name, 0, 100),
            'tipo' => TipoCaja::Gestor,
            'modalidad' => ModalidadCaja::Movil,
            'estado' => EstadoCaja::Activa,
            'sucursal_id' => $sucursalId,
            'moneda' => 'MXN',
            'fondo_fijo' => '0.00',
            'tolerancia_diferencia' => '0.00',
            'permite_pagos' => true,
            'permite_desembolsos' => true,
            'cuenta_contable_efectivo' => '1.1.01',
            'es_provisional' => true,
        ]);
        AsignacionCaja::query()->create([
            'caja_id' => $caja->id,
            'usuario_id' => $usuario->id,
            'rol' => RolAsignacionCaja::Encargado,
            'vigente_desde' => Carbon::now(),
            'asignado_por' => $usuario->id,
            'motivo' => 'Caja provisional automática (ADR 0006)',
        ]);
        $this->auditoria->registrar('caja.caja.provisional', $caja, null, ['codigo' => $caja->codigo, 'usuario' => $usuario->uuid]);
        $this->outbox->registrar('caja.caja_provisional_creada', 'caja', $caja->id, [
            'caja' => $caja->uuid, 'usuario' => $usuario->uuid, 'destinatarios' => $this->destinatarios($caja, $usuario),
        ]);

        return $caja;
    }

    /**
     * Destinatarios de alertas de supervisión de una caja: supervisores y gerentes con ámbito en
     * su sucursal (o en toda la empresa) y su encargado, sin el propio operador.
     *
     * @return list<string> uuids de usuario
     */
    public function destinatarios(Caja $caja, ?User $excepto = null): array
    {
        $ids = DB::table('model_has_roles as mr')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->join('asignaciones_organizacionales as ao', fn ($j) => $j->on('ao.usuario_id', '=', 'mr.model_id')->on('ao.empresa_id', '=', 'mr.empresa_id'))
            ->where('mr.empresa_id', $caja->empresa_id)->where('mr.model_type', (new User)->getMorphClass())
            ->whereIn('r.name', ['supervisor', 'gerente_sucursal'])
            ->where('ao.activa', true)->whereNull('ao.revocada_en')
            ->where(fn ($q) => $q->where('ao.nivel', 'empresa')->orWhere('ao.sucursal_id', $caja->sucursal_id))
            ->pluck('mr.model_id')->map(fn ($id) => (int) $id)->all();
        $encargado = $this->asignaciones->encargadoVigente($caja)?->usuario_id;
        if ($encargado !== null) {
            $ids[] = $encargado;
        }
        $ids = array_values(array_unique(array_filter($ids, fn (int $id) => $id !== $excepto?->id)));

        return array_values(User::query()->whereIn('id', $ids)->pluck('uuid')->all());
    }

    public static function vencida(SesionCaja $sesion, Caja $caja): bool
    {
        return $caja->requiere_ciclo_diario
            && $sesion->fecha_operativa->toDateString() < ServicioSesionesCaja::fechaOperativa($caja)->toDateString();
    }

    private static function sucursalDe(User $usuario, int $empresaId): ?int
    {
        $id = DB::table('asignaciones_organizacionales')->where('empresa_id', $empresaId)->where('usuario_id', $usuario->id)
            ->where('activa', true)->whereNull('revocada_en')->whereNotNull('sucursal_id')->orderBy('id')->value('sucursal_id');

        return $id !== null ? (int) $id : null;
    }
}
