<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Personas\Modelos\Persona;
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
use Illuminate\Support\Str;

/**
 * Caso de uso "consultar buró".
 *
 * Una sola transacción (la abre Idempotencia en la API):
 *  1. Persona no fusionada y consentimiento consulta_buro válido, vigente y PREVIO (falla cerrado).
 *  2. Bloquea la fila de configuración (serializa el conteo diario de la empresa/proveedor).
 *  3. Ventana de reutilización: si hay una consulta válida de la persona que cubre el tipo pedido dentro
 *     de N días, la devuelve (control de costo) salvo `forzar` (permiso riesgos.consulta.forzar).
 *  4. Límite diario de consultas de la empresa (día en la zona horaria de la empresa) → 429.
 *  5. Folio, llamada al proveedor, respuesta cruda cifrada en almacenamiento, fila inmutable,
 *     auditoría (sin PII ni datos del reporte) y evento outbox riesgos.consulta_buro_realizada.
 * La llamada HTTP ocurre dentro de la transacción: el volumen de consultas a buró es bajo y así la
 * consulta, su archivo y la clave de idempotencia se confirman o revierten juntos.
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

    public function consultar(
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

            $uuid = (string) Str::uuid7();
            $folio = $this->folios->siguiente('consulta_buro', '', 'BUR', 8);
            $solicitud = $this->solicitud($persona, $tipo, $folio);

            $inicio = hrtime(true);
            $respuesta = $this->fabrica->para($config)->consultar($solicitud);
            $duracion = (int) ((hrtime(true) - $inicio) / 1_000_000);

            $reporte = $respuesta->cuerpoCrudo !== null && $respuesta->cuerpoCrudo !== ''
                ? $this->almacen->guardar($uuid, $respuesta->cuerpoCrudo)
                : null;

            $consulta = new ConsultaBuro([
                'folio' => $folio,
                'persona_id' => $persona->id,
                'solicitud_credito_id' => $solicitudCreditoId,
                'proveedor_buro_id' => $config->proveedor_buro_id,
                'configuracion_buro_empresa_id' => $config->id,
                'ambiente' => $config->ambiente,
                'tipo' => $tipo,
                'consentimiento_id' => $consentimiento->id,
                'solicitada_por' => $usuario->id,
                'forzada' => $forzar,
                'estado' => $respuesta->estado,
                'codigo_error' => $respuesta->codigoError,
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
                'solicitada_en' => $momento,
                'respondida_en' => CarbonImmutable::now(),
            ]);
            $consulta->uuid = $uuid;
            $consulta->save();
            $consulta->setRelation('proveedor', $config->proveedor);

            $this->auditoria->registrar('riesgos.consulta.realizada', $consulta, null, [
                'folio' => $folio, 'proveedor' => $config->proveedor->clave->value, 'ambiente' => $config->ambiente->value,
                'tipo' => $tipo->value, 'estado' => $respuesta->estado->value, 'forzada' => $forzar,
                'codigo_error' => $respuesta->codigoError, 'consentimiento_uuid' => $consentimiento->uuid,
                'persona_uuid' => $persona->uuid, 'reporte_sha256' => $reporte['sha256'] ?? null,
            ]);
            $this->outbox->registrar('riesgos.consulta_buro_realizada', 'consulta_buro', $consulta->id, [
                'consulta_uuid' => $consulta->uuid, 'folio' => $folio, 'persona_uuid' => $persona->uuid,
                'estado' => $respuesta->estado->value, 'tipo' => $tipo->value, 'costo' => (string) $consulta->costo,
            ]);

            return new ResultadoConsultaBuro($consulta, false);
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
