<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Riesgos\Datos\RespuestaBuro;
use App\Dominios\Riesgos\Datos\ResultadoConsultaBuro;
use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Servicios\Proveedores\FabricaProveedoresBuro;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Caso de uso "consultar buró" en tres fases (ADR 0006: nunca llamar a un proveedor externo dentro
 * de una transacción):
 *
 *  1. preparar() — transacción CORTA (en la API la abre Idempotencia junto con la clave):
 *     persona no fusionada; consentimiento consulta_buro válido, vigente y PREVIO (falla cerrado);
 *     bloqueo breve de la configuración (serializa el conteo diario); ventana de reutilización
 *     (devuelve la consulta previa salvo `forzar`); límite diario (429); folio; fila 'pendiente';
 *     auditoría riesgos.consulta.solicitada.
 *  2. ejecutar() — llamada HTTP al proveedor FUERA de toda transacción (timeouts y reintentos del
 *     adaptador). Exige que no haya transacción abierta (LogicException si la hay).
 *  3. concluir — transacción CORTA: bloquea la fila; si sigue pendiente guarda la respuesta cruda cifrada
 *     (empresas/{uuid}/buro/...), el resumen normalizado y el estado final; auditoría y outbox
 *     riesgos.consulta_buro_realizada. Si otro intento ya la concluyó, se descarta este resultado.
 *
 * Si el proceso cae entre 1 y 3 la consulta queda pendiente; tras ParametrosRiesgos::minutosPendienteVencida()
 * reclamarVencida() permite reintentarla (misma Idempotency-Key) sin duplicar la consulta.
 */
