<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Procesadores;

use App\Dominios\Migracion\Enums\EstadoFila;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;

/** Utilidades comunes de los procesadores de fuente. */
abstract class BaseProcesador implements ProcesadorFuente
{
    /** @return LazyCollection<int, FilaMigracion> */
    protected function filas(LoteMigracion $lote, string $tipoRegistro): LazyCollection
    {
        return FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', $tipoRegistro)->lazyById(500);
    }

    /**
     * @param  list<array{campo: string, codigo: string, mensaje: string}>  $lista
     */
    protected static function nota(array &$lista, string $campo, string $codigo, string $mensaje): void
    {
        $lista[] = ['campo' => $campo, 'codigo' => $codigo, 'mensaje' => $mensaje];
    }

    /**
     * @param  array<string, mixed>  $normalizado
     * @param  list<array{campo: string, codigo: string, mensaje: string}>  $errores
     * @param  list<array{campo: string, codigo: string, mensaje: string}>  $advertencias
     */
    protected function guardar(FilaMigracion $fila, array $normalizado, array $errores, array $advertencias, ?string $clavePersona = null): void
    {
        if ($fila->estado === EstadoFila::Aplicada) {
            return; // una fila aplicada no se vuelve a validar
        }
        $fila->forceFill([
            'normalizado' => $normalizado,
            'errores' => $errores,
            'advertencias' => $advertencias,
            'clave_persona' => $clavePersona,
            'estado' => $errores === [] ? EstadoFila::Valida : EstadoFila::ConError,
        ])->save();
    }

    /** Marca la fila aplicada con la entidad creada. */
    protected function marcarAplicada(FilaMigracion $fila, string $entidadTipo, ?int $entidadId, ?string $entidadUuid): void
    {
        $fila->forceFill([
            'estado' => EstadoFila::Aplicada,
            'entidad_tipo' => $entidadTipo,
            'entidad_id' => $entidadId,
            'entidad_uuid' => $entidadUuid,
            'aplicada_en' => Carbon::now(),
        ])->save();
    }

    public function finalizar(LoteMigracion $lote, User $usuario): array
    {
        return [];
    }

    /**
     * Ids de las entidades creadas por el lote (filas aplicadas del tipo principal).
     *
     * @return list<int>
     */
    protected function entidades(LoteMigracion $lote, string $entidadTipo): array
    {
        return array_values(array_map('intval', FilaMigracion::query()->where('lote_id', $lote->id)
            ->where('entidad_tipo', $entidadTipo)->whereIn('estado', [EstadoFila::Aplicada->value])
            ->whereNotNull('entidad_id')->orderBy('id')->pluck('entidad_id')->unique()->values()->all()));
    }
}
