<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\MotorFinanciero\Contratos\CalendarioHabil;
use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Modelos\VersionProducto;
use DateTimeImmutable;
use RuntimeException;

/**
 * Consultas de días hábiles para otros dominios (Créditos, Pagos, Cobranza).
 *
 * El cálculo de calendarios de pago es del Motor (GeneradorCalendario); aquí solo se
 * expone la fuente de días hábiles y utilidades de consulta.
 */
final class ConsultaDiasInhabiles
{
    /** Máximo de días a recorrer buscando un hábil (protege contra calendarios mal configurados). */
    private const LIMITE_BUSQUEDA = 60;

    public function calendarioHabil(CalendarioOperativo $calendario): CalendarioHabil
    {
        return new CalendarioHabilOperativo($calendario);
    }

    /**
     * Calendario hábil de una versión, o null si no tiene calendario (todos los días son hábiles).
     */
    public function deVersion(VersionProducto $version): ?CalendarioHabil
    {
        $version->loadMissing('calendario');

        return $version->calendario === null ? null : $this->calendarioHabil($version->calendario);
    }

    /**
     * Calendario aplicable a una sucursal: el propio de la sucursal o, si no tiene, el general
     * (sucursal_id NULL) activo de la empresa en contexto.
     */
    public function paraSucursal(?int $sucursalId): ?CalendarioOperativo
    {
        return CalendarioOperativo::query()
            ->where('activo', true)
            ->where(fn ($q) => $q->whereNull('sucursal_id')->when($sucursalId !== null, fn ($q2) => $q2->orWhere('sucursal_id', $sucursalId)))
            ->orderByRaw('sucursal_id IS NULL')
            ->orderBy('id')
            ->first();
    }

    public function esHabil(CalendarioOperativo $calendario, DateTimeImmutable $fecha): bool
    {
        return $this->calendarioHabil($calendario)->esHabil($fecha);
    }

    public function ajustar(CalendarioOperativo $calendario, DateTimeImmutable $fecha, AjusteDiaInhabil $ajuste): DateTimeImmutable
    {
        if ($ajuste === AjusteDiaInhabil::Ninguno) {
            return $fecha;
        }

        $fuente = $this->calendarioHabil($calendario);
        $paso = $ajuste === AjusteDiaInhabil::SiguienteHabil ? '+1 day' : '-1 day';
        $actual = $fecha;
        for ($i = 0; $i <= self::LIMITE_BUSQUEDA; $i++) {
            if ($fuente->esHabil($actual)) {
                return $actual;
            }
            $actual = $actual->modify($paso);
        }

        throw new RuntimeException("El calendario {$calendario->clave} no tiene días hábiles en ".self::LIMITE_BUSQUEDA.' días.');
    }
}
