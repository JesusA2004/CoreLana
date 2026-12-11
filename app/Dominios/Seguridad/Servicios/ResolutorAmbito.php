<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Seguridad\Datos\CadenaAmbito;
use App\Dominios\Seguridad\Enums\NivelAmbito;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Completa un AmbitoOperacion con sus ancestros consultando la jerarquía real
 * (sin depender del contexto de empresa: filtra explícitamente por empresa_id).
 *
 * Devuelve null si el ámbito es inconsistente (ids de otra empresa, inexistentes o
 * que no corresponden entre sí): el Autorizador lo trata como DENEGADO.
 *
 * Cajas: si existe la tabla `cajas` (dominio Caja) se usan sus columnas
 * `nodo_operativo_id` y/o `sucursal_id` para ubicarla en la jerarquía.
 */
final class ResolutorAmbito
{
    /** @var array<string, CadenaAmbito|null> */
    private array $memoria = [];

    /** @var array{tabla: bool, nodo: bool, sucursal: bool}|null */
    private static ?array $esquemaCajas = null;

    public function resolver(AmbitoOperacion $ambito): ?CadenaAmbito
    {
        $llave = implode(':', [$ambito->empresaId, $ambito->regionId, $ambito->zonaId, $ambito->sucursalId, $ambito->nodoId, $ambito->cajaId]);

        if (! array_key_exists($llave, $this->memoria)) {
            $this->memoria[$llave] = $this->calcular($ambito);
        }

        return $this->memoria[$llave];
    }

    private function calcular(AmbitoOperacion $a): ?CadenaAmbito
    {
        $empresa = $a->empresaId;
        $caja = $a->cajaId;
        $nodo = $a->nodoId;
        $sucursal = $a->sucursalId;
        $zona = $a->zonaId;
        $region = $a->regionId;

        if ($caja !== null) {
            $fila = $this->filaCaja($empresa, $caja);

            if ($fila === null) {
                return null;
            }

            if (! self::compatible($nodo, $fila['nodo']) || ! self::compatible($sucursal, $fila['sucursal'])) {
                return null;
            }

            $nodo ??= $fila['nodo'];
            $sucursal ??= $fila['sucursal'];
        }

        if ($nodo !== null) {
            $sucursalNodo = DB::table('nodos_operativos')->where('empresa_id', $empresa)->where('id', $nodo)->value('sucursal_id');

            if ($sucursalNodo === null || ! self::compatible($sucursal, (int) $sucursalNodo)) {
                return null;
            }

            $sucursal = (int) $sucursalNodo;
        }

        if ($sucursal !== null) {
            $fila = DB::table('sucursales')->where('empresa_id', $empresa)->where('id', $sucursal)->first(['region_id', 'zona_id']);

            if ($fila === null) {
                return null;
            }

            $zonaSucursal = $fila->zona_id === null ? null : (int) $fila->zona_id;
            $regionSucursal = $fila->region_id === null ? null : (int) $fila->region_id;

            if (! self::compatible($zona, $zonaSucursal) || ! self::compatible($region, $regionSucursal)) {
                return null;
            }

            $zona = $zonaSucursal;
            $region = $regionSucursal;
        }

        if ($zona !== null) {
            $fila = DB::table('zonas')->where('empresa_id', $empresa)->where('id', $zona)->first(['region_id']);

            if ($fila === null) {
                return null;
            }

            $regionZona = $fila->region_id === null ? null : (int) $fila->region_id;

            if (! self::compatible($region, $regionZona)) {
                return null;
            }

            $region = $regionZona;
        }

        if ($region !== null && ! DB::table('regiones')->where('empresa_id', $empresa)->where('id', $region)->exists()) {
            return null;
        }

        return new CadenaAmbito($empresa, $region, $zona, $sucursal, $nodo, $caja);
    }

    /**
     * ¿La cadena queda cubierta por una asignación de este nivel/ids?
     */
    public static function cubre(NivelAmbito $nivel, ?int $regionId, ?int $zonaId, ?int $sucursalId, ?int $nodoId, ?int $cajaId, CadenaAmbito $cadena): bool
    {
        return match ($nivel) {
            NivelAmbito::Empresa => true,
            NivelAmbito::Region => $regionId !== null && $cadena->regionId === $regionId,
            NivelAmbito::Zona => $zonaId !== null && $cadena->zonaId === $zonaId,
            NivelAmbito::Sucursal => $sucursalId !== null && $cadena->sucursalId === $sucursalId,
            NivelAmbito::Nodo => $nodoId !== null && $cadena->nodoId === $nodoId,
            NivelAmbito::Caja => $cajaId !== null && $cadena->cajaId === $cajaId,
        };
    }

    private static function compatible(?int $dado, ?int $real): bool
    {
        return $dado === null || $dado === $real;
    }

    /**
     * @return array{nodo: int|null, sucursal: int|null}|null
     */
    private function filaCaja(int $empresa, int $caja): ?array
    {
        self::$esquemaCajas ??= Schema::hasTable('cajas')
            ? ['tabla' => true, 'nodo' => Schema::hasColumn('cajas', 'nodo_operativo_id'), 'sucursal' => Schema::hasColumn('cajas', 'sucursal_id')]
            : ['tabla' => false, 'nodo' => false, 'sucursal' => false];

        if (! self::$esquemaCajas['tabla']) {
            // Sin tabla de cajas solo puede cubrirse por una asignación de nivel caja o empresa.
            return ['nodo' => null, 'sucursal' => null];
        }

        $columnas = array_values(array_filter([
            self::$esquemaCajas['nodo'] ? 'nodo_operativo_id' : null,
            self::$esquemaCajas['sucursal'] ? 'sucursal_id' : null,
        ]));

        $fila = DB::table('cajas')->where('empresa_id', $empresa)->where('id', $caja)->first($columnas === [] ? ['id'] : $columnas);

        if ($fila === null) {
            return null;
        }

        $datos = (array) $fila;

        return [
            'nodo' => isset($datos['nodo_operativo_id']) ? (int) $datos['nodo_operativo_id'] : null,
            'sucursal' => isset($datos['sucursal_id']) ? (int) $datos['sucursal_id'] : null,
        ];
    }

    public static function reiniciarEsquema(): void
    {
        self::$esquemaCajas = null;
    }
}
