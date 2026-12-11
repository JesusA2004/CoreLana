<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Modelos\HorarioOperacion;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

final class EliminarHorario
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(HorarioOperacion $horario): void
    {
        DB::transaction(function () use ($horario): void {
            $this->auditoria->registrar('organizacion.horario.eliminado', $horario, $horario->only(['sucursal_id', 'nodo_operativo_id', 'dia_semana', 'apertura', 'cierre']));
            $horario->delete();
        });
    }
}
