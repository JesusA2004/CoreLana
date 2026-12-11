<?php

namespace App\Dominios\Contabilidad\Servicios;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Mantenimiento del catálogo de cuentas.
 *
 * Reglas: el código de una subcuenta extiende el del padre ("1.2" -> "1.2.01"); el tipo
 * se hereda del padre; la naturaleza por omisión es la del padre o la habitual del tipo.
 * La estructura (código, tipo, naturaleza, padre, detalle, moneda) no cambia una vez que
 * la cuenta tiene movimientos (trigger contabilidad_validar_cuenta).
 */
final class ServicioCatalogo
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function catalogoVigente(): CatalogoContable
    {
        return CatalogoContable::vigente() ?? throw new ErrorContable('La empresa no tiene catálogo contable vigente. Instale el catálogo base.');
    }

    /**
     * @param  array{codigo: string, nombre: string, padre?: string|null, tipo?: TipoCuenta|string|null, naturaleza?: NaturalezaCuenta|string|null, acepta_movimientos?: bool, requiere_auxiliar?: bool, moneda?: string|null, codigo_agrupador?: string|null}  $datos
     */
    public function crearCuenta(array $datos, ?CatalogoContable $catalogo = null, bool $auditar = true): CuentaContable
    {
        $catalogo ??= $this->catalogoVigente();

        return DB::transaction(function () use ($datos, $catalogo, $auditar) {
            $padre = null;
            if (($datos['padre'] ?? null) !== null) {
                $padre = CuentaContable::query()->where('catalogo_id', $catalogo->id)->where('codigo', $datos['padre'])->lockForUpdate()->first()
                    ?? throw new ErrorContable("La cuenta padre {$datos['padre']} no existe.");
                if ($padre->acepta_movimientos) {
                    throw new ErrorContable("La cuenta {$padre->codigo} es de detalle: no puede tener subcuentas.");
                }
                if (! str_starts_with($datos['codigo'], $padre->codigo.'.')) {
                    throw new ErrorContable("El código {$datos['codigo']} debe extender el de su padre ({$padre->codigo}.xx).");
                }
            }

            $tipo = $padre->tipo ?? self::enumTipo($datos['tipo'] ?? null)
                ?? throw new ErrorContable('Una cuenta de primer nivel requiere tipo.');
            if (isset($datos['tipo']) && self::enumTipo($datos['tipo']) !== $tipo) {
                throw new ErrorContable("La subcuenta debe ser del tipo de su padre ({$tipo->value}).");
            }

            $naturaleza = self::enumNaturaleza($datos['naturaleza'] ?? null) ?? $padre->naturaleza ?? $tipo->naturalezaHabitual();

            if (CuentaContable::query()->where('catalogo_id', $catalogo->id)->where('codigo', $datos['codigo'])->exists()) {
                throw new ErrorContable("Ya existe la cuenta {$datos['codigo']}.");
            }

            $cuenta = CuentaContable::query()->create([
                'catalogo_id' => $catalogo->id,
                'codigo' => $datos['codigo'],
                'nombre' => $datos['nombre'],
                'padre_id' => $padre?->id,
                'tipo' => $tipo,
                'naturaleza' => $naturaleza,
                'acepta_movimientos' => $datos['acepta_movimientos'] ?? true,
                'requiere_auxiliar' => $datos['requiere_auxiliar'] ?? false,
                'moneda' => $datos['moneda'] ?? null,
                'codigo_agrupador' => $datos['codigo_agrupador'] ?? null,
                'activa' => true,
            ]);

            if ($auditar) {
                $this->auditoria->registrar('contabilidad.cuenta.crear', $cuenta, null, $cuenta->only(['codigo', 'nombre', 'tipo', 'naturaleza', 'acepta_movimientos']));
            }

            return $cuenta->refresh();
        });
    }

    /**
     * Solo atributos descriptivos/operativos; la estructura es inmutable con movimientos.
     *
     * @param  array{nombre?: string, activa?: bool, requiere_auxiliar?: bool, codigo_agrupador?: string|null}  $cambios
     */
    public function actualizarCuenta(CuentaContable $cuenta, array $cambios): CuentaContable
    {
        return DB::transaction(function () use ($cuenta, $cambios) {
            $bloqueada = CuentaContable::query()->whereKey($cuenta->id)->lockForUpdate()->firstOrFail();
            $antes = $bloqueada->only(array_keys($cambios));
            $bloqueada->fill(array_intersect_key($cambios, array_flip(['nombre', 'activa', 'requiere_auxiliar', 'codigo_agrupador'])));
            $bloqueada->save();

            $this->auditoria->registrar('contabilidad.cuenta.editar', $bloqueada, $antes, $bloqueada->only(array_keys($cambios)));

            return $bloqueada;
        });
    }

    private static function enumTipo(TipoCuenta|string|null $valor): ?TipoCuenta
    {
        return $valor instanceof TipoCuenta ? $valor : ($valor === null ? null : TipoCuenta::from($valor));
    }

    private static function enumNaturaleza(NaturalezaCuenta|string|null $valor): ?NaturalezaCuenta
    {
        return $valor instanceof NaturalezaCuenta ? $valor : ($valor === null ? null : NaturalezaCuenta::from($valor));
    }
}
