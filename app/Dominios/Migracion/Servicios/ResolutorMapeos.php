<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Modelos\MapeoMigracion;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Traduce valores de catálogo del sistema de origen a entidades de CoreLana (empresa en contexto).
 * Orden: 1) mapeo explícito (mapeos_migracion); 2) regla por omisión documentada:
 *  - sucursal: código, nombre o prefijo de contrato de la sucursal (mayúsculas, sin acentos);
 *  - producto: clave del producto → su versión publicada vigente;
 *  - frecuencia: DIARIO/SEMANAL/CATORCENAL/QUINCENAL/MENSUAL… (también en femenino);
 *  - estatus: VIGENTE → vigente, VENCIDO → vencido (otros no se migran);
 *  - usuario: colaborador con numero_empleado = código y usuario ligado;
 *  - puesto: clave o nombre del puesto.
 * Memoriza por instancia (una corrida de lote).
 */
final class ResolutorMapeos
{
    public const FRECUENCIAS = [
        'DIARIO' => 'diaria', 'DIARIA' => 'diaria', 'SEMANAL' => 'semanal', 'CATORCENAL' => 'catorcenal',
        'QUINCENAL' => 'quincenal', 'MENSUAL' => 'mensual', 'BIMESTRAL' => 'bimestral', 'TRIMESTRAL' => 'trimestral',
        'SEMESTRAL' => 'semestral', 'ANUAL' => 'anual',
    ];

    public const ESTATUS = ['VIGENTE' => 'vigente', 'VENCIDO' => 'vencido', 'ACTIVO' => 'vigente'];

    /** @var array<string, int|string|null> */
    private array $memoria = [];

    public function id(TipoMapeo $tipo, ?string $valor): ?int
    {
        $r = $this->resolver($tipo, $valor);

        return is_int($r) ? $r : null;
    }

    public function valor(TipoMapeo $tipo, ?string $valor): ?string
    {
        $r = $this->resolver($tipo, $valor);

        return is_string($r) ? $r : null;
    }

    public function frecuencia(?string $valor): ?Frecuencia
    {
        $v = $this->valor(TipoMapeo::Frecuencia, $valor);

        return $v !== null ? Frecuencia::tryFrom($v) : null;
    }

    public function olvidar(): void
    {
        $this->memoria = [];
    }

    private function resolver(TipoMapeo $tipo, ?string $valor): int|string|null
    {
        $codigo = Normalizador::codigo($valor);
        if ($codigo === null) {
            return null;
        }
        $llave = $tipo->value.'|'.$codigo;
        if (array_key_exists($llave, $this->memoria)) {
            return $this->memoria[$llave];
        }
        /** @var MapeoMigracion|null $m */
        $m = MapeoMigracion::query()->where('tipo', $tipo->value)->where('valor_origen', $codigo)->first();
        $r = $m !== null ? ($m->destino_id ?? $m->destino_valor) : $this->omision($tipo, $codigo);

        return $this->memoria[$llave] = $r;
    }

    private function omision(TipoMapeo $tipo, string $codigo): int|string|null
    {
        $id = fn (mixed $v): ?int => $v !== null ? (int) $v : null;

        return match ($tipo) {
            TipoMapeo::Sucursal => $id(DB::table('sucursales')->where('empresa_id', $this->empresaId())
                ->where(fn ($q) => $q->whereRaw('upper(codigo) = ?', [$codigo])->orWhereRaw('upper(nombre) = ?', [$codigo])->orWhere('prefijo_contrato', $codigo))
                ->orderBy('id')->value('id')),
            TipoMapeo::Producto => $id(DB::table('versiones_producto as v')->join('productos_crediticios as p', 'p.id', '=', 'v.producto_crediticio_id')
                ->where('p.empresa_id', $this->empresaId())->whereRaw('upper(p.clave) = ?', [$codigo])->where('v.estado', 'publicada')
                ->orderByDesc('v.numero_version')->value('v.id')),
            TipoMapeo::Frecuencia => self::FRECUENCIAS[$codigo] ?? null,
            TipoMapeo::Estatus => self::ESTATUS[$codigo] ?? null,
            TipoMapeo::Usuario => $id(DB::table('colaboradores')->where('empresa_id', $this->empresaId())->whereRaw('upper(numero_empleado) = ?', [$codigo])
                ->whereNotNull('usuario_id')->value('usuario_id')),
            TipoMapeo::Puesto => $id(DB::table('puestos')->where('empresa_id', $this->empresaId())
                ->where(fn ($q) => $q->whereRaw('upper(clave) = ?', [$codigo])->orWhereRaw('upper(nombre) = ?', [$codigo]))->value('id')),
            TipoMapeo::Cliente => null,
        };
    }

    private function empresaId(): int
    {
        return app(ContextoEmpresa::class)->idRequerido();
    }
}