final class ServicioConsultasBuro
{
    public function __construct(
        private readonly VerificadorConsentimientoBuro $consentimientos,
        private readonly FabricaProveedoresBuro $fabrica,
        private readonly AlmacenReporteBuro $almacen,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /** Atajo para uso interno (fuera de transacción): preparar + ejecutar. */
    public function consultar(
        Persona $persona,
        int $consentimientoId,
        TipoConsultaBuro $tipo,
        User $usuario,
        ?int $solicitudCreditoId = null,
        ?string $proveedorClave = null,
        bool $forzar = false,
    ): ResultadoConsultaBuro {
        $r = $this->preparar($persona, $consentimientoId, $tipo, $usuario, $solicitudCreditoId, $proveedorClave, $forzar);

        return $r->reutilizada ? $r : new ResultadoConsultaBuro($this->ejecutar($r->consulta), false);
    }

    /** Fase 1 (transacción corta): valida y registra la consulta pendiente, o devuelve la reutilizable. */
    public function preparar(
        Persona $persona,
        int $consentimientoId,
        TipoConsultaBuro $tipo,
        User $usuario,
        ?int $solicitudCreditoId = null,
        ?string $proveedorClave = null,
        bool $forzar = false,
    ): ResultadoConsultaBuro {
        if ($persona->estaFusionada()) {
            throw new ErrorRiesgos('persona_fusionada', 'La persona fue fusionada; consulte a la persona destino.');
        }

        return DB::transaction(function () use ($persona, $consentimientoId, $tipo, $usuario, $solicitudCreditoId, $proveedorClave, $forzar) {
            $momento = CarbonImmutable::now();
            $consentimiento = $this->consentimientos->verificar($persona, $consentimientoId, $momento);
            $config = $this->configuracion($proveedorClave);

            if (! $forzar && ($previa = $this->reutilizable($persona->id, $tipo, $config, $momento)) !== null) {
                $this->auditoria->registrar('riesgos.consulta.reutilizada', $previa, null, [
                    'folio' => $previa->folio, 'tipo_solicitado' => $tipo->value, 'solicitud_credito_id' => $solicitudCreditoId,
                ]);

                return new ResultadoConsultaBuro($previa, true);
            }

            $this->verificarLimiteDiario($config, $momento);

            $consulta = new ConsultaBuro([
                'folio' => $this->folios->siguiente('consulta_buro', '', 'BUR', 8),
                'persona_id' => $persona->id,
                'solicitud_credito_id' => $solicitudCreditoId,
                'proveedor_buro_id' => $config->proveedor_buro_id,
                'configuracion_buro_empresa_id' => $config->id,
                'ambiente' => $config->ambiente,
                'tipo' => $tipo,
                'consentimiento_id' => $consentimiento->id,
                'solicitada_por' => $usuario->id,
                'forzada' => $forzar,
                'estado' => EstadoConsultaBuro::Pendiente,
                'intentos' => 1,
                'intento_iniciado_en' => $momento,
                'alertas' => [],
                'costo' => Decimal::monto(0),
                'solicitada_en' => $momento,
            ]);
            $consulta->save();
            $consulta->setRelation('proveedor', $config->proveedor);

            $this->auditoria->registrar('riesgos.consulta.solicitada', $consulta, null, [
                'folio' => $consulta->folio, 'proveedor' => $config->proveedor->clave->value, 'ambiente' => $config->ambiente->value,
                'tipo' => $tipo->value, 'forzada' => $forzar, 'consentimiento_uuid' => $consentimiento->uuid, 'persona_uuid' => $persona->uuid,
            ]);

            return new ResultadoConsultaBuro($consulta, false);
        });
    }

    /**
     * Fases 2 y 3: llama al proveedor fuera de transacción y concluye la consulta pendiente.
     * Devuelve la consulta en su estado final (o la ya concluida por otro intento).
     */
    public function ejecutar(ConsultaBuro $pendiente): ConsultaBuro
    {
        if (DB::transactionLevel() > ParametrosRiesgos::nivelTransaccionBase()) {
            throw new LogicException('La consulta al proveedor de buró no puede ejecutarse dentro de una transacción (ADR 0006).');
        }
        if ($pendiente->estado !== EstadoConsultaBuro::Pendiente) {
            return $pendiente;
        }

        /** @var ConfiguracionBuroEmpresa $config */
        $config = ConfiguracionBuroEmpresa::query()->with('proveedor')->whereKey($pendiente->configuracion_buro_empresa_id)->firstOrFail();
        /** @var Persona $persona */
        $persona = Persona::query()->whereKey($pendiente->persona_id)->firstOrFail();

        $inicio = hrtime(true);
        try {
            $respuesta = $this->fabrica->para($config)->consultar($this->solicitud($persona, $pendiente->tipo, $pendiente->folio));
        } catch (ErrorRiesgos $e) {
            $respuesta = RespuestaBuro::fallida('configuracion_invalida', $e->getMessage());
        }
        $duracion = (int) ((hrtime(true) - $inicio) / 1_000_000);

        return $this->concluir($pendiente, $config, $persona, $respuesta, $duracion);
    }

    /**
     * Reclama una consulta pendiente cuyo último intento venció (proceso caído a media llamada) para
     * reintentarla. Devuelve false si sigue en curso (dentro del plazo) o si ya concluyó.
     */
    public function reclamarVencida(ConsultaBuro $consulta): bool
    {
        return DB::transaction(function () use ($consulta) {
            /** @var ConsultaBuro $fila */
            $fila = ConsultaBuro::query()->whereKey($consulta->id)->lockForUpdate()->firstOrFail();
            $limite = CarbonImmutable::now()->subMinutes(ParametrosRiesgos::minutosPendienteVencida());
            if ($fila->estado !== EstadoConsultaBuro::Pendiente || ($fila->intento_iniciado_en !== null && $fila->intento_iniciado_en->greaterThan($limite))) {
                return false;
            }
            $fila->forceFill(['intentos' => $fila->intentos + 1, 'intento_iniciado_en' => CarbonImmutable::now()])->save();
            $this->auditoria->registrar('riesgos.consulta.reintentada', $fila, null, ['folio' => $fila->folio, 'intento' => $fila->intentos]);

            return true;
        });
    }

    private function concluir(ConsultaBuro $pendiente, ConfiguracionBuroEmpresa $config, Persona $persona, RespuestaBuro $respuesta, int $duracion): ConsultaBuro
    {
        return DB::transaction(function () use ($pendiente, $config, $persona, $respuesta, $duracion) {
            /** @var ConsultaBuro $fila */
            $fila = ConsultaBuro::query()->whereKey($pendiente->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoConsultaBuro::Pendiente) {
                return $fila->load(['persona', 'proveedor']); // otro intento ya la concluyó
            }

            $reporte = $respuesta->cuerpoCrudo !== null && $respuesta->cuerpoCrudo !== ''
                ? $this->almacen->guardar($fila->uuid, $respuesta->cuerpoCrudo)
                : null;

            $fila->forceFill([
                'estado' => $respuesta->estado === EstadoConsultaBuro::Pendiente ? EstadoConsultaBuro::Fallida : $respuesta->estado,
                'codigo_error' => $respuesta->estado === EstadoConsultaBuro::Fallida ? ($respuesta->codigoError ?? 'desconocido') : null,
                'mensaje_error' => $respuesta->mensajeError,
                'folio_proveedor' => $respuesta->folioProveedor,
                'score' => $respuesta->score,
                'num_cuentas_abiertas' => $respuesta->numCuentasAbiertas,
                'saldo_total' => $respuesta->saldoTotal,
                'peor_atraso_dias' => $respuesta->peorAtrasoDias,
                'mop_maximo' => $respuesta->mopMaximo,
                'consultas_6m' => $respuesta->consultas6m,
                'alertas' => $respuesta->alertas,
                'hit_pld' => $respuesta->hitPld,
                'reporte_disco' => $reporte['disco'] ?? null,
                'reporte_ruta' => $reporte['ruta'] ?? null,
                'reporte_sha256' => $reporte['sha256'] ?? null,
                'reporte_bytes' => $reporte['bytes'] ?? null,
                'reporte_tipo_contenido' => $reporte !== null ? $respuesta->tipoContenido : null,
                'costo' => $respuesta->estado === EstadoConsultaBuro::Fallida ? Decimal::monto(0) : $config->costo_consulta,
                'duracion_ms' => $duracion,
                'respondida_en' => CarbonImmutable::now(),
            ])->save();
            $fila->setRelation('proveedor', $config->proveedor);
            $fila->setRelation('persona', $persona);

            $this->auditoria->registrar('riesgos.consulta.realizada', $fila, ['estado' => 'pendiente'], [
                'folio' => $fila->folio, 'proveedor' => $config->proveedor->clave->value, 'tipo' => $fila->tipo->value,
                'estado' => $fila->estado->value, 'codigo_error' => $fila->codigo_error, 'intentos' => $fila->intentos,
                'reporte_sha256' => $reporte['sha256'] ?? null,
            ]);
            $this->outbox->registrar('riesgos.consulta_buro_realizada', 'consulta_buro', $fila->id, [
                'consulta_uuid' => $fila->uuid, 'folio' => $fila->folio, 'persona_uuid' => $persona->uuid,
                'estado' => $fila->estado->value, 'tipo' => $fila->tipo->value, 'costo' => (string) $fila->costo,
            ]);

            return $fila;
        });
    }

    private function configuracion(?string $proveedorClave): ConfiguracionBuroEmpresa
    {
        $q = ConfiguracionBuroEmpresa::query()->with('proveedor')->where('activo', true)
            ->when($proveedorClave !== null, fn ($q) => $q->whereHas('proveedor', fn ($p) => $p->where('clave', $proveedorClave)))
            ->orderBy('id');
        $ids = (clone $q)->limit(2)->pluck('id');
        if ($ids->isEmpty()) {
            throw new ErrorRiesgos('sin_proveedor_configurado', 'La empresa no tiene un proveedor de buró activo'.($proveedorClave !== null ? ' para '.$proveedorClave : '').'.');
        }
        if ($ids->count() > 1) {
            throw new ErrorRiesgos('proveedor_ambiguo', 'Hay varias configuraciones activas: indique el proveedor.');
        }

        /** @var ConfiguracionBuroEmpresa */
        return ConfiguracionBuroEmpresa::query()->with('proveedor')->whereKey($ids->first())->lockForUpdate()->firstOrFail();
    }

    /**
     * Tipos cuya consulta previa cubre el tipo pedido (el informe completo cubre todo).
     *
     * @return list<string>
     */
    private static function tiposQueCubren(TipoConsultaBuro $tipo): array
    {
        return match ($tipo) {
            TipoConsultaBuro::InformeCompleto => [TipoConsultaBuro::InformeCompleto->value],
            TipoConsultaBuro::Prospector => [TipoConsultaBuro::InformeCompleto->value, TipoConsultaBuro::Prospector->value],
            TipoConsultaBuro::Score => TipoConsultaBuro::valores(),
        };
    }

    private function reutilizable(int $personaId, TipoConsultaBuro $tipo, ConfiguracionBuroEmpresa $config, CarbonImmutable $momento): ?ConsultaBuro
    {
        if ($config->ventana_reutilizacion_dias <= 0) {
            return null;
        }

        /** @var ConsultaBuro|null */
        return ConsultaBuro::query()->with('proveedor')
            ->where('persona_id', $personaId)
            ->whereIn('estado', [EstadoConsultaBuro::Exitosa->value, EstadoConsultaBuro::SinHit->value])
            ->whereIn('tipo', self::tiposQueCubren($tipo))
            ->where('ambiente', $config->ambiente->value)
            ->where('respondida_en', '>=', $momento->subDays($config->ventana_reutilizacion_dias))
            ->orderByDesc('respondida_en')->orderByDesc('id')
            ->first();
    }

    private function verificarLimiteDiario(ConfiguracionBuroEmpresa $config, CarbonImmutable $momento): void
    {
        $zona = (string) (Empresa::query()->whereKey($this->contexto->idRequerido())->value('zona_horaria') ?: config('app.timezone'));
        $inicioDia = $momento->setTimezone($zona)->startOfDay();
        $hechas = ConsultaBuro::query()->where('configuracion_buro_empresa_id', $config->id)->where('solicitada_en', '>=', $inicioDia)->count();
        if ($hechas >= $config->limite_consultas_dia) {
            throw new ErrorRiesgos('limite_diario_excedido', 'Se alcanzó el límite diario de consultas a buró de la empresa.', ['limite' => $config->limite_consultas_dia], 429);
        }
    }

    private function solicitud(Persona $persona, TipoConsultaBuro $tipo, string $folio): SolicitudConsultaBuro
    {
        $persona->loadMissing(['fisica', 'moral']);
        /** @var Domicilio|null $dom */
        $dom = Domicilio::query()->where('persona_id', $persona->id)->where('vigente', true)->orderByRaw("CASE tipo WHEN 'particular' THEN 0 WHEN 'fiscal' THEN 1 ELSE 2 END")->orderBy('id')->first();
        $domicilio = $dom === null ? null : [
            'calle' => $dom->calle, 'numero_exterior' => $dom->numero_exterior, 'colonia' => $dom->colonia,
            'municipio' => $dom->municipio, 'estado' => $dom->estado, 'codigo_postal' => $dom->codigo_postal,
        ];

        $f = $persona->fisica;
        if ($f !== null) {
            return new SolicitudConsultaBuro($tipo, $folio, 'fisica', $f->nombres, $f->primer_apellido, $f->segundo_apellido,
                $f->fecha_nacimiento?->format('Y-m-d'), $f->curp_cifrado, $f->rfc_cifrado, $domicilio);
        }
        $m = $persona->moral ?? throw new ErrorRiesgos('persona_incompleta', 'La persona no tiene datos suficientes para consultar buró.');

        return new SolicitudConsultaBuro($tipo, $folio, 'moral', $m->razon_social, '', null,
            $m->fecha_constitucion?->format('Y-m-d'), null, $m->rfc_cifrado, $domicilio);
    }
}
