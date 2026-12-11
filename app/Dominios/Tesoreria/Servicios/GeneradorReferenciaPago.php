<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Modelos\ReferenciaPago;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Referencias de pago numéricas por crédito (u otro agregado que reciba depósitos).
 *
 * Formato:  PREFIJO (0–6 dígitos, configurable por empresa)
 *         + SECUENCIA (Folios, serie `referencia_pago`, rellenada a N dígitos; por omisión 8)
 *         + DD (ISO 7064 MOD 97-10 sobre PREFIJO+SECUENCIA)
 *   p. ej. prefijo 0001, secuencia 00000001  ->  000100000001 46
 *
 * Determinista por agregado: generar() para el mismo (tipo, id) devuelve SIEMPRE la referencia
 * vigente ya asignada (no crea otra). Única por empresa (índice único). No expone ids internos.
 *
 * Uso (Créditos, dentro de la transacción de alta del crédito):
 *   $ref = app(GeneradorReferenciaPago::class)->generar('credito', $credito->id, $credito->uuid, $usuarioId);
 */
final class GeneradorReferenciaPago
{
    public const SERIE = 'referencia_pago';

    public function __construct(
        private readonly Folios $folios,
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    public function generar(string $referenciableTipo, int $referenciableId, ?string $referenciableUuid = null, ?int $usuarioId = null): ReferenciaPago
    {
        return DB::transaction(function () use ($referenciableTipo, $referenciableId, $referenciableUuid, $usuarioId) {
            $empresaId = $this->contexto->idRequerido();
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["tesoreria|referencia|{$empresaId}|{$referenciableTipo}|{$referenciableId}"]);

            $existente = $this->vigente($referenciableTipo, $referenciableId);
            if ($existente !== null) {
                return $existente;
            }

            $config = ConfiguracionTesoreria::actual();
            $secuencia = $this->folios->siguiente(self::SERIE, '', '', $config->longitud_secuencia_referencia);
            $base = $config->prefijo_referencia.$secuencia;

            $referencia = ReferenciaPago::query()->create([
                'referenciable_tipo' => $referenciableTipo,
                'referenciable_id' => $referenciableId,
                'referenciable_uuid' => $referenciableUuid,
                'referencia' => $base.DigitoVerificadorMod97::calcular($base),
                'algoritmo' => 'mod97_10',
                'vigente' => true,
                'generada_por' => $usuarioId,
            ]);

            $this->auditoria->registrar('tesoreria.referencia_pago.generada', $referencia, null, [
                'referenciable_tipo' => $referenciableTipo, 'referenciable_uuid' => $referenciableUuid, 'referencia' => $referencia->referencia,
            ]);

            return $referencia;
        });
    }

    public function vigente(string $referenciableTipo, int $referenciableId): ?ReferenciaPago
    {
        return ReferenciaPago::query()
            ->where('referenciable_tipo', $referenciableTipo)
            ->where('referenciable_id', $referenciableId)
            ->where('vigente', true)
            ->first();
    }

    public function buscar(string $referencia): ?ReferenciaPago
    {
        return ReferenciaPago::query()->where('referencia', self::normalizar($referencia))->first();
    }

    /** Valida formato y dígitos verificadores (sin consultar la base). */
    public function esValida(string $referencia): bool
    {
        $referencia = self::normalizar($referencia);
        if (! preg_match('/^\d{8,24}$/', $referencia) || ! DigitoVerificadorMod97::esValido($referencia)) {
            return false;
        }

        $prefijo = ConfiguracionTesoreria::actual()->prefijo_referencia;

        return $prefijo === '' || str_starts_with($referencia, $prefijo);
    }

    /**
     * @return array{referencia: string, valida: bool, registrada: bool, vigente: bool, referenciable_tipo: string|null, referenciable_uuid: string|null}
     */
    public function analizar(string $referencia): array
    {
        $normalizada = self::normalizar($referencia);
        $valida = $this->esValida($normalizada);
        $registro = $valida ? $this->buscar($normalizada) : null;

        return [
            'referencia' => $normalizada,
            'valida' => $valida,
            'registrada' => $registro !== null,
            'vigente' => $registro !== null && $registro->vigente,
            'referenciable_tipo' => $registro?->referenciable_tipo,
            'referenciable_uuid' => $registro?->referenciable_uuid,
        ];
    }

    public function revocar(ReferenciaPago $referencia, ?int $usuarioId = null): ReferenciaPago
    {
        return DB::transaction(function () use ($referencia, $usuarioId) {
            /** @var ReferenciaPago $referencia */
            $referencia = ReferenciaPago::query()->lockForUpdate()->findOrFail($referencia->id);
            if ($referencia->vigente) {
                $referencia->vigente = false;
                $referencia->revocada_en = CarbonImmutable::now();
                $referencia->save();
                $this->auditoria->registrar('tesoreria.referencia_pago.revocada', $referencia, null, ['revocada_por' => $usuarioId]);
            }

            return $referencia;
        });
    }

    public static function normalizar(string $referencia): string
    {
        return (string) preg_replace('/[\s-]/', '', trim($referencia));
    }
}
