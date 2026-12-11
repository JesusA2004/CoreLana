<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Datos\DatosProrrateo;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\TipoDestinoProrrateo;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\ProrrateoGasto;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Atribución del costo de un gasto para estadísticas («cuánto me cuesta este gestor»):
 *  - alcance individual → colaborador obligatorio (o prorrateo entre colaboradores/rutas);
 *  - alcance ruta → ruta obligatoria (o prorrateo); sucursal/zona/región/empresa sin destino extra;
 *  - prorrateo sobre monto_empresa: por porcentajes (Σ = 100) o por montos (Σ = monto_empresa);
 *    el residuo de redondeo del valor derivado se asigna al último renglón.
 * La suma la refuerza en PostgreSQL un trigger de restricción diferido; aquí se fuerza su
 * verificación inmediata (SET CONSTRAINTS ... IMMEDIATE) para fallar en la misma operación.
 */
final class AtribucionGastos
{
    private const CIEN = '100.000000';

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /** Asigna alcance, destinos y fotografía de zona/región antes de guardar el gasto. */
    public function asignar(Gasto $gasto, DatosGasto $d, ?AlcanceAtribucionGasto $alcanceCategoria): void
    {
        $alcance = $d->alcance ?? $alcanceCategoria ?? AlcanceAtribucionGasto::Sucursal;
        $prorrateado = $d->prorrateo !== [];

        $usuario = $d->atribuidoUsuarioId;
        $ruta = $d->atribuidoRutaId;
        if ($prorrateado && ($usuario !== null || $ruta !== null)) {
            throw new ErrorGasto('atribucion_invalida', 'Un gasto prorrateado no lleva colaborador ni ruta directos: la atribución está en el prorrateo.');
        }
        if ($alcance === AlcanceAtribucionGasto::Individual && ! $prorrateado && $usuario === null) {
            throw new ErrorGasto('atribucion_requerida', 'Un gasto de alcance individual requiere el colaborador beneficiario (o un prorrateo).');
        }
        if ($alcance === AlcanceAtribucionGasto::Ruta && ! $prorrateado && $ruta === null) {
            throw new ErrorGasto('atribucion_requerida', 'Un gasto de alcance ruta requiere la ruta beneficiaria (o un prorrateo).');
        }
        if ($usuario !== null && $alcance !== AlcanceAtribucionGasto::Individual) {
            throw new ErrorGasto('atribucion_invalida', 'Solo un gasto de alcance individual se atribuye a un colaborador.');
        }
        if ($ruta !== null && ! in_array($alcance, [AlcanceAtribucionGasto::Individual, AlcanceAtribucionGasto::Ruta], true)) {
            throw new ErrorGasto('atribucion_invalida', 'Solo un gasto de alcance individual o ruta se atribuye a una ruta.');
        }
        if ($usuario !== null) {
            $this->exigirColaborador($usuario);
        }
        if ($ruta !== null && ! Ruta::query()->whereKey($ruta)->exists()) {
            throw new ErrorGasto('referencia_invalida', 'La ruta atribuida no existe en la empresa.', ['campo' => 'atribuido_ruta']);
        }

        $sucursal = Sucursal::query()->find($gasto->sucursal_id) ?? throw new ErrorGasto('referencia_invalida', 'La sucursal no existe.');
        $gasto->fill([
            'alcance_atribucion' => $alcance,
            'atribuido_usuario_id' => $usuario,
            'atribuido_ruta_id' => $ruta,
            'prorrateado' => $prorrateado,
            'zona_id' => $sucursal->zona_id,
            'region_id' => $sucursal->region_id,
        ]);
    }

    /** Reemplaza el prorrateo del gasto (ya guardado y en borrador) y verifica la suma. */
    public function guardarProrrateo(Gasto $gasto, DatosGasto $d): void
    {
        ProrrateoGasto::query()->where('gasto_id', $gasto->id)->delete();
        foreach ($this->calcular($gasto->monto_empresa, $d->prorrateo) as $renglon) {
            ProrrateoGasto::query()->create(['gasto_id' => $gasto->id] + $renglon);
        }
        DB::statement('SET CONSTRAINTS prorrateos_gasto_suma, gastos_prorrateo_suma IMMEDIATE');
        DB::statement('SET CONSTRAINTS prorrateos_gasto_suma, gastos_prorrateo_suma DEFERRED');
    }

