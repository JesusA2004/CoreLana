<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Modelos;

use App\Dominios\Sincronizacion\Enums\EstadoBloqueFolio;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Rango de folios reservado para un dispositivo (tickets de campo, ADR 0007).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $dispositivo_id
 * @property int $usuario_id
 * @property int|null $jornada_id
 * @property string $serie
 * @property string $ambito
 * @property string $prefijo
 * @property int $relleno
 * @property int $desde
 * @property int $hasta
 * @property int $usados
 * @property int $anulados
 * @property EstadoBloqueFolio $estado
 * @property CarbonImmutable $reservado_en
 * @property CarbonImmutable|null $cerrado_en
 * @property int|null $cerrado_por
 * @property string|null $motivo_cierre
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class BloqueFolioDispositivo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'bloques_folio_dispositivo';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoBloqueFolio::class,
            'desde' => 'integer',
            'hasta' => 'integer',
            'usados' => 'integer',
            'anulados' => 'integer',
            'relleno' => 'integer',
            'reservado_en' => 'datetime',
            'cerrado_en' => 'datetime',
        ];
    }

    public function tamano(): int
    {
        return $this->hasta - $this->desde + 1;
    }

    public function folio(int $numero): string
    {
        return $this->prefijo.str_pad((string) $numero, $this->relleno, '0', STR_PAD_LEFT);
    }

    public function contiene(int $numero): bool
    {
        return $numero >= $this->desde && $numero <= $this->hasta;
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid,
            'serie' => $this->serie,
            'prefijo' => $this->prefijo,
            'relleno' => $this->relleno,
            'desde' => $this->desde,
            'hasta' => $this->hasta,
            'primer_folio' => $this->folio($this->desde),
            'ultimo_folio' => $this->folio($this->hasta),
            'usados' => $this->usados,
            'anulados' => $this->anulados,
            'estado' => $this->estado->value,
            'reservado_en' => $this->reservado_en->toIso8601String(),
            'cerrado_en' => $this->cerrado_en?->toIso8601String(),
        ];
    }
}
