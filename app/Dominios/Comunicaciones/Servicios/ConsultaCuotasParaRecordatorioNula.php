<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use Carbon\CarbonImmutable;

/**
 * Sin dominio Créditos no hay cuotas: los recordatorios corren pero no envían nada.
 */
final class ConsultaCuotasParaRecordatorioNula implements ConsultaCuotasParaRecordatorio
{
    public function cuotas(FiltroAudienciaRecordatorio $filtro, CarbonImmutable $fechaReferencia): iterable
    {
        return [];
    }
}
