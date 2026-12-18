<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Crédito: agregado raíz del libro de cartera. Toda operación financiera bloquea esta fila
 * (SELECT ... FOR UPDATE) antes de tocar cuotas, conceptos, movimientos o saldos.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $numero_contrato
 * @property string|null $numero_contrato_origen
 * @property CarbonImmutable|null $fecha_corte_migracion
 * @property int|null $solicitud_credito_id
 * @property int|null $condiciones_aprobadas_id
 * @property int|null $contrato_id
 * @property int $cliente_id
 * @property int $persona_id
 * @property int $producto_crediticio_id
 * @property int $version_producto_id
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $zona_id
 * @property int|null $ruta_id
 * @property int $promotor_usuario_id
 * @property int|null $coordinador_usuario_id
 * @property int|null $fuente_fondeo_id
 * @property int|null $grupo_id
 * @property int $ciclo
 * @property string $tipo_cliente
 * @property string $origen_credito
 * @property EstadoCredito $estado
 * @property string|null $subestatus
 * @property CarbonImmutable $estado_cambiado_en
 * @property string $moneda
 * @property BigDecimal $monto
 * @property BigDecimal $principal
 * @property BigDecimal $desembolso_neto
 * @property BigDecimal $tasa_anual
 * @property BigDecimal $tasa_moratoria_anual
 * @property Frecuencia $frecuencia
 * @property int $plazo
 * @property int $periodos_gracia
 * @property string $metodo_amortizacion
 * @property string $convencion_dias
 * @property int $dias_tolerancia
 * @property CarbonImmutable $fecha_desembolso_estimada
 * @property CarbonImmutable|null $fecha_primer_pago_estimada
 * @property CarbonImmutable|null $fecha_desembolso
 * @property CarbonImmutable|null $fecha_primer_pago
 * @property CarbonImmutable|null $fecha_vencimiento
 * @property CarbonImmutable|null $fecha_liquidacion
 * @property CarbonImmutable|null $fecha_traspaso_vencida
 * @property bool $pago_sostenido_requerido
 * @property string|null $pago_sostenido_motivo
 * @property CarbonImmutable|null $pago_sostenido_desde
 * @property BigDecimal|null $pago_sostenido_capital_base
 * @property int $pagos_sostenidos_consecutivos
 * @property CarbonImmutable|null $pago_sostenido_alcanzado_en
 * @property CarbonImmutable|null $castigado_en
 * @property string|null $desembolso_uuid
 * @property int|null $version_condiciones_vigente_id
 * @property int|null $calendario_vigente_id
 * @property list<string> $etiquetas
 * @property string|null $comentario
 * @property bool $adquisicion_bienes
 * @property int|null $creado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read SaldoCredito|null $saldo
 * @property-read Cliente $cliente
 * @property-read Persona $persona
 * @property-read VersionCondicionesCredito|null $versionVigente
 */
class Credito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'creditos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';
        $doce = CastDecimal::class.':12';

        return [
            'estado' => EstadoCredito::class,
            'frecuencia' => Frecuencia::class,
            'monto' => $dos, 'principal' => $dos, 'desembolso_neto' => $dos,
            'tasa_anual' => $doce, 'tasa_moratoria_anual' => $doce,
            'plazo' => 'integer', 'periodos_gracia' => 'integer', 'ciclo' => 'integer', 'dias_tolerancia' => 'integer',
            'estado_cambiado_en' => 'datetime',
            'fecha_desembolso_estimada' => 'date', 'fecha_primer_pago_estimada' => 'date',
            'fecha_desembolso' => 'date', 'fecha_primer_pago' => 'date', 'fecha_vencimiento' => 'date',
            'fecha_liquidacion' => 'date', 'fecha_traspaso_vencida' => 'date', 'castigado_en' => 'datetime',
            'fecha_corte_migracion' => 'date',
            'etiquetas' => 'array',
            'adquisicion_bienes' => 'boolean',
            'pago_sostenido_requerido' => 'boolean', 'pago_sostenido_desde' => 'date', 'pago_sostenido_alcanzado_en' => 'date',
            'pago_sostenido_capital_base' => $dos, 'pagos_sostenidos_consecutivos' => 'integer',
        ];
    }

    /** Crédito creado por el dominio Migración con saldos de apertura (docs/creditos.md «Créditos migrados»). */
    public function esMigrado(): bool
    {
        return $this->origen_credito === 'migracion';
    }

    public function ambito(): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $this->sucursal_id);
    }

    /** @return HasOne<SaldoCredito, $this> */
    public function saldo(): HasOne
    {
        return $this->hasOne(SaldoCredito::class, 'credito_id');
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }

    /** @return BelongsTo<VersionCondicionesCredito, $this> */
    public function versionVigente(): BelongsTo
    {
        return $this->belongsTo(VersionCondicionesCredito::class, 'version_condiciones_vigente_id');
    }

    /** @return HasMany<Cuota, $this> */
    public function cuotas(): HasMany
    {
        return $this->hasMany(Cuota::class, 'credito_id');
    }

    /** @return HasMany<SaldoCreditoConcepto, $this> */
    public function saldosConceptos(): HasMany
    {
        return $this->hasMany(SaldoCreditoConcepto::class, 'credito_id');
    }
}
