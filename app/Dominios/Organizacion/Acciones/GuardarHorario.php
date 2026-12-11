<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Modelos\HorarioOperacion;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class GuardarHorario
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos  dia_semana, apertura (HH:MM), cierre, zona_horaria, activo
     */
    public function ejecutar(?HorarioOperacion $horario, array $datos, Sucursal|NodoOperativo|null $destino = null): HorarioOperacion
    {
        if ($horario === null && $destino === null) {
            throw new InvalidArgumentException('Un horario requiere sucursal o nodo.');
        }

        return DB::transaction(function () use ($horario, $datos, $destino): HorarioOperacion {
            $nuevo = $horario === null;
            $horario ??= new HorarioOperacion(['activo' => true]);
            $antes = $nuevo ? null : $horario->only(['dia_semana', 'apertura', 'cierre', 'zona_horaria', 'activo']);
            $horario->fill(array_intersect_key($datos, array_flip(['dia_semana', 'apertura', 'cierre', 'zona_horaria', 'activo'])));

            if ($destino !== null) {
                $horario->sucursal_id = $destino instanceof Sucursal ? $destino->id : null;
                $horario->nodo_operativo_id = $destino instanceof NodoOperativo ? $destino->id : null;
            }

            if ($horario->getAttribute('zona_horaria') === null) {
                $horario->zona_horaria = (string) DB::table('empresas')->where('id', app(ContextoEmpresa::class)->idRequerido())->value('zona_horaria');
            }

            $horario->save();
            $this->auditoria->registrar($nuevo ? 'organizacion.horario.creado' : 'organizacion.horario.editado', $horario, $antes,
                $horario->only(['dia_semana', 'apertura', 'cierre', 'zona_horaria', 'activo']));

            return $horario;
        });
    }
}
