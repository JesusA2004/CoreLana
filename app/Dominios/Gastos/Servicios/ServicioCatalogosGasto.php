<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\TipoKpiGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\ClasificacionGasto;
use App\Dominios\Gastos\Modelos\ProveedorGasto;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Catálogos del dominio: clasificaciones KPI/OPEX, categorías jerárquicas y proveedores.
 * Las validaciones de forma las hace el controlador; aquí van las reglas de negocio
 * (jerarquía sin ciclos, cuenta contable de detalle, RFC único por empresa).
 */
final class ServicioCatalogosGasto
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly HasherPii $hasher,
        private readonly ContextoEmpresa $contexto,
    ) {}

    // ---------------------------------------------------------------- clasificaciones

    /**
     * @param  array{clave: string, nombre: string, tipo_kpi: string, cuenta_para_opex?: bool|null, cuenta_para_ebitda?: bool|null, orden?: int|null}  $datos
     */
    public function crearClasificacion(array $datos, User $actor): ClasificacionGasto
    {
        return DB::transaction(function () use ($datos) {
            $tipo = TipoKpiGasto::from($datos['tipo_kpi']);
            if (ClasificacionGasto::query()->where('clave', $datos['clave'])->exists()) {
                throw new ErrorGasto('clave_duplicada', "Ya existe la clasificación {$datos['clave']}.", null, 409);
            }
            $clasificacion = ClasificacionGasto::query()->create([
                'clave' => $datos['clave'],
                'nombre' => $datos['nombre'],
                'tipo_kpi' => $tipo,
                'cuenta_para_opex' => $datos['cuenta_para_opex'] ?? $tipo->cuentaParaOpexPorDefecto(),
                'cuenta_para_ebitda' => $datos['cuenta_para_ebitda'] ?? $tipo->cuentaParaOpexPorDefecto(),
                'orden' => $datos['orden'] ?? 0,
            ]);
            $this->auditoria->registrar('gastos.clasificacion.crear', $clasificacion, null, $clasificacion->only(['clave', 'nombre', 'cuenta_para_opex', 'cuenta_para_ebitda']));

            return $clasificacion;
        });
    }

    /**
     * @param  array<string, mixed>  $cambios  nombre, tipo_kpi, cuenta_para_opex, cuenta_para_ebitda, activa, orden
     */
    public function actualizarClasificacion(ClasificacionGasto $clasificacion, array $cambios): ClasificacionGasto
    {
        return DB::transaction(function () use ($clasificacion, $cambios) {
            $antes = $clasificacion->only(['nombre', 'tipo_kpi', 'cuenta_para_opex', 'cuenta_para_ebitda', 'activa']);
            $clasificacion->fill(array_intersect_key($cambios, array_flip(['nombre', 'tipo_kpi', 'cuenta_para_opex', 'cuenta_para_ebitda', 'activa', 'orden'])));
            $clasificacion->save();
            $this->auditoria->registrar('gastos.clasificacion.editar', $clasificacion, $antes, $clasificacion->only(array_keys($antes)));

            return $clasificacion;
        });
    }

    // ---------------------------------------------------------------- categorías

    /**
     * @param  array<string, mixed>  $datos  clave, nombre, padre (uuid), clasificacion (uuid), cuenta_contable (código),
     *                                       requiere_comprobante, requiere_autorizacion_desde, autorizacion_dual_desde,
     *                                       iva_aplicable, tasa_iva, nombre_lendus, orden
     */
    public function crearCategoria(array $datos): CategoriaGasto
    {
        return DB::transaction(function () use ($datos) {
            if (CategoriaGasto::query()->where('clave', $datos['clave'])->exists()) {
                throw new ErrorGasto('clave_duplicada', "Ya existe la categoría {$datos['clave']}.", null, 409);
            }
            $categoria = new CategoriaGasto(['clave' => $datos['clave']]);
            $this->asignarCategoria($categoria, $datos);
            $categoria->save();
            $this->auditoria->registrar('gastos.categoria.crear', $categoria, null, $this->resumenCategoria($categoria));

            return $categoria;
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function actualizarCategoria(CategoriaGasto $categoria, array $datos): CategoriaGasto
    {
        return DB::transaction(function () use ($categoria, $datos) {
            $categoria = CategoriaGasto::query()->whereKey($categoria->id)->lockForUpdate()->firstOrFail();
            $antes = $this->resumenCategoria($categoria);
            $this->asignarCategoria($categoria, $datos);
            $categoria->save();
            $this->auditoria->registrar('gastos.categoria.editar', $categoria, $antes, $this->resumenCategoria($categoria));

            return $categoria;
        });
    }

    public function desactivarCategoria(CategoriaGasto $categoria): CategoriaGasto
    {
        return DB::transaction(function () use ($categoria) {
            $categoria->activa = false;
            $categoria->save();
            $this->auditoria->registrar('gastos.categoria.desactivar', $categoria, ['activa' => true], ['activa' => false]);

            return $categoria;
        });
    }

    /**
     * Clasificación y cuenta efectivas (heredadas del ancestro más cercano que las defina) y la raíz.
     *
     * @return array{clasificacion_id: int, cuenta_contable_id: int|null, alcance: AlcanceAtribucionGasto|null, raiz: CategoriaGasto}
     */
    public function resolver(CategoriaGasto $categoria): array
    {
        $clasificacion = null;
        $cuenta = null;
        $alcance = null;
        $actual = $categoria;
        $vistos = [];
        while (true) {
            $vistos[$actual->id] = true;
            $clasificacion ??= $actual->clasificacion_id;
            $cuenta ??= $actual->cuenta_contable_id;
            $alcance ??= $actual->alcance_por_omision;
            if ($actual->padre_id === null || isset($vistos[$actual->padre_id])) {
                break;
            }
            $actual = CategoriaGasto::query()->findOrFail($actual->padre_id);
        }

        if ($clasificacion === null) {
            throw new ErrorGasto('categoria_sin_clasificacion', "La categoría {$categoria->clave} no tiene clasificación KPI (ni sus ancestros).");
        }

        return ['clasificacion_id' => $clasificacion, 'cuenta_contable_id' => $cuenta, 'alcance' => $alcance, 'raiz' => $actual];
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function asignarCategoria(CategoriaGasto $categoria, array $datos): void
    {
        foreach (['nombre', 'requiere_comprobante', 'iva_aplicable', 'nombre_lendus', 'orden', 'activa'] as $campo) {
            if (array_key_exists($campo, $datos)) {
                $categoria->setAttribute($campo, $datos[$campo]);
            }
        }
        foreach (['requiere_autorizacion_desde', 'autorizacion_dual_desde'] as $campo) {
            if (array_key_exists($campo, $datos)) {
                $categoria->setAttribute($campo, $datos[$campo] === null ? null : Decimal::desdeEntrada($datos[$campo]));
            }
        }
        if (array_key_exists('alcance_por_omision', $datos)) {
            $categoria->alcance_por_omision = $datos['alcance_por_omision'] === null ? null : AlcanceAtribucionGasto::from((string) $datos['alcance_por_omision']);
        }
        if (array_key_exists('tasa_iva', $datos) && $datos['tasa_iva'] !== null) {
            $categoria->tasa_iva = Decimal::desdeEntrada($datos['tasa_iva']);
        }

        if (array_key_exists('padre', $datos)) {
            $padre = $datos['padre'] === null ? null : CategoriaGasto::query()->where('uuid', $datos['padre'])->first()
                ?? throw new ErrorGasto('padre_invalido', 'La categoría padre no existe.');
            if ($padre !== null && $categoria->exists && $this->esDescendiente($padre, $categoria)) {
                throw new ErrorGasto('jerarquia_ciclica', 'La categoría padre no puede ser la misma categoría ni una de sus descendientes.');
            }
            $categoria->padre_id = $padre?->id;
        }

        if (array_key_exists('clasificacion', $datos)) {
            $categoria->clasificacion_id = $datos['clasificacion'] === null ? null
                : (ClasificacionGasto::query()->where('uuid', $datos['clasificacion'])->value('id')
                    ?? throw new ErrorGasto('clasificacion_invalida', 'La clasificación no existe.'));
        }

        if (array_key_exists('cuenta_contable', $datos)) {
            $categoria->cuenta_contable_id = $datos['cuenta_contable'] === null ? null : $this->cuentaDeGasto((string) $datos['cuenta_contable'])->id;
        }

        if ($categoria->padre_id === null && $categoria->clasificacion_id === null) {
            throw new ErrorGasto('categoria_sin_clasificacion', 'Una categoría raíz requiere clasificación KPI.');
        }
    }

    /** ¿$candidato es $categoria o desciende de ella? */
    private function esDescendiente(CategoriaGasto $candidato, CategoriaGasto $categoria): bool
    {
        $actual = $candidato;
        for ($i = 0; $i < 50; $i++) {
            if ($actual->id === $categoria->id) {
                return true;
            }
            if ($actual->padre_id === null) {
                return false;
            }
            $actual = CategoriaGasto::query()->findOrFail($actual->padre_id);
        }

        return true;
    }

    /** Cuenta de detalle, activa, del catálogo vigente (tipo gasto o, para traspasos, activo). */
    public function cuentaDeGasto(string $codigo): CuentaContable
    {
        $catalogo = CatalogoContable::vigente() ?? throw new ErrorGasto('sin_catalogo_contable', 'La empresa no tiene catálogo contable vigente.');
        $cuenta = CuentaContable::query()->where('catalogo_id', $catalogo->id)->where('codigo', $codigo)->first()
            ?? throw new ErrorGasto('cuenta_contable_invalida', "La cuenta {$codigo} no existe en el catálogo vigente.");
        if (! $cuenta->acepta_movimientos || ! $cuenta->activa || ! in_array($cuenta->tipo, [TipoCuenta::Gasto, TipoCuenta::Activo], true)) {
            throw new ErrorGasto('cuenta_contable_invalida', "La cuenta {$codigo} debe ser de detalle, activa y de tipo gasto (o activo para traspasos).");
        }

        return $cuenta;
    }

    /**
     * @return array<string, mixed>
     */
    private function resumenCategoria(CategoriaGasto $c): array
    {
        return [
            'clave' => $c->clave, 'nombre' => $c->nombre, 'padre_id' => $c->padre_id, 'clasificacion_id' => $c->clasificacion_id,
            'cuenta_contable_id' => $c->cuenta_contable_id, 'requiere_comprobante' => $c->requiere_comprobante,
            'requiere_autorizacion_desde' => $c->requiere_autorizacion_desde !== null ? (string) $c->requiere_autorizacion_desde : null,
            'autorizacion_dual_desde' => $c->autorizacion_dual_desde !== null ? (string) $c->autorizacion_dual_desde : null,
            'activa' => $c->activa,
        ];
    }

    // ---------------------------------------------------------------- proveedores

    /**
     * @param  array{nombre: string, rfc?: string|null}  $datos
     */
    public function crearProveedor(array $datos, User $actor): ProveedorGasto
    {
        return DB::transaction(function () use ($datos, $actor) {
            $proveedor = new ProveedorGasto(['nombre' => $datos['nombre'], 'creado_por' => $actor->id]);
            $this->asignarRfc($proveedor, $datos['rfc'] ?? null);
            $proveedor->save();
            $this->auditoria->registrar('gastos.proveedor.crear', $proveedor, null, ['nombre' => $proveedor->nombre, 'rfc' => $proveedor->rfc_mascara]);

            return $proveedor;
        });
    }

    /**
     * @param  array{nombre?: string, rfc?: string|null, activo?: bool}  $datos
     */
    public function actualizarProveedor(ProveedorGasto $proveedor, array $datos): ProveedorGasto
    {
        return DB::transaction(function () use ($proveedor, $datos) {
            $antes = ['nombre' => $proveedor->nombre, 'rfc' => $proveedor->rfc_mascara, 'activo' => $proveedor->activo];
            if (array_key_exists('nombre', $datos)) {
                $proveedor->nombre = $datos['nombre'];
            }
            if (array_key_exists('activo', $datos)) {
                $proveedor->activo = (bool) $datos['activo'];
            }
            if (array_key_exists('rfc', $datos)) {
                $this->asignarRfc($proveedor, $datos['rfc']);
            }
            $proveedor->save();
            $this->auditoria->registrar('gastos.proveedor.editar', $proveedor, $antes, ['nombre' => $proveedor->nombre, 'rfc' => $proveedor->rfc_mascara, 'activo' => $proveedor->activo]);

            return $proveedor;
        });
    }

    private function asignarRfc(ProveedorGasto $proveedor, ?string $rfc): void
    {
        if ($rfc === null || trim($rfc) === '') {
            $proveedor->rfc_cifrado = null;
            $proveedor->rfc_hash = null;
            $proveedor->rfc_mascara = null;

            return;
        }
        $normalizado = HasherPii::normalizar($rfc);
        if (! preg_match('/^[A-Z&Ñ]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $normalizado)) {
            throw new ErrorGasto('rfc_invalido', 'El RFC del proveedor no tiene un formato válido.');
        }
        $hash = $this->hasher->hash('rfc_proveedor', $normalizado, $this->contexto->idRequerido());
        $duplicado = ProveedorGasto::query()->where('rfc_hash', $hash)->when($proveedor->exists, fn ($q) => $q->whereKeyNot($proveedor->id))->value('uuid');
        if ($duplicado !== null) {
            throw new ErrorGasto('proveedor_duplicado', 'Ya existe un proveedor con ese RFC.', ['proveedor' => $duplicado], 409);
        }
        $proveedor->rfc_cifrado = $normalizado;
        $proveedor->rfc_hash = $hash;
        $proveedor->rfc_mascara = self::enmascararRfc($normalizado);
    }

    public static function enmascararRfc(string $rfc): string
    {
        return substr($rfc, 0, 3).str_repeat('*', max(0, strlen($rfc) - 6)).substr($rfc, -3);
    }
}