    /**
     * @param  list<DatosProrrateo>  $renglones
     * @return list<array{destino_tipo: TipoDestinoProrrateo, usuario_id: int|null, ruta_id: int|null, sucursal_id: int|null, porcentaje: BigDecimal, monto: BigDecimal}>
     */
    public function calcular(BigDecimal $base, array $renglones): array
    {
        if ($renglones === []) {
            return [];
        }
        $porPorcentaje = $renglones[0]->porcentaje !== null;
        $vistos = [];
        foreach ($renglones as $r) {
            if (($r->porcentaje !== null) !== $porPorcentaje) {
                throw new ErrorGasto('prorrateo_invalido', 'El prorrateo se captura todo en porcentajes o todo en montos.');
            }
            $llave = $r->tipo->value.':'.$r->destinoId;
            if (isset($vistos[$llave])) {
                throw new ErrorGasto('prorrateo_invalido', 'Un destino aparece dos veces en el prorrateo.');
            }
            $vistos[$llave] = true;
            $this->exigirDestino($r);
        }

        $cien = BigDecimal::of(self::CIEN);
        $suma = BigDecimal::zero();
        foreach ($renglones as $r) {
            $suma = $suma->plus($porPorcentaje ? $r->porcentaje : $r->monto);
        }
        if ($porPorcentaje && ! $suma->isEqualTo($cien)) {
            throw new ErrorGasto('prorrateo_no_suma', "Los porcentajes del prorrateo suman {$suma}, deben sumar 100.");
        }
        if (! $porPorcentaje && ! $suma->isEqualTo($base)) {
            throw new ErrorGasto('prorrateo_no_suma', "Los montos del prorrateo suman {$suma}, deben sumar la parte de la empresa ({$base}).");
        }

        $resultado = [];
        $acumulado = BigDecimal::zero();
        $ultimo = count($renglones) - 1;
        foreach ($renglones as $i => $r) {
            if ($porPorcentaje) {
                $porcentaje = $r->porcentaje;
                $monto = $i === $ultimo ? $base->minus($acumulado)->toScale(2) : $base->multipliedBy($porcentaje)->dividedBy(100, 2, RoundingMode::HalfUp);
                $acumulado = $acumulado->plus($monto);
            } else {
                $monto = $r->monto;
                $porcentaje = $i === $ultimo ? $cien->minus($acumulado)->toScale(6) : $monto->multipliedBy(100)->dividedBy($base, 6, RoundingMode::HalfUp);
                $acumulado = $acumulado->plus($porcentaje);
            }
            if ($monto->isNegative() || ! $porcentaje->isPositive()) {
                throw new ErrorGasto('prorrateo_invalido', 'El prorrateo produce una parte no positiva; revise los valores.');
            }
            $resultado[] = [
                'destino_tipo' => $r->tipo,
                'usuario_id' => $r->tipo === TipoDestinoProrrateo::Usuario ? $r->destinoId : null,
                'ruta_id' => $r->tipo === TipoDestinoProrrateo::Ruta ? $r->destinoId : null,
                'sucursal_id' => $r->tipo === TipoDestinoProrrateo::Sucursal ? $r->destinoId : null,
                'porcentaje' => $porcentaje,
                'monto' => $monto,
            ];
        }

        return $resultado;
    }

    private function exigirDestino(DatosProrrateo $r): void
    {
        match ($r->tipo) {
            TipoDestinoProrrateo::Usuario => $this->exigirColaborador($r->destinoId),
            TipoDestinoProrrateo::Ruta => Ruta::query()->whereKey($r->destinoId)->exists() ?: throw new ErrorGasto('referencia_invalida', 'Una ruta del prorrateo no existe en la empresa.'),
            TipoDestinoProrrateo::Sucursal => Sucursal::query()->whereKey($r->destinoId)->exists() ?: throw new ErrorGasto('referencia_invalida', 'Una sucursal del prorrateo no existe en la empresa.'),
        };
    }

    /** El colaborador debe tener alguna asignación organizacional en la empresa. */
    private function exigirColaborador(int $usuarioId): bool
    {
        $existe = DB::table('asignaciones_organizacionales')
            ->where('empresa_id', $this->contexto->idRequerido())
            ->where('usuario_id', $usuarioId)
            ->exists();
        if (! $existe) {
            throw new ErrorGasto('referencia_invalida', 'El colaborador atribuido no pertenece a la empresa.', ['campo' => 'atribuido_usuario']);
        }

        return true;
    }
}
