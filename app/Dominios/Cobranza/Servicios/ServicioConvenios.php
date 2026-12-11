<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\EstadoConvenio;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Modelos\ConvenioPago;
use App\Dominios\Cobranza\Modelos\PagoConvenio;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\OpcionesPdf;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\Exception\MathException;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use InvalidArgumentException;

/**
 * Convenios de pago ligeros: calendario acordado SIN modificar el crédito (la reestructura formal es del
 * dominio Reestructuras; aquí solo se liga si se escala).
 *
 *   crear (pendiente_autorizacion) → autorizar (Autorizador::verificarAprobacion: permiso + ámbito + límite
 *   por monto + nadie autoriza lo propio) → vigente + PDF firmable (Núcleo Documentos, plantilla de marca)
 *   → cumplido | roto (EvaluadorCumplimiento). cancelar / escalar desde pendiente o vigente.
 */
final class ServicioConvenios
{
    public const VISTA_PDF = 'cobranza::convenio';

    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly Autorizador $autorizador,
        private readonly AlmacenDocumentos $documentos,
        private readonly ConfiguracionCobranza $config,
        private readonly FechaNegocio $fechas,
    ) {}

    /**
     * @param  list<array{fecha: string, monto: string}>  $calendario
     */
    public function crear(User $usuario, Credito $credito, array $calendario, string $motivo): ConvenioPago
    {
        if (! in_array($credito->estado, [EstadoCredito::Vigente, EstadoCredito::Vencido], true)) {
            throw new ErrorCobranza('credito_no_activo', 'Solo se convienen pagos de créditos vigentes o vencidos.', ['estado' => $credito->estado->value], 409);
        }
        if ($calendario === []) {
            throw new ErrorCobranza('calendario_vacio', 'El convenio requiere al menos un pago.');
        }
        $hoy = $this->fechas->hoy();
        $pagos = [];
        $total = Decimal::cero();
        $anterior = null;
        foreach ($calendario as $i => $p) {
            try {
                $monto = Decimal::desdeEntrada($p['monto'])->toScale(2, RoundingMode::Unnecessary);
            } catch (RoundingNecessaryException) {
                throw new InvalidArgumentException('Los montos admiten como máximo 2 decimales.');
            } catch (MathException) {
                throw new InvalidArgumentException('Monto inválido.');
            }
            $fecha = FechaNegocio::de($p['fecha']);
            if (! $monto->isPositive() || $fecha->lessThan($hoy) || ($anterior !== null && ! $fecha->greaterThan($anterior))) {
                throw new ErrorCobranza('calendario_invalido', 'Cada pago debe tener monto positivo y fechas crecientes desde hoy.', ['calendario.'.$i => ['Pago inválido.']]);
            }
            $anterior = $fecha;
            $total = $total->plus($monto);
            $pagos[] = ['numero' => $i + 1, 'fecha' => $fecha->toDateString(), 'monto' => (string) $monto];
        }

        return DB::transaction(function () use ($usuario, $credito, $pagos, $total, $motivo, $hoy): ConvenioPago {
            DB::table('creditos')->where('id', $credito->id)->lockForUpdate()->value('id');
            if (ConvenioPago::query()->where('credito_id', $credito->id)->whereIn('estado', [EstadoConvenio::PendienteAutorizacion->value, EstadoConvenio::Vigente->value])->exists()) {
                throw new ErrorCobranza('convenio_existente', 'El crédito ya tiene un convenio pendiente o vigente.', null, 409);
            }
            $c = new ConvenioPago;
            $c->forceFill([
                'folio' => $this->folios->siguiente('convenio_pago', '', 'CNV-', 6),
                'credito_id' => $credito->id,
                'persona_id' => $credito->persona_id,
                'sucursal_id' => $credito->sucursal_id,
                'monto_total' => $total,
                'numero_pagos' => count($pagos),
                'fecha_inicio' => $hoy->toDateString(),
                'dias_tolerancia' => $this->config->entero('cobranza.convenios.dias_tolerancia'),
                'estado' => EstadoConvenio::PendienteAutorizacion,
                'motivo' => mb_substr($motivo, 0, 1000),
                'creado_por' => $usuario->id,
            ])->save();
            foreach ($pagos as $p) {
                $pc = new PagoConvenio;
                $pc->forceFill($p + ['convenio_id' => $c->id, 'estado' => 'pendiente', 'monto_cubierto' => '0.00'])->save();
            }
            self::historial($c, null, EstadoConvenio::PendienteAutorizacion, $usuario->id, 'Creación');
            $this->auditoria->registrar('cobranza.convenio.creado', $c, null, ['monto_total' => (string) $total, 'pagos' => $pagos], ['credito_uuid' => $credito->uuid]);
            $this->outbox->registrar('cobranza.convenio_creado', 'convenio_pago', $c->id, [
                'version' => 1, 'convenio_uuid' => $c->uuid, 'folio' => $c->folio, 'credito_uuid' => $credito->uuid, 'monto_total' => (string) $total,
            ]);

            return $c;
        });
    }

    public function autorizar(ConvenioPago $convenio, User $autorizador): ConvenioPago
    {
        $this->autorizador->verificarAprobacion($autorizador, $convenio->creado_por, Permisos::CONVENIO_AUTORIZAR, $convenio->ambito(), $convenio->monto_total);

        return DB::transaction(function () use ($convenio, $autorizador): ConvenioPago {
            $c = $this->bloquear($convenio);
            $this->transicion($c, EstadoConvenio::Vigente);
            $c->forceFill(['estado' => EstadoConvenio::Vigente, 'autorizado_por' => $autorizador->id, 'autorizado_en' => Carbon::now()])->save();
            self::historial($c, EstadoConvenio::PendienteAutorizacion, EstadoConvenio::Vigente, $autorizador->id, 'Autorización');
            $documento = $this->generarPdf($c, $autorizador->id);
            $c->forceFill(['documento_uuid' => $documento->uuid])->save();
            $this->auditoria->registrar('cobranza.convenio.autorizado', $c, ['estado' => 'pendiente_autorizacion'], ['estado' => 'vigente', 'documento_uuid' => $documento->uuid]);
            $this->outbox->registrar('cobranza.convenio_autorizado', 'convenio_pago', $c->id, [
                'version' => 1, 'convenio_uuid' => $c->uuid, 'folio' => $c->folio, 'autorizado_por_uuid' => $autorizador->uuid, 'documento_uuid' => $documento->uuid,
            ]);

            return $c;
        });
    }

    public function cancelar(ConvenioPago $convenio, User $usuario, string $motivo): ConvenioPago
    {
        return DB::transaction(function () use ($convenio, $usuario, $motivo): ConvenioPago {
            $c = $this->bloquear($convenio);
            $anterior = $c->estado;
            $this->transicion($c, EstadoConvenio::Cancelado);
            $c->forceFill(['estado' => EstadoConvenio::Cancelado, 'cancelado_por' => $usuario->id, 'cancelado_en' => Carbon::now(), 'motivo_cancelacion' => mb_substr($motivo, 0, 500)])->save();
            self::historial($c, $anterior, EstadoConvenio::Cancelado, $usuario->id, $motivo);
            $this->auditoria->registrar('cobranza.convenio.cancelado', $c, ['estado' => $anterior->value], ['estado' => 'cancelado'], ['motivo' => $motivo]);
            $this->outbox->registrar('cobranza.convenio_cancelado', 'convenio_pago', $c->id, ['version' => 1, 'convenio_uuid' => $c->uuid, 'motivo' => $motivo]);

            return $c;
        });
    }

    /** Escalamiento a reestructura formal: liga la solicitud del dominio Reestructuras (uuid). */
    public function escalar(ConvenioPago $convenio, User $usuario, string $solicitudReestructuraUuid, string $motivo): ConvenioPago
    {
        return DB::transaction(function () use ($convenio, $usuario, $solicitudReestructuraUuid, $motivo): ConvenioPago {
            $c = $this->bloquear($convenio);
            $anterior = $c->estado;
            $this->transicion($c, EstadoConvenio::Escalado);
            $c->forceFill(['estado' => EstadoConvenio::Escalado, 'solicitud_reestructura_uuid' => $solicitudReestructuraUuid, 'escalado_en' => Carbon::now()])->save();
            self::historial($c, $anterior, EstadoConvenio::Escalado, $usuario->id, $motivo);
            $this->auditoria->registrar('cobranza.convenio.escalado', $c, ['estado' => $anterior->value], ['estado' => 'escalado', 'solicitud_reestructura_uuid' => $solicitudReestructuraUuid]);
            $this->outbox->registrar('cobranza.convenio_escalado', 'convenio_pago', $c->id, [
                'version' => 1, 'convenio_uuid' => $c->uuid, 'solicitud_reestructura_uuid' => $solicitudReestructuraUuid, 'motivo' => $motivo,
            ]);

            return $c;
        });
    }

    /**
     * PDF del convenio (plantilla Blade de marca vía Núcleo Documentos). Idempotente: si ya existe el
     * documento registrado se devuelve el mismo.
     */
    public function generarPdf(ConvenioPago $c, ?int $usuarioId): DocumentoGenerado
    {
        if ($c->documento_uuid !== null) {
            /** @var DocumentoGenerado|null $existente */
            $existente = DocumentoGenerado::query()->where('uuid', $c->documento_uuid)->first();
            if ($existente !== null) {
                return $existente;
            }
        }
        if (! View::exists(self::VISTA_PDF)) {
            View::addNamespace('cobranza', app_path('Dominios/Cobranza/Vistas'));
        }

        return $this->documentos->generar('convenio_pago', self::VISTA_PDF, $this->datosPdf($c), OpcionesPdf::carta(),
            AlmacenDocumentos::ruta('convenios', $c->uuid.'.pdf'), $c, $usuarioId);
    }

    /** @return array<string, mixed> */
    private function datosPdf(ConvenioPago $c): array
    {
        $credito = DB::table('creditos as cr')->join('personas as p', 'p.id', '=', 'cr.persona_id')
            ->where('cr.id', $c->credito_id)->first(['cr.numero_contrato', 'p.nombre_completo']);
        $usuarios = DB::table('users')->whereIn('id', array_filter([$c->creado_por, $c->autorizado_por]))->pluck('name', 'id');

        return EncabezadoDocumento::datos('Convenio de pago', $c->folio) + ['convenio' => [
            'folio' => $c->folio,
            'numero_contrato' => (string) ($credito->numero_contrato ?? ''),
            'cliente' => (string) ($credito->nombre_completo ?? ''),
            'monto_total' => self::formato((string) $c->monto_total),
            'numero_pagos' => $c->numero_pagos,
            'motivo' => $c->motivo,
            'dias_tolerancia' => $c->dias_tolerancia,
            'creado_por' => (string) ($usuarios[$c->creado_por] ?? ''),
            'autorizado_por' => $c->autorizado_por !== null ? (string) ($usuarios[$c->autorizado_por] ?? '') : '',
            'autorizado_en' => $c->autorizado_en?->format('d/m/Y H:i') ?? '',
            'pagos' => PagoConvenio::query()->where('convenio_id', $c->id)->orderBy('numero')->get()
                ->map(fn (PagoConvenio $p) => ['numero' => $p->numero, 'fecha' => $p->fecha->format('d/m/Y'), 'monto' => self::formato((string) $p->monto)])->all(),
        ]];
    }

    public static function formato(string $monto): string
    {
        $partes = explode('.', $monto);

        return '$'.number_format((int) $partes[0]).'.'.str_pad($partes[1] ?? '00', 2, '0');
    }

    private function bloquear(ConvenioPago $convenio): ConvenioPago
    {
        /** @var ConvenioPago $c */
        $c = ConvenioPago::query()->whereKey($convenio->id)->lockForUpdate()->firstOrFail();

        return $c;
    }

    private function transicion(ConvenioPago $c, EstadoConvenio $destino): void
    {
        if (! $c->estado->puedePasarA($destino)) {
            throw ErrorCobranza::estadoInvalido('El convenio', $c->estado->value, $destino->value);
        }
    }

    public static function historial(ConvenioPago $c, ?EstadoConvenio $anterior, EstadoConvenio $nuevo, ?int $usuarioId, ?string $motivo): void
    {
        DB::table('historial_convenios_pago')->insert([
            'empresa_id' => $c->empresa_id,
            'convenio_id' => $c->id,
            'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $nuevo->value,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'usuario_id' => $usuarioId,
            'created_at' => Carbon::now(),
        ]);
    }
}
